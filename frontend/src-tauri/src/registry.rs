//! Registre des instances (ARCHITECTURE §4.5, FS MOB-02 et MOB-03) : le fichier `instances.json`
//! du répertoire de configuration de l'application, écrit de façon atomique.
//!
//! Il ne contient **aucun jeton** (voir `crate::token_store`) : seulement l'URL normalisée, le nom
//! donné par l'utilisateur et les informations publiques relevées sur l'instance. Une seule
//! instance par origine exacte : c'est ce qui rend le cloisonnement par origine (SEC-20 e) sans
//! ambiguïté.

use std::path::{Path, PathBuf};
use std::sync::{Mutex, MutexGuard, PoisonError};

use serde::{Deserialize, Serialize};

use crate::base_url::{BaseUrl, SchemePolicy};
use crate::error::{ErrorCode, ShellError, ShellResult};
use crate::instance_info::{inert_text, InstanceInfo, MAX_NAME_CHARS};

pub const REGISTRY_FILE_NAME: &str = "instances.json";
pub const REGISTRY_VERSION: u32 = 2;
/// Nombre maximal d'instances enregistrées.
pub const MAX_INSTANCES: usize = 50;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct StoredInstance {
    pub id: String,
    /// URL de base normalisée (`BaseUrl::as_str`).
    pub base_url: String,
    /// Nom choisi par l'utilisateur (« renommer ») ; `None` : le nom annoncé par l'instance.
    #[serde(default)]
    pub label: Option<String>,
    pub info: InstanceInfo,
    /// Secondes depuis l'époque Unix.
    pub created_at: u64,
    /// Dernière lecture réussie de `GET /api/instance`.
    pub refreshed_at: u64,
}

