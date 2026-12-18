//! Services propres à l'appareil : liens externes confiés au système (SEC-20 d), feuille de partage
//! et impression. Sur Android, les deux derniers sont dans `android/DevicePlugin.kt`, copié dans le
//! projet généré par `scripts/android-post-init.mjs` ; la vue ne peut pas l'appeler directement.

use tauri::plugin::{Builder, TauriPlugin};
use tauri::{Manager, WebviewWindow, Wry};
use tauri_plugin_opener::OpenerExt;

use crate::error::{ErrorCode, ShellError, ShellResult};
use crate::navigation::{destination, Destination};

pub struct Device {
    #[cfg(target_os = "android")]
    plugin: tauri::plugin::PluginHandle<Wry>,
}

pub fn init() -> TauriPlugin<Wry> {
    Builder::new("device")
        .on_navigation(|webview, url| match destination(url) {
            Destination::Internal => true,
            Destination::External => {
                // Hors du fil de la vue web, qui attend la réponse de cette fonction.
                let (app, url) = (webview.app_handle().clone(), url.to_string());
                tauri::async_runtime::spawn_blocking(move || {
                    if let Err(error) = app.opener().open_url(url, None::<&str>) {
                        eprintln!("[conventionist] cannot open an external link: {error}");
                    }
                });
                false
            }
            Destination::Refused => false,
        })
        .setup(|app, api| {
            #[cfg(target_os = "android")]
            let device = Device {
                plugin: api
                    .register_android_plugin("com.orbitale.conventionist", "DevicePlugin")?,
            };
            #[cfg(not(target_os = "android"))]
            let device = {
                let _ = api;
                Device {}
            };
            app.manage(device);
            Ok(())
        })
        .build()
}

#[cfg(target_os = "android")]
impl Device {
    async fn run(&self, command: &'static str, payload: serde_json::Value) -> ShellResult<()> {
        self.plugin
            .run_mobile_plugin_async::<serde_json::Value>(command, payload)
            .await
            .map(|_| ())
            .map_err(|e| {
                eprintln!("[conventionist] {command}: {e}");
                ShellError::new(ErrorCode::Internal, "the system refused the action")
            })
    }

    pub async fn share(&self, name: &str, mime_type: &str, content: &[u8]) -> ShellResult<()> {
        use base64::Engine;
        let data = base64::engine::general_purpose::STANDARD.encode(content);
        self.run(
            "share",
            serde_json::json!({ "fileName": name, "mimeType": mime_type, "dataBase64": data }),
        )
        .await
    }

    pub async fn print(&self, _webview: &WebviewWindow, title: &str) -> ShellResult<()> {
        self.run("print", serde_json::json!({ "title": title }))
            .await
    }

    pub async fn set_bars(&self, dark: bool) -> ShellResult<()> {
        self.run("bars", serde_json::json!({ "dark": dark })).await
    }
}

#[cfg(not(target_os = "android"))]
impl Device {
    pub async fn share(&self, _name: &str, _mime_type: &str, _content: &[u8]) -> ShellResult<()> {
        Err(ShellError::new(
            ErrorCode::Internal,
            "no share sheet on this platform",
        ))
    }

    pub async fn print(&self, webview: &WebviewWindow, _title: &str) -> ShellResult<()> {
        webview.print().map_err(|e| {
            eprintln!("[conventionist] print: {e}");
            ShellError::new(ErrorCode::Internal, "the page cannot be printed")
        })
    }

    pub async fn set_bars(&self, _dark: bool) -> ShellResult<()> {
        Ok(())
    }
}
