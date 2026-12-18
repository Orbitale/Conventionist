//! Jetons dans le trousseau du système (SEC-11) : Secret Service sous Linux et BSD (GNOME Keyring,
//! KWallet…), trousseau de macOS, gestionnaire d'identifiants de Windows, et sur Android un fichier
//! privé chiffré par une clé de l'Android Keystore, que le système ne laisse pas sortir.
//!
//! Sur ordinateur, si aucun trousseau n'est joignable (session sans Secret Service, par exemple), la
//! coquille se replie sur la mémoire du processus : rien n'est écrit en clair sur le disque, et la session ne
//! survit pas à la fermeture de l'application (`session_state().persistent == false`).

use std::sync::Arc;

use keyring_core::{CredentialStore, Entry, Error};

#[cfg(target_os = "android")]
use crate::token_store::FileTokenStore;
#[cfg(not(target_os = "android"))]
use crate::token_store::MemoryTokenStore;
use crate::token_store::{StorageKind, StoreError, TokenStore};

/// « Service » des entrées du trousseau ; le « compte » est la clé du jeton (origine d'instance).
const SERVICE: &str = "com.orbitale.conventionist";

pub struct KeyringTokenStore {
    store: Arc<CredentialStore>,
}

fn platform_store() -> keyring_core::Result<Arc<CredentialStore>> {
    #[cfg(target_os = "macos")]
    {
        Ok(apple_native_keyring_store::keychain::Store::new()?)
    }
    #[cfg(target_os = "windows")]
    {
        Ok(windows_native_keyring_store::Store::new()?)
    }
    #[cfg(target_os = "android")]
    {
        // Contexte Android fourni par tao au démarrage de l'activité.
        Ok(android_native_keyring_store::Store::new()?)
    }
    #[cfg(not(any(target_os = "macos", target_os = "windows", target_os = "android")))]
    {
        Ok(zbus_secret_service_keyring_store::Store::new()?)
    }
}

impl KeyringTokenStore {
    fn entry(&self, key: &str) -> Result<Entry, StoreError> {
        Entry::new_in_store(&self.store, SERVICE, key).map_err(error)
    }
}

fn error(error: Error) -> StoreError {
    StoreError(format!("system keyring: {error}"))
}

impl TokenStore for KeyringTokenStore {
    fn kind(&self) -> StorageKind {
        StorageKind::Keyring
    }

    fn get(&self, key: &str) -> Result<Option<String>, StoreError> {
        match self.entry(key)?.get_password() {
            Ok(value) => Ok(Some(value)),
            Err(Error::NoEntry) => Ok(None),
            Err(e) => Err(error(e)),
        }
    }

    fn set(&self, key: &str, value: &str) -> Result<(), StoreError> {
        self.entry(key)?.set_password(value).map_err(error)
    }

    fn delete(&self, key: &str) -> Result<(), StoreError> {
        match self.entry(key)?.delete_credential() {
            Ok(()) | Err(Error::NoEntry) => Ok(()),
            Err(e) => Err(error(e)),
        }
    }
}

fn open_keyring() -> Result<KeyringTokenStore, StoreError> {
    platform_store()
        .map(|store| KeyringTokenStore { store })
        .map_err(error)
        // Une lecture d'essai : le trousseau peut exister sans être joignable ou déverrouillable.
        .and_then(|keyring| keyring.get("availability-check").map(|_| keyring))
}

/// L'Android Keystore s'il répond, sinon le fichier privé de `directory` (`no_backup`), minimum
/// exigé par SEC-11 : quelques appareils ont un Keystore défaillant, et sans jeton conservé le
/// démarrage hors ligne (FS HL-02) y serait impossible.
#[cfg(target_os = "android")]
pub fn open_android_store(directory: std::path::PathBuf) -> Box<dyn TokenStore> {
    match open_keyring() {
        Ok(keyring) => {
            // Un repli passé ne doit pas laisser de jeton en clair derrière lui.
            let _ = std::fs::remove_file(directory.join(FileTokenStore::FILE_NAME));
            Box::new(keyring)
        }
        Err(error) => {
            eprintln!("[conventionist] {error}: sessions are kept in the private file");
            Box::new(FileTokenStore::new(directory))
        }
    }
}

/// Le trousseau du système s'il répond, sinon la mémoire du processus.
#[cfg(not(target_os = "android"))]
pub fn open_desktop_store() -> Box<dyn TokenStore> {
    match open_keyring() {
        Ok(keyring) => Box::new(keyring),
        Err(error) => {
            eprintln!(
                "[conventionist] {error}: sessions are kept in memory only, until the app closes"
            );
            Box::new(MemoryTokenStore::default())
        }
    }
}
