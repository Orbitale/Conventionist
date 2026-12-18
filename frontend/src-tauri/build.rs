use std::path::PathBuf;

#[path = "android_backup.rs"]
mod android_backup;

/// Commandes de l'application. Les déclarer ici les soumet au contrôle d'accès de Tauri : la vue ne
/// peut appeler que celles que `capabilities/main.json` autorise (`allow-<commande>`), et aucune
/// origine distante n'en reçoit (SEC-20 d).
#[cfg(feature = "app")]
const COMMANDS: &[&str] = &[
    "probe_instance",
    "add_instance",
    "list_instances",
    "select_instance",
    "rename_instance",
    "refresh_instance",
    "remove_instance",
    "login",
    "logout",
    "session_state",
    "flush_pending_revocations",
    "api_request",
    "save_file",
    "share_file",
    "print_page",
    "set_bars",
    "instance_logo",
];

/// Version du client annoncée à l'instance et comparée à `minClientVersion` (MOB-04) : celle du
/// frontend (`../package.json`), que `tauri.conf.json` utilise aussi pour l'application.
fn client_version(manifest_dir: &std::path::Path) -> String {
    let package_json = manifest_dir.join("../package.json");
    println!("cargo:rerun-if-changed={}", package_json.display());
    std::fs::read(&package_json)
        .ok()
        .and_then(|content| serde_json::from_slice::<serde_json::Value>(&content).ok())
        .and_then(|json| json.get("version")?.as_str().map(str::to_string))
        .unwrap_or_else(|| std::env::var("CARGO_PKG_VERSION").unwrap())
}

/// Refuse de construire une application Android publiée dont les données pourraient être sauvegardées.
fn check_android_backup(manifest_dir: &std::path::Path) {
    if std::env::var("CARGO_CFG_TARGET_OS").as_deref() != Ok("android") {
        return;
    }
    let main = manifest_dir.join("gen/android/app/src/main");
    let read = |file: &str| {
        let path = main.join(file);
        println!("cargo:rerun-if-changed={}", path.display());
        std::fs::read_to_string(path).unwrap_or_default()
    };
    let errors = android_backup::backup_errors(
        &read("AndroidManifest.xml"),
        &read("res/xml/data_extraction_rules.xml"),
    );
    if errors.is_empty() {
        return;
    }
    let message = format!(
        "sauvegardes Android non désactivées, lancer « node scripts/android-post-init.mjs » : {}",
        errors.join(" ; ")
    );
    if std::env::var("PROFILE").as_deref() == Ok("release") {
        panic!("{message}");
    }
    println!("cargo:warning={message}");
}

fn main() {
    let manifest_dir = PathBuf::from(std::env::var("CARGO_MANIFEST_DIR").unwrap());
    println!(
        "cargo:rustc-env=CONVENTIONIST_CLIENT_VERSION={}",
        client_version(&manifest_dir)
    );

    println!("cargo:rerun-if-changed=android_backup.rs");
    check_android_backup(&manifest_dir);

    // Le contexte Tauri (configuration, capacités, icônes) n'est nécessaire qu'à la coquille.
    #[cfg(feature = "app")]
    tauri_build::try_build(
        tauri_build::Attributes::new()
            .app_manifest(tauri_build::AppManifest::new().commands(COMMANDS)),
    )
    .expect("échec de tauri-build");
}