impl StoredInstance {
    pub fn display_name(&self) -> &str {
        self.label.as_deref().unwrap_or(&self.info.name)
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Registry {
    pub version: u32,
    /// `None` : aucune instance choisie (premier lancement, ou instance active retirée).
    #[serde(default)]
    pub active_id: Option<String>,
    #[serde(default)]
    pub instances: Vec<StoredInstance>,
}

impl Default for Registry {
    fn default() -> Self {
        Registry {
            version: REGISTRY_VERSION,
            active_id: None,
            instances: Vec::new(),
        }
    }
}

impl Registry {
    pub fn find(&self, id: &str) -> ShellResult<&StoredInstance> {
        self.instances
            .iter()
            .find(|i| i.id == id)
            .ok_or_else(ShellError::not_found)
    }

    fn find_mut(&mut self, id: &str) -> ShellResult<&mut StoredInstance> {
        self.instances
            .iter_mut()
            .find(|i| i.id == id)
            .ok_or_else(ShellError::not_found)
    }

    pub fn active(&self) -> Option<&StoredInstance> {
        let id = self.active_id.as_deref()?;
        self.instances.iter().find(|i| i.id == id)
    }

    /// Rétablit les invariants d'un fichier modifié à la main ou écrit par une autre construction :
    /// chaque URL est renormalisée avec la politique de **cette** construction (une instance
    /// `http` locale enregistrée en débogage disparaît en production), une seule instance par
    /// origine, une instance active qui existe. Renvoie `true` si quelque chose a changé.
    pub fn repair(&mut self, policy: SchemePolicy) -> bool {
        let before = self.clone();
        self.version = REGISTRY_VERSION;
        let mut origins: Vec<String> = Vec::new();
        self.instances.retain_mut(|instance| {
            let Ok(base) = BaseUrl::parse(&instance.base_url, policy) else {
                return false;
            };
            if instance.id.is_empty() || origins.iter().any(|o| o == base.origin()) {
                return false;
            }
            origins.push(base.origin().to_string());
            instance.base_url = base.as_str().to_string();
            instance.info.name = inert_text(&instance.info.name, MAX_NAME_CHARS);
            instance.label = instance
                .label
                .as_deref()
                .map(|label| inert_text(label, MAX_NAME_CHARS))
                .filter(|label| !label.is_empty());
            true
        });
        if self.active().is_none() {
            self.active_id = None;
        }
        *self != before
    }

    /// Enregistre une instance ; la première devient active. `duplicate_instance` si son origine
    /// est déjà enregistrée.
    pub fn add(
        &mut self,
        base: &BaseUrl,
        info: InstanceInfo,
        id: String,
        now: u64,
        policy: SchemePolicy,
    ) -> ShellResult<StoredInstance> {
        let duplicate = self.instances.iter().find(|existing| {
            BaseUrl::parse(&existing.base_url, policy).is_ok_and(|b| b.origin() == base.origin())
        });
        if let Some(existing) = duplicate {
            return Err(ShellError::new(
                ErrorCode::DuplicateInstance,
                "an instance with the same origin is already registered",
            )
            .with_details(serde_json::json!({ "instanceId": existing.id })));
        }
        if self.instances.len() >= MAX_INSTANCES {
            return Err(ShellError::invalid_params("too many instances"));
        }
        let stored = StoredInstance {
            id,
            base_url: base.as_str().to_string(),
            label: None,
            info,
            created_at: now,
            refreshed_at: now,
        };
        if self.active().is_none() {
            self.active_id = Some(stored.id.clone());
        }
        self.instances.push(stored.clone());
        Ok(stored)
    }

    pub fn select(&mut self, id: &str) -> ShellResult<()> {
        self.find(id)?;
        self.active_id = Some(id.to_string());
        Ok(())
    }

    /// Renomme ; un nom vide rétablit le nom annoncé par l'instance.
    pub fn rename(&mut self, id: &str, label: &str) -> ShellResult<()> {
        if label.chars().count() > 4 * MAX_NAME_CHARS {
            return Err(ShellError::invalid_params("name too long"));
        }
        let label = inert_text(label, MAX_NAME_CHARS);
        self.find_mut(id)?.label = (!label.is_empty()).then_some(label);
        Ok(())
    }

    pub fn update_info(&mut self, id: &str, info: InstanceInfo, now: u64) -> ShellResult<()> {
        let instance = self.find_mut(id)?;
        instance.info = info;
        instance.refreshed_at = now;
        Ok(())
    }

    /// Retire une instance ; si elle était active, plus aucune ne l'est.
    pub fn remove(&mut self, id: &str) -> ShellResult<StoredInstance> {
        let position = self
            .instances
            .iter()
            .position(|i| i.id == id)
            .ok_or_else(ShellError::not_found)?;
        let removed = self.instances.remove(position);
        if self.active_id.as_deref() == Some(id) {
            self.active_id = None;
        }
        Ok(removed)
    }
}

/// Écrit `content` dans `path` de façon atomique (fichier temporaire puis renommage), lisible par
/// le seul utilisateur sous Unix.
pub fn write_private_file(path: &Path, content: &[u8]) -> std::io::Result<()> {
    use std::io::Write;

    if let Some(parent) = path.parent().filter(|p| !p.as_os_str().is_empty()) {
        std::fs::create_dir_all(parent)?;
    }
    let mut tmp = path.as_os_str().to_os_string();
    tmp.push(".tmp");
    let tmp = PathBuf::from(tmp);
    let mut options = std::fs::OpenOptions::new();
    options.write(true).create(true).truncate(true);
    #[cfg(unix)]
    {
        use std::os::unix::fs::OpenOptionsExt;
        options.mode(0o600);
    }
    let write = || -> std::io::Result<()> {
        let mut file = options.open(&tmp)?;
        file.write_all(content)?;
        file.sync_all()?;
        drop(file);
        std::fs::rename(&tmp, path)
    };
    write().inspect_err(|_| {
        let _ = std::fs::remove_file(&tmp);
    })
}

/// Écarte un registre illisible. Celui de l'ancienne application (mode « local », format 1)
/// contenait les jetons de session : il est **supprimé**. Tout autre fichier est mis de côté
/// (`instances.json.invalid`).
fn discard_unreadable(path: &Path, content: &[u8]) -> ShellResult<()> {
    let legacy_with_tokens = serde_json::from_slice::<serde_json::Value>(content)
        .is_ok_and(|json| json.get("tokens").is_some());
    if legacy_with_tokens {
        return std::fs::remove_file(path)
            .map_err(|e| ShellError::storage("cannot delete the legacy registry", e));
    }
    let mut backup = path.as_os_str().to_os_string();
    backup.push(".invalid");
    std::fs::rename(path, PathBuf::from(backup))
        .map_err(|e| ShellError::storage("cannot set the invalid registry aside", e))
}

/// Le registre et son fichier : le fichier et la mémoire ne divergent jamais, même si l'écriture
/// échoue.
pub struct RegistryFile {
    path: PathBuf,
    policy: SchemePolicy,
    registry: Mutex<Registry>,
}

impl RegistryFile {
    /// Charge `instances.json` de `config_dir`. Un fichier illisible est écarté
    /// ([`discard_unreadable`]) et remplacé par un registre vide.
    pub fn open(config_dir: &Path, policy: SchemePolicy) -> ShellResult<Self> {
        let path = config_dir.join(REGISTRY_FILE_NAME);
        let (mut registry, mut dirty) = match std::fs::read(&path) {
            Ok(content) => match serde_json::from_slice::<Registry>(&content) {
                Ok(registry) => (registry, false),
                Err(error) => {
                    eprintln!(
                        "[conventionist] invalid instance registry ({error}): starting empty"
                    );
                    discard_unreadable(&path, &content)?;
                    (Registry::default(), true)
                }
            },
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => (Registry::default(), false),
            Err(e) => return Err(ShellError::storage("cannot read the instance registry", e)),
        };
        dirty |= registry.repair(policy);
        let file = RegistryFile {
            path,
            policy,
            registry: Mutex::new(registry),
        };
        if dirty {
            file.save(&file.lock())?;
        }
        Ok(file)
    }

    pub fn policy(&self) -> SchemePolicy {
        self.policy
    }

    fn lock(&self) -> MutexGuard<'_, Registry> {
        self.registry.lock().unwrap_or_else(PoisonError::into_inner)
    }

    fn save(&self, registry: &Registry) -> ShellResult<()> {
        let json = serde_json::to_vec_pretty(registry)
            .map_err(|e| ShellError::storage("cannot serialise the instance registry", e))?;
        write_private_file(&self.path, &json)
            .map_err(|e| ShellError::storage("cannot write the instance registry", e))
    }

    pub fn snapshot(&self) -> Registry {
        self.lock().clone()
    }

    /// Applique `change` à une copie, l'écrit, puis la garde.
    pub fn update<T>(
        &self,
        change: impl FnOnce(&mut Registry) -> ShellResult<T>,
    ) -> ShellResult<T> {
        let mut guard = self.lock();
        let mut next = guard.clone();
        let result = change(&mut next)?;
        if next != *guard {
            self.save(&next)?;
            *guard = next;
        }
        Ok(result)
    }
}
