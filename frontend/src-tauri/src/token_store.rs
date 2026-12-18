//! Conservation des jetons de session, côté natif uniquement (SEC-11, SEC-20 b).
//!
//! - [`Secret`] n'implémente ni `Serialize` ni `Display`, et son `Debug` est masqué : un jeton ne
//!   peut pas partir vers la vue par une valeur de retour, une erreur ou un journal.
//! - [`TokenStore`] est le stockage de la plateforme : trousseau du système sur ordinateur
//!   (`crate::keyring_store`), fichier privé exclu des sauvegardes sur mobile
//!   ([`FileTokenStore`]), mémoire seule en repli et dans les tests ([`MemoryTokenStore`]).
//! - [`TokenVault`] range un jeton **par origine exacte** d'instance, plus la file des révocations
//!   en attente (déconnexion hors ligne, FS HL-04).

use std::collections::{BTreeMap, HashMap};
use std::path::PathBuf;
use std::sync::{Mutex, MutexGuard, PoisonError};

use serde::{Deserialize, Serialize};

use crate::registry::write_private_file;

const MAX_SECRET_BYTES: usize = 4096;
/// Révocations en attente conservées au plus.
pub const MAX_PENDING_REVOCATIONS: usize = 8;
/// Au-delà de la durée absolue d'une session d'application (180 jours, SEC-11), le jeton est
/// expiré côté serveur : la révocation en attente est abandonnée.
pub const PENDING_REVOCATION_TTL_SECONDS: u64 = 180 * 24 * 3600;

const SESSION_KEY_PREFIX: &str = "session ";
const REVOCATIONS_KEY: &str = "pending-revocations";

/// Un jeton de session. Volontairement ni `Serialize`, ni `Display`.
#[derive(Clone, PartialEq, Eq)]
pub struct Secret(String);

impl Secret {
    /// `None` si la valeur ne peut pas être un jeton : vide, trop longue, ou contenant autre chose
    /// que de l'ASCII visible (elle doit tenir dans un en-tête `Authorization`).
    pub fn new(value: &str) -> Option<Self> {
        let value = value.trim();
        let valid = !value.is_empty()
            && value.len() <= MAX_SECRET_BYTES
            && value.bytes().all(|b| b.is_ascii_graphic());
        valid.then(|| Secret(value.to_string()))
    }

    /// La valeur, pour l'en-tête `Authorization` et le stockage natif — jamais pour la vue.
    pub fn expose(&self) -> &str {
        &self.0
    }
}

impl std::fmt::Debug for Secret {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("Secret(***)")
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum StorageKind {
    /// Trousseau du système (ordinateur) ou Android Keystore.
    Keyring,
    /// Fichier du répertoire privé de l'application, exclu des sauvegardes (mobile).
    PrivateFile,
    /// Mémoire du processus : la session ne survit pas à la fermeture de l'application.
    Memory,
}

#[derive(Debug)]
pub struct StoreError(pub String);

impl std::fmt::Display for StoreError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str(&self.0)
    }
}

/// Stockage clé → valeur secrète de la plateforme.
pub trait TokenStore: Send + Sync {
    fn kind(&self) -> StorageKind;
    fn get(&self, key: &str) -> Result<Option<String>, StoreError>;
    fn set(&self, key: &str, value: &str) -> Result<(), StoreError>;
    /// Supprimer une clé absente n'est pas une erreur.
    fn delete(&self, key: &str) -> Result<(), StoreError>;
}

/// Mémoire seule : tests, et repli quand le trousseau du système est indisponible.
#[derive(Default)]
pub struct MemoryTokenStore(Mutex<HashMap<String, String>>);

impl TokenStore for MemoryTokenStore {
    fn kind(&self) -> StorageKind {
        StorageKind::Memory
    }

    fn get(&self, key: &str) -> Result<Option<String>, StoreError> {
        Ok(lock(&self.0).get(key).cloned())
    }

    fn set(&self, key: &str, value: &str) -> Result<(), StoreError> {
        lock(&self.0).insert(key.to_string(), value.to_string());
        Ok(())
    }

    fn delete(&self, key: &str) -> Result<(), StoreError> {
        lock(&self.0).remove(key);
        Ok(())
    }
}

