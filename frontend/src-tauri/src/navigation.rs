//! Où mène une navigation de la vue web (SEC-20 d).
//!
//! La vue n'affiche que les fichiers embarqués. Un lien vers un site tiers (billetterie, site d'un
//! lieu, page de l'instance) s'ouvre dans le navigateur ou la messagerie du système : jamais dans
//! l'application, où il en prendrait l'apparence sans barre d'adresse.

use url::Url;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Destination {
    /// Page de l'application.
    Internal,
    /// À confier au système.
    External,
    /// Ni l'un ni l'autre : ignoré (`javascript:`, `intent:`, `file:`, `http:` distant…).
    Refused,
}

pub fn destination(url: &Url) -> Destination {
    let host = url.host_str().unwrap_or("");
    match url.scheme() {
        // Protocole des fichiers embarqués : `tauri://localhost` (Linux, macOS, iOS) ou
        // `http(s)://tauri.localhost` (Android, Windows).
        "tauri" if host == "localhost" => Destination::Internal,
        "http" | "https" if host == "tauri.localhost" => Destination::Internal,
        "http" if cfg!(debug_assertions) && url.port() == Some(5200) && host == "localhost" => {
            Destination::Internal
        }
        "about" if url.path() == "blank" => Destination::Internal,
        "https" if url.username().is_empty() && url.password().is_none() => Destination::External,
        "mailto" | "tel" => Destination::External,
        _ => Destination::Refused,
    }
}
