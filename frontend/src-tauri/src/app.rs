//! Habillage Tauri de la coquille : la vue web, les commandes (contrat dans `README.md`) et le
//! choix du stockage de la plateforme. Toute la logique est dans `crate::shell`.
//!
//! Les commandes sont déclarées dans `build.rs` et autorisées une à une dans
//! `capabilities/main.json` ; aucune origine distante n'en reçoit (SEC-20 d).

use std::collections::BTreeMap;
use std::io::Write;
use std::sync::Arc;

use tauri::{AppHandle, Manager, State};
use tauri_plugin_dialog::DialogExt;
use tauri_plugin_fs::{FsExt, OpenOptions};

use crate::auth_contract::Credentials;
use crate::device::{self, Device};
use crate::error::{ShellError, ShellResult};
use crate::http::{ApiBody, ApiRequest, ApiResponse};
use crate::save::{self, SaveFileOutcome, SaveFileRequest};
use crate::shell::{
    InlineImage, InstanceProbe, InstanceView, InstancesState, LoginResponse, LogoutOutcome,
    RevocationReport, SchemePolicy, SessionState, Shell,
};
use crate::token_store::TokenStore;

type ShellState<'a> = State<'a, Arc<Shell>>;

/// Envoie en arrière-plan les révocations en attente (déconnexions faites hors ligne).
fn flush_in_background(shell: &Arc<Shell>) {
    if shell.has_pending_revocations() {
        let shell = Arc::clone(shell);
        tauri::async_runtime::spawn(async move {
            shell.flush_unless_running().await;
        });
    }
}

#[tauri::command]
async fn probe_instance(shell: ShellState<'_>, url: String) -> ShellResult<InstanceProbe> {
    shell.probe_instance(&url).await
}

#[tauri::command]
async fn add_instance(shell: ShellState<'_>, url: String) -> ShellResult<InstanceView> {
    shell.add_instance(&url).await
}

#[tauri::command]
async fn list_instances(shell: ShellState<'_>) -> ShellResult<InstancesState> {
    Ok(shell.list_instances())
}

#[tauri::command]
async fn select_instance(
    shell: ShellState<'_>,
    instance_id: String,
) -> ShellResult<InstancesState> {
    shell.select_instance(&instance_id)
}

#[tauri::command]
async fn rename_instance(
    shell: ShellState<'_>,
    instance_id: String,
    name: String,
) -> ShellResult<InstanceView> {
    shell.rename_instance(&instance_id, &name)
}

#[tauri::command]
async fn refresh_instance(
    shell: ShellState<'_>,
    instance_id: Option<String>,
) -> ShellResult<InstanceView> {
    shell.refresh_instance(instance_id.as_deref()).await
}

#[tauri::command]
async fn remove_instance(
    shell: ShellState<'_>,
    instance_id: String,
) -> ShellResult<InstancesState> {
    let state = shell.remove_instance(&instance_id)?;
    flush_in_background(&shell);
    Ok(state)
}

#[tauri::command]
async fn login(
    shell: ShellState<'_>,
    credentials: Credentials,
    instance_id: Option<String>,
) -> ShellResult<LoginResponse> {
    let response = shell.login(&credentials, instance_id.as_deref()).await?;
    flush_in_background(&shell);
    Ok(response)
}

#[tauri::command]
async fn logout(shell: ShellState<'_>, instance_id: Option<String>) -> ShellResult<LogoutOutcome> {
    // La purge locale est faite quand la commande rend la main ; la révocation suit sans la bloquer.
    let outcome = shell.logout(instance_id.as_deref())?;
    flush_in_background(&shell);
    Ok(outcome)
}

#[tauri::command]
async fn session_state(shell: ShellState<'_>) -> ShellResult<SessionState> {
    Ok(shell.session_state())
}

#[tauri::command]
async fn flush_pending_revocations(shell: ShellState<'_>) -> ShellResult<RevocationReport> {
    Ok(shell.flush_pending_revocations().await)
}

#[tauri::command]
async fn instance_logo(
    shell: ShellState<'_>,
    instance_id: String,
) -> ShellResult<Option<InlineImage>> {
    shell.instance_logo(&instance_id).await
}

// Des paramètres nommés valent mieux, pour la vue, qu'un objet de plus à emballer.
#[allow(clippy::too_many_arguments)]
#[tauri::command]
async fn api_request(
    shell: ShellState<'_>,
    method: String,
    path: String,
    query: Option<Vec<(String, String)>>,
    body: Option<ApiBody>,
    headers: Option<BTreeMap<String, String>>,
    timeout_ms: Option<u64>,
    instance_id: Option<String>,
) -> ShellResult<ApiResponse> {
    let response = shell
        .api_request(ApiRequest {
            method,
            path,
            query: query.unwrap_or_default(),
            body,
            headers: headers.unwrap_or_default(),
            timeout_ms,
            instance_id,
        })
        .await?;
    // L'instance répond : c'est le moment d'envoyer les révocations en attente.
    flush_in_background(&shell);
    Ok(response)
}