/// Fichier JSON du répertoire privé de l'application (mode 0600, écriture atomique). Sur Android,
/// le répertoire est `<données de l'application>/no_backup`, que le système exclut de la sauvegarde
/// automatique et du transfert d'appareil (`Context.getNoBackupFilesDir()`).
pub struct FileTokenStore {
    path: PathBuf,
    guard: Mutex<()>,
}

#[derive(Default, Serialize, Deserialize)]
struct TokenFile {
    #[serde(default)]
    entries: BTreeMap<String, String>,
}

impl FileTokenStore {
    pub const FILE_NAME: &'static str = "session-tokens.json";

    pub fn new(directory: impl Into<PathBuf>) -> Self {
        FileTokenStore {
            path: directory.into().join(Self::FILE_NAME),
            guard: Mutex::new(()),
        }
    }

    fn read(&self) -> Result<TokenFile, StoreError> {
        match std::fs::read(&self.path) {
            // Un fichier illisible vaut « aucune session » : il sera réécrit.
            Ok(content) => Ok(serde_json::from_slice(&content).unwrap_or_default()),
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => Ok(TokenFile::default()),
            Err(e) => Err(StoreError(format!("cannot read the token file: {e}"))),
        }
    }

    fn write(&self, file: &TokenFile) -> Result<(), StoreError> {
        if file.entries.is_empty() {
            return match std::fs::remove_file(&self.path) {
                Ok(()) => Ok(()),
                Err(e) if e.kind() == std::io::ErrorKind::NotFound => Ok(()),
                Err(e) => Err(StoreError(format!("cannot delete the token file: {e}"))),
            };
        }
        let json = serde_json::to_vec(file)
            .map_err(|e| StoreError(format!("cannot serialise the token file: {e}")))?;
        write_private_file(&self.path, &json)
            .map_err(|e| StoreError(format!("cannot write the token file: {e}")))
    }
}

impl TokenStore for FileTokenStore {
    fn kind(&self) -> StorageKind {
        StorageKind::PrivateFile
    }

    fn get(&self, key: &str) -> Result<Option<String>, StoreError> {
        let _guard = lock(&self.guard);
        Ok(self.read()?.entries.remove(key))
    }

    fn set(&self, key: &str, value: &str) -> Result<(), StoreError> {
        let _guard = lock(&self.guard);
        let mut file = self.read()?;
        file.entries.insert(key.to_string(), value.to_string());
        self.write(&file)
    }

    fn delete(&self, key: &str) -> Result<(), StoreError> {
        let _guard = lock(&self.guard);
        let mut file = self.read()?;
        if file.entries.remove(key).is_some() {
            self.write(&file)?;
        }
        Ok(())
    }
}

fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(PoisonError::into_inner)
}

/// Révocation à envoyer à l'instance qui a émis le jeton, dès qu'elle est joignable.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct PendingRevocation {
    /// URL de base normalisée de l'instance émettrice.
    pub base_url: String,
    pub token: Secret,
    pub queued_at: u64,
}

#[derive(Serialize, Deserialize)]
struct StoredRevocation {
    base_url: String,
    token: String,
    queued_at: u64,
}

/// Jetons par origine d'instance et révocations en attente, au-dessus d'un [`TokenStore`].
///
/// Les sessions lues sont gardées en mémoire : lister les instances n'interroge pas le trousseau à
/// chaque fois.
pub struct TokenVault {
    store: Box<dyn TokenStore>,
    sessions: Mutex<HashMap<String, Option<Secret>>>,
    /// File des révocations, lue une fois puis gardée en mémoire.
    revocations: Mutex<Option<Vec<PendingRevocation>>>,
}

impl TokenVault {
    pub fn new(store: Box<dyn TokenStore>) -> Self {
        TokenVault {
            store,
            sessions: Mutex::new(HashMap::new()),
            revocations: Mutex::new(None),
        }
    }

    pub fn kind(&self) -> StorageKind {
        self.store.kind()
    }

    fn session_key(origin: &str) -> String {
        format!("{SESSION_KEY_PREFIX}{origin}")
    }

