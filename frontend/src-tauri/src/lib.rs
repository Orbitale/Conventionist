//! Coquille Tauri 2 de Conventionist (ARCHITECTURE §4.5) : quatre services natifs — registre des
//! instances, jeton de session par instance, requêtes HTTP vers l'instance active, enregistrement
//! de fichier. Aucune logique métier, aucune base de données.
//!
//! Le cœur ([`shell::Shell`]) ne dépend pas de Tauri et se teste seul ; la fonctionnalité `app`
//! ajoute la vue web, les commandes et le trousseau du système (`app`, `keyring_store`).
//! Contrat des commandes : `README.md`.

pub mod auth_contract;
pub mod base_url;
pub mod error;
pub mod http;
pub mod instance_info;
pub mod navigation;
pub mod registry;
pub mod save;
pub mod shell;
pub mod token_store;
pub mod version;

#[cfg(feature = "app")]
mod app;
#[cfg(feature = "app")]
mod device;
#[cfg(all(feature = "app", not(target_os = "ios")))]
mod keyring_store;

#[cfg(feature = "app")]
pub use app::run;

#[cfg(test)]
mod tests;

// Sur mobile, la bibliothèque **est** l'application : la construire sans `app` produirait un APK
// vide. `tauri android build` (CLI 2.13) n'applique pas `build.features` de `tauri.conf.json` à
// sa compilation Rust : passer `--features app` (voir README.md).
#[cfg(all(any(target_os = "android", target_os = "ios"), not(feature = "app")))]
compile_error!("construire pour mobile avec `--features app` (voir frontend/src-tauri/README.md)");