/// `save_file` (FS MOB-05) : l'utilisateur choisit l'emplacement dans la boîte de dialogue du
/// système — sur Android, le sélecteur de documents (stockage de l'appareil ou fournisseur de
/// documents installé) — puis le contenu y est écrit depuis Rust. La vue ne reçoit ni chemin, ni
/// accès au système de fichiers.
#[tauri::command]
async fn save_file(
    app: AppHandle,
    file_name: String,
    mime_type: Option<String>,
    data_base64: String,
) -> ShellResult<SaveFileOutcome> {
    let request = SaveFileRequest {
        file_name,
        mime_type,
        data_base64,
    };
    let content = save::decode_content(&request.data_base64)?;
    let file_name = save::safe_file_name(&request.file_name);
    let mime_type = save::safe_mime_type(request.mime_type.as_deref());

    let mut dialog = app.dialog().file().set_file_name(&file_name);
    // Sur Android, un « filtre » contenant `/` est le type MIME du document à créer.
    let filter = if cfg!(target_os = "android") {
        mime_type
    } else {
        save::extension_of(&file_name)
    };
    if let Some(filter) = &filter {
        dialog = dialog.add_filter(filter, &[filter.as_str()]);
    }
    let (sender, receiver) = tokio::sync::oneshot::channel();
    dialog.save_file(move |path| {
        let _ = sender.send(path);
    });
    let Some(path) = receiver
        .await
        .map_err(|e| ShellError::storage("the save dialog did not answer", e))?
    else {
        return Ok(SaveFileOutcome { saved: false });
    };

    // Chemin (ordinateur) ou URI `content://` (Android) : le module fs ouvre les deux.
    let mut options = OpenOptions::new();
    options.write(true).create(true).truncate(true);
    let mut file = app
        .fs()
        .open(path, options)
        .map_err(|e| ShellError::storage("cannot open the chosen file", e))?;
    file.write_all(&content)
        .and_then(|()| file.flush())
        .map_err(|e| ShellError::storage("cannot write the chosen file", e))?;
    Ok(SaveFileOutcome { saved: true })
}

/// `share_file` (FS MOB-05) : remet le fichier à la feuille de partage du système. Android seulement ;
/// ailleurs, la vue ne propose que l'enregistrement.
#[tauri::command]
async fn share_file(
    device: State<'_, Device>,
    file_name: String,
    mime_type: Option<String>,
    data_base64: String,
) -> ShellResult<()> {
    let content = save::decode_content(&data_base64)?;
    let file_name = save::safe_file_name(&file_name);
    let mime_type = save::safe_mime_type(mime_type.as_deref())
        .unwrap_or_else(|| "application/octet-stream".to_string());
    device.share(&file_name, &mime_type, &content).await
}

/// `print_page` : impression de la page affichée. La vue web d'Android ignore `window.print()`.
#[tauri::command]
async fn print_page(
    webview: tauri::WebviewWindow,
    device: State<'_, Device>,
    title: String,
) -> ShellResult<()> {
    device.print(&webview, &title).await
}

/// `set_bars` : barres du système (heure, gestes) aux couleurs du thème choisi dans l'interface.
#[tauri::command]
async fn set_bars(device: State<'_, Device>, dark: bool) -> ShellResult<()> {
    device.set_bars(dark).await
}

/// Stockage des jetons de la plateforme (SEC-11 ; décisions et limites dans `README.md`).
fn token_store(app: &AppHandle) -> Result<Box<dyn TokenStore>, Box<dyn std::error::Error>> {
    #[cfg(not(any(target_os = "android", target_os = "ios")))]
    {
        let _ = app;
        Ok(crate::keyring_store::open_desktop_store())
    }
    #[cfg(target_os = "android")]
    {
        // `<données de l'application>/no_backup` : le répertoire de `Context.getNoBackupFilesDir()`,
        // exclu par le système de la sauvegarde automatique et du transfert d'appareil. Il ne sert
        // qu'en repli, si l'Android Keystore ne répond pas.
        let directory = app.path().data_dir()?.join("no_backup");
        Ok(crate::keyring_store::open_android_store(directory))
    }
    #[cfg(target_os = "ios")]
    {
        // TODO(R2, FS MOB-07) : trousseau d'iOS. D'ici là, fichier du répertoire privé — inclus
        // dans les sauvegardes de l'appareil, donc non conforme à SEC-11 tant qu'iOS n'est pas livré.
        Ok(Box::new(crate::token_store::FileTokenStore::new(
            app.path().app_data_dir()?,
        )))
    }
}

#[cfg_attr(mobile, tauri::mobile_entry_point)]
pub fn run() {
    let result = tauri::Builder::default()
        // Utilisés uniquement depuis Rust par `save_file` : aucune permission n'est donnée à la vue.
        .plugin(tauri_plugin_fs::init())
        .plugin(tauri_plugin_dialog::init())
        // Sans son script d'interception des clics : `device` décide de chaque navigation.
        .plugin(
            tauri_plugin_opener::Builder::new()
                .open_js_links_on_click(false)
                .build(),
        )
        .plugin(device::init())
        .setup(|app| {
            let handle = app.handle();
            let shell = Shell::open(
                &handle.path().app_config_dir()?,
                token_store(handle)?,
                SchemePolicy::of_build(),
            )?;
            let shell = Arc::new(shell);
            flush_in_background(&shell);
            app.manage(shell);
            Ok(())
        })
        .invoke_handler(tauri::generate_handler![
            probe_instance,
            add_instance,
            list_instances,
            select_instance,
            rename_instance,
            refresh_instance,
            remove_instance,
            login,
            logout,
            session_state,
            flush_pending_revocations,
            api_request,
            save_file,
            share_file,
            print_page,
            set_bars,
            instance_logo,
        ])
        .run(tauri::generate_context!());
    if let Err(error) = result {
        eprintln!("[conventionist] error while running the application: {error}");
        std::process::exit(1);
    }
}