    /// Le jeton de l'instance d'origine `origin`. Un stockage illisible vaut « non connecté ».
    pub fn session(&self, origin: &str) -> Option<Secret> {
        let mut sessions = lock(&self.sessions);
        if let Some(cached) = sessions.get(origin) {
            return cached.clone();
        }
        let secret = match self.store.get(&Self::session_key(origin)) {
            Ok(value) => value.as_deref().and_then(Secret::new),
            Err(error) => {
                eprintln!("[conventionist] token store: {error}");
                return None;
            }
        };
        sessions.insert(origin.to_string(), secret.clone());
        secret
    }

    pub fn set_session(&self, origin: &str, token: &Secret) -> Result<(), StoreError> {
        let mut sessions = lock(&self.sessions);
        self.store.set(&Self::session_key(origin), token.expose())?;
        sessions.insert(origin.to_string(), Some(token.clone()));
        Ok(())
    }

    /// Oublie le jeton de `origin` et le renvoie s'il existait. La mémoire est purgée même si le
    /// stockage échoue (l'erreur est alors renvoyée avec le jeton retiré).
    pub fn take_session(&self, origin: &str) -> (Option<Secret>, Result<(), StoreError>) {
        let current = self.session(origin);
        let mut sessions = lock(&self.sessions);
        sessions.insert(origin.to_string(), None);
        (current, self.store.delete(&Self::session_key(origin)))
    }

    /// Oublie le jeton de `origin` s'il est encore `token` (réponse 401 à une requête qui le
    /// portait : une connexion plus récente n'est pas effacée).
    pub fn forget_session_if(&self, origin: &str, token: &Secret) -> bool {
        if self.session(origin).as_ref() != Some(token) {
            return false;
        }
        let (_, result) = self.take_session(origin);
        if let Err(error) = result {
            eprintln!("[conventionist] token store: {error}");
        }
        true
    }

    fn load_revocations(&self) -> Vec<PendingRevocation> {
        let stored: Vec<StoredRevocation> = match self.store.get(REVOCATIONS_KEY) {
            Ok(Some(json)) => serde_json::from_str(&json).unwrap_or_default(),
            Ok(None) => Vec::new(),
            Err(error) => {
                eprintln!("[conventionist] token store: {error}");
                Vec::new()
            }
        };
        stored
            .into_iter()
            .filter_map(|s| {
                Some(PendingRevocation {
                    base_url: s.base_url,
                    token: Secret::new(&s.token)?,
                    queued_at: s.queued_at,
                })
            })
            .collect()
    }

    fn store_revocations(&self, pending: &[PendingRevocation]) -> Result<(), StoreError> {
        if pending.is_empty() {
            return self.store.delete(REVOCATIONS_KEY);
        }
        let stored: Vec<StoredRevocation> = pending
            .iter()
            .map(|p| StoredRevocation {
                base_url: p.base_url.clone(),
                token: p.token.expose().to_string(),
                queued_at: p.queued_at,
            })
            .collect();
        let json = serde_json::to_string(&stored)
            .map_err(|e| StoreError(format!("cannot serialise the revocations: {e}")))?;
        self.store.set(REVOCATIONS_KEY, &json)
    }

    /// Applique `change` à la file, en mémoire puis dans le stockage.
    fn change_revocations(
        &self,
        change: impl FnOnce(&mut Vec<PendingRevocation>),
    ) -> Result<(), StoreError> {
        let mut guard = lock(&self.revocations);
        let pending = guard.get_or_insert_with(|| self.load_revocations());
        let before = pending.clone();
        change(pending);
        if *pending == before {
            return Ok(());
        }
        self.store_revocations(pending)
    }

    pub fn pending_revocations(&self) -> Vec<PendingRevocation> {
        lock(&self.revocations)
            .get_or_insert_with(|| self.load_revocations())
            .clone()
    }

    /// Ajoute une révocation ; au-delà de la limite, les plus anciennes sont abandonnées.
    pub fn queue_revocation(&self, revocation: PendingRevocation) -> Result<(), StoreError> {
        self.change_revocations(|pending| {
            pending.push(revocation);
            let excess = pending.len().saturating_sub(MAX_PENDING_REVOCATIONS);
            pending.drain(..excess);
        })
    }

    /// Ne garde dans la file que les révocations pour lesquelles `keep` est vrai.
    pub fn retain_revocations(
        &self,
        keep: impl Fn(&PendingRevocation) -> bool,
    ) -> Result<(), StoreError> {
        self.change_revocations(|pending| pending.retain(|p| keep(p)))
    }
}
