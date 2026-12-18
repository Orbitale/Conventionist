//! Tests du cœur de la coquille. Les tests « réseau » parlent à un petit serveur HTTP local
//! (`server`), donc en `http` : ils n'existent que dans les constructions de débogage, les seules
//! où l'exception `http` locale est compilée.

mod base_url;
mod instance_info;
mod navigation;
mod registry;
mod review;
mod save;
#[cfg(debug_assertions)]
mod server;
#[cfg(debug_assertions)]
mod shell;
mod token_store;

use std::path::{Path, PathBuf};

/// Répertoire temporaire supprimé en fin de test.
pub struct TempDir(PathBuf);

impl TempDir {
    pub fn new() -> Self {
        let path =
            std::env::temp_dir().join(format!("conventionist-test-{}", uuid::Uuid::new_v4()));
        std::fs::create_dir_all(&path).unwrap();
        TempDir(path)
    }

    pub fn path(&self) -> &Path {
        &self.0
    }

    /// Contenu de tous les fichiers du répertoire (récursivement), concaténé.
    pub fn all_content(&self) -> String {
        fn visit(dir: &Path, out: &mut String) {
            for entry in std::fs::read_dir(dir).unwrap() {
                let path = entry.unwrap().path();
                if path.is_dir() {
                    visit(&path, out);
                } else {
                    out.push_str(&String::from_utf8_lossy(&std::fs::read(&path).unwrap()));
                }
            }
        }
        let mut out = String::new();
        visit(&self.0, &mut out);
        out
    }
}

impl Drop for TempDir {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.0);
    }
}
