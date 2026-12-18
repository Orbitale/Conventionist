//! Registry of the Conventionist instances of the Tauri app (`docs/INSTANCES.md` §1–§2): a local
//! instance is a SQLite database of the device, a remote one a Conventionist web server reached by
//! `remote_call` (`crate::remote`). The registry is the JSON file `instances.json` of the app config
//! directory, written atomically; it also keeps the session tokens of the remote instances, which
//! the JavaScript side never sees.
//!
//! Everything here is plain Rust over directories given by the caller (temporary directories in
//! the tests); the Tauri wrappers (`crate::app_commands`) only resolve the platform directories.

use std::collections::BTreeMap;
use std::path::{Path, PathBuf};
use std::sync::{Mutex, MutexGuard, PoisonError};

use chrono::NaiveDateTime;
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::args::Args;
use crate::db::{self, DbState};
use crate::error::{AppError, AppResult, Violation};
use crate::sql::format_db_datetime;
use crate::validation::{collect, js_trim};

pub const REGISTRY_FILE_NAME: &str = "instances.json";
pub const REGISTRY_VERSION: u32 = 1;
/// Name of the instance created at first launch.
pub const DEFAULT_INSTANCE_NAME: &str = "Conventionist";
/// Id of the instance created at first launch: the one whose database is the historical
/// `conventionist.db` of the app data directory (existing installs keep their data).
pub const DEFAULT_INSTANCE_ID: &str = "00000000-0000-4000-8000-000000000000";
/// Directory (in the app data directory) of the databases of the other local instances.
pub const INSTANCES_DIR_NAME: &str = "instances";
pub const MAX_NAME_LENGTH: usize = 100;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum InstanceKind {
    Local,
    Remote,
}

impl InstanceKind {
    fn parse(value: &str) -> Option<Self> {
        match value {
            "local" => Some(InstanceKind::Local),
            "remote" => Some(InstanceKind::Remote),
            _ => None,
        }
    }
}

/// An instance as stored in `instances.json`.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct StoredInstance {
    pub id: String,
    pub name: String,
    pub kind: InstanceKind,
    pub url: Option<String>,
    pub created_at: String,
}

/// The content of `instances.json`.
#[derive(Debug, Clone, PartialEq, Serialize, Deserialize)]
pub struct Registry {
    pub version: u32,
    pub active_id: String,
    pub instances: Vec<StoredInstance>,
    #[serde(default)]
    pub tokens: BTreeMap<String, String>,
    /// Last local instance selected: its database stays open while a remote instance is active
    /// (internal, not part of the API).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub last_local_id: Option<String>,
}

/// `Instance` of `src/lib/types.ts`.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Instance {
    pub id: String,
    pub name: String,
    pub kind: InstanceKind,
    pub url: Option<String>,
    pub created_at: String,
    /// A remote instance with a session token; always `false` for a local instance.
    pub logged_in: bool,
}

/// `InstancesState` of `src/lib/types.ts`.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct InstancesState {
    pub active_id: String,
    /// Ordered by `created_at`, then name.
    pub instances: Vec<Instance>,
}

/// A validated `InstancePayload`.
#[derive(Debug, Clone, PartialEq)]
pub struct InstanceInput {
    pub name: String,
    pub kind: InstanceKind,
    /// Normalised URL of a remote instance, `None` for a local one.
    pub url: Option<String>,
}

/// What `remote_call` needs to reach the active remote instance.
#[derive(Debug, Clone, PartialEq)]
pub struct RemoteTarget {
    pub instance_id: String,
    pub url: String,
    pub token: Option<String>,
}

impl Registry {
    /// First launch: one local instance, active, on the historical database.
    pub fn with_default_instance(now: &NaiveDateTime) -> Self {
        Registry {
            version: REGISTRY_VERSION,
            active_id: DEFAULT_INSTANCE_ID.to_string(),
            instances: vec![StoredInstance {
                id: DEFAULT_INSTANCE_ID.to_string(),
                name: DEFAULT_INSTANCE_NAME.to_string(),
                kind: InstanceKind::Local,
                url: None,
                created_at: format_db_datetime(now),
            }],
            tokens: BTreeMap::new(),
            last_local_id: Some(DEFAULT_INSTANCE_ID.to_string()),
        }
    }

    pub fn find(&self, id: &str) -> Option<&StoredInstance> {
        self.instances.iter().find(|i| i.id == id)
    }

    fn find_or_404(&self, id: &str) -> AppResult<&StoredInstance> {
        self.find(id).ok_or_else(AppError::not_found)
    }

    pub fn active(&self) -> Option<&StoredInstance> {
        self.find(&self.active_id)
    }

    /// Restores the invariants of a file edited by hand or by an older version: at least one
    /// instance, an existing active instance, tokens only for remote instances, an existing local
    /// `last_local_id`. Returns whether something changed.
    pub fn repair(&mut self, now: &NaiveDateTime) -> bool {
        let before = self.clone();
        if self.instances.is_empty() {
            *self = Registry::with_default_instance(now);
            return true;
        }
        self.version = REGISTRY_VERSION;
        for instance in &mut self.instances {
            if instance.kind == InstanceKind::Local {
                instance.url = None;
            }
        }
        if self.active().is_none() {
            self.active_id = self.instances[0].id.clone();
        }
        let remote_ids: Vec<String> = self
            .instances
            .iter()
            .filter(|i| i.kind == InstanceKind::Remote)
            .map(|i| i.id.clone())
            .collect();
        self.tokens
            .retain(|id, token| remote_ids.contains(id) && !token.is_empty());
        if let Some(active) = self.active().filter(|i| i.kind == InstanceKind::Local) {
            self.last_local_id = Some(active.id.clone());
        }
        let last_local_exists = self
            .last_local_id
            .as_deref()
            .is_some_and(|id| self.find(id).is_some_and(|i| i.kind == InstanceKind::Local));
        if !last_local_exists {
            self.last_local_id = None;
        }
        *self != before
    }

    pub fn to_instance(&self, stored: &StoredInstance) -> Instance {
        Instance {
            id: stored.id.clone(),
            name: stored.name.clone(),
            kind: stored.kind,
            url: stored.url.clone(),
            created_at: stored.created_at.clone(),
            logged_in: stored.kind == InstanceKind::Remote && self.tokens.contains_key(&stored.id),
        }
    }

    pub fn state(&self) -> InstancesState {
        let mut instances: Vec<Instance> =
            self.instances.iter().map(|i| self.to_instance(i)).collect();
        instances.sort_by(|a, b| {
            a.created_at
                .cmp(&b.created_at)
                .then_with(|| a.name.to_lowercase().cmp(&b.name.to_lowercase()))
                .then_with(|| a.name.cmp(&b.name))
                .then_with(|| a.id.cmp(&b.id))
        });
        InstancesState {
            active_id: self.active_id.clone(),
            instances,
        }
    }

    /// The active instance when it is remote (`remote_call`).
    pub fn remote_target(&self) -> Option<RemoteTarget> {
        let active = self.active()?;
        match (active.kind, &active.url) {
            (InstanceKind::Remote, Some(url)) => Some(RemoteTarget {
                instance_id: active.id.clone(),
                url: url.clone(),
                token: self.tokens.get(&active.id).cloned(),
            }),
            _ => None,
        }
    }

    /// Token rules of a `remote_call` response (§3): the `X-Conventionist-Session` header, when
    /// present, becomes the token (empty → cleared); a 401 clears it too. `url` is the URL the
    /// request was sent to: if the instance changed meanwhile (removed, other URL), nothing is
    /// stored. Returns whether the registry changed.
    pub fn apply_session_response(
        &mut self,
        instance_id: &str,
        url: &str,
        status: u16,
        session_header: Option<&str>,
    ) -> bool {
        let same_target = self
            .find(instance_id)
            .is_some_and(|i| i.kind == InstanceKind::Remote && i.url.as_deref() == Some(url));
        if !same_target {
            return false;
        }
        let before = self.tokens.get(instance_id).cloned();
        match session_header.map(str::trim) {
            Some("") => {
                self.tokens.remove(instance_id);
            }
            Some(token) => {
                self.tokens
                    .insert(instance_id.to_string(), token.to_string());
            }
            None => {}
        }
        if status == 401 {
            self.tokens.remove(instance_id);
        }
        self.tokens.get(instance_id).cloned() != before
    }

    /// Validates an `InstancePayload` (§2): `name` (blank, too long, taken), `kind` (unknown →
    /// `invalid_params`; on update, a change → `validators.cannot_change`), `url` (remote only).
    pub fn validate_payload(
        &self,
        payload: &Value,
        current: Option<&StoredInstance>,
    ) -> AppResult<InstanceInput> {
        let args = Args::object_param("payload", payload)?;
        let raw_name = args.string("name", Some(""))?;
        let kind_value = args.one_of("kind", &["local", "remote"], None)?;
        let kind = InstanceKind::parse(&kind_value)
            .ok_or_else(|| AppError::invalid_params("Invalid argument `payload.kind`"))?;
        let raw_url = args.string_or_null("url")?;

        let mut violations = Vec::new();
        let name = js_trim(&raw_name).to_string();
        if name.is_empty() {
            violations.push(Violation::new("name", "validators.name_blank"));
        } else if name.encode_utf16().count() > MAX_NAME_LENGTH {
            violations.push(
                Violation::new("name", "validators.too_long").with_param("max", MAX_NAME_LENGTH),
            );
        } else {
            let lower = name.to_lowercase();
            let taken = self
                .instances
                .iter()
                .any(|i| current.is_none_or(|c| c.id != i.id) && i.name.to_lowercase() == lower);
            if taken {
                violations.push(Violation::new("name", "validators.instance_name_taken"));
            }
        }
        if current.is_some_and(|c| c.kind != kind) {
            violations.push(Violation::new("kind", "validators.cannot_change"));
        }
        let url = match kind {
            InstanceKind::Local => None,
            InstanceKind::Remote => match normalize_url(raw_url.as_deref().unwrap_or("")) {
                Ok(url) => Some(url),
                Err(message) => {
                    violations.push(Violation::new("url", message));
                    None
                }
            },
        };
        collect(violations)?;
        Ok(InstanceInput { name, kind, url })
    }
}

/// Validates and normalises the URL of a remote instance: an absolute `http`/`https` URL with a
/// host, without credentials, query or fragment (WHATWG parsing, like JS `new URL()`); scheme and
/// host lower-cased, trailing `/` removed. Errors are the violation messages.
pub fn normalize_url(raw: &str) -> Result<String, &'static str> {
    let raw = js_trim(raw);
    if raw.is_empty() {
        return Err("validators.url_blank");
    }
    let url = url::Url::parse(raw).map_err(|_| "validators.url_invalid")?;
    let valid = matches!(url.scheme(), "http" | "https")
        && url.host_str().is_some_and(|h| !h.is_empty())
        && url.username().is_empty()
        && url.password().is_none()
        && url.query().is_none()
        && url.fragment().is_none();
    if !valid {
        return Err("validators.url_invalid");
    }
    Ok(url.as_str().trim_end_matches('/').to_string())
}

/// Reads `instances.json`: `None` when the file does not exist.
pub fn load_registry(path: &Path) -> Result<Option<Registry>, String> {
    let content = match std::fs::read(path) {
        Ok(content) => content,
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok(None),
        Err(e) => return Err(format!("Failed to read {}: {e}", path.display())),
    };
    serde_json::from_slice(&content)
        .map(Some)
        .map_err(|e| format!("Invalid instance registry {}: {e}", path.display()))
}

/// Writes `instances.json` atomically (temporary file in the same directory, then rename); the
/// file holds session tokens, so it is only readable by the user on Unix.
pub fn save_registry(path: &Path, registry: &Registry) -> Result<(), String> {
    use std::io::Write;

    if let Some(parent) = path.parent().filter(|p| !p.as_os_str().is_empty()) {
        std::fs::create_dir_all(parent)
            .map_err(|e| format!("Failed to create {}: {e}", parent.display()))?;
    }
    let json = serde_json::to_vec_pretty(registry)
        .map_err(|e| format!("Failed to serialise the instance registry: {e}"))?;
    let tmp = path.with_extension("json.tmp");
    let mut options = std::fs::OpenOptions::new();
    options.write(true).create(true).truncate(true);
    #[cfg(unix)]
    {
        use std::os::unix::fs::OpenOptionsExt;
        options.mode(0o600);
    }
    let write = || -> std::io::Result<()> {
        let mut file = options.open(&tmp)?;
        file.write_all(&json)?;
        file.sync_all()?;
        drop(file);
        std::fs::rename(&tmp, path)
    };
    write().map_err(|e| {
        let _ = std::fs::remove_file(&tmp);
        format!("Failed to write {}: {e}", path.display())
    })
}

/// The database file of a local instance: the historical `conventionist.db` for the instance
/// created at first launch, `instances/<id>.db` for the others.
pub fn local_db_path(data_dir: &Path, instance_id: &str) -> PathBuf {
    if instance_id == DEFAULT_INSTANCE_ID {
        data_dir.join(db::DB_FILE_NAME)
    } else {
        data_dir
            .join(INSTANCES_DIR_NAME)
            .join(format!("{instance_id}.db"))
    }
}

/// Deletes a SQLite database and its `-wal` / `-shm` files (missing files are fine).
pub fn delete_db_files(db_path: &Path) -> Result<(), String> {
    let base = db_path.as_os_str().to_os_string();
    let mut paths = vec![db_path.to_path_buf()];
    for suffix in ["-wal", "-shm"] {
        let mut path = base.clone();
        path.push(suffix);
        paths.push(PathBuf::from(path));
    }
    for path in paths {
        match std::fs::remove_file(&path) {
            Ok(()) => {}
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => {}
            Err(e) => return Err(format!("Failed to delete {}: {e}", path.display())),
        }
    }
    Ok(())
}

fn internal(message: String) -> AppError {
    eprintln!("[conventionist] instances: {message}");
    AppError::internal()
}

/// The registry and its directories: the state behind the app's instance commands.
pub struct InstanceStore {
    registry_path: PathBuf,
    data_dir: PathBuf,
    registry: Mutex<Registry>,
}

impl InstanceStore {
    /// Loads `instances.json` of `config_dir`, or creates it at first launch (one local instance
    /// on the historical database). An unreadable file is kept aside (`instances.json.invalid`)
    /// and replaced by a new registry: the databases are untouched.
    pub fn open(config_dir: PathBuf, data_dir: PathBuf, now: &NaiveDateTime) -> AppResult<Self> {
        let registry_path = config_dir.join(REGISTRY_FILE_NAME);
        let (mut registry, mut dirty) = match load_registry(&registry_path) {
            Ok(Some(registry)) => (registry, false),
            Ok(None) => (Registry::with_default_instance(now), true),
            Err(message) => {
                eprintln!("[conventionist] {message}: a new registry is created");
                let backup = registry_path.with_extension("json.invalid");
                if let Err(e) = std::fs::rename(&registry_path, &backup) {
                    return Err(internal(format!(
                        "Failed to move the invalid registry to {}: {e}",
                        backup.display()
                    )));
                }
                (Registry::with_default_instance(now), true)
            }
        };
        dirty |= registry.repair(now);
        if dirty {
            save_registry(&registry_path, &registry).map_err(internal)?;
        }
        Ok(InstanceStore {
            registry_path,
            data_dir,
            registry: Mutex::new(registry),
        })
    }

    pub fn registry_path(&self) -> &Path {
        &self.registry_path
    }

    fn lock(&self) -> MutexGuard<'_, Registry> {
        self.registry.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// Copy of the registry (tests, logs).
    pub fn snapshot(&self) -> Registry {
        self.lock().clone()
    }

    /// Applies `change` to a copy of the registry, saves it, then keeps it: the file and the
    /// memory never disagree, even when the write fails.
    fn update_registry<T>(
        &self,
        guard: &mut MutexGuard<'_, Registry>,
        change: impl FnOnce(&mut Registry) -> T,
    ) -> AppResult<T> {
        let mut next = (**guard).clone();
        let result = change(&mut next);
        if next != **guard {
            save_registry(&self.registry_path, &next).map_err(internal)?;
            **guard = next;
        }
        Ok(result)
    }

    /// The database to open at startup: the active instance's if it is local, else the last local
    /// instance used, else the historical database.
    pub fn startup_db_path(&self) -> PathBuf {
        let registry = self.lock();
        let local = registry
            .active()
            .filter(|i| i.kind == InstanceKind::Local)
            .or_else(|| {
                registry
                    .last_local_id
                    .as_deref()
                    .and_then(|id| registry.find(id))
                    .filter(|i| i.kind == InstanceKind::Local)
            })
            .map(|i| i.id.clone())
            .unwrap_or_else(|| DEFAULT_INSTANCE_ID.to_string());
        local_db_path(&self.data_dir, &local)
    }

    /// `list_instances()` → `InstancesState`
    pub fn list(&self) -> InstancesState {
        self.lock().state()
    }

    /// `add_instance(payload)` → `Instance`
    pub fn add(&self, payload: &Value, now: &NaiveDateTime) -> AppResult<Instance> {
        let mut guard = self.lock();
        let input = guard.validate_payload(payload, None)?;
        let stored = StoredInstance {
            id: uuid::Uuid::new_v4().to_string(),
            name: input.name,
            kind: input.kind,
            url: input.url,
            created_at: format_db_datetime(now),
        };
        self.update_registry(&mut guard, |registry| {
            registry.instances.push(stored.clone());
            registry.to_instance(&stored)
        })
    }

    /// `update_instance(instanceId, payload)` → `Instance`; another URL clears the token.
    pub fn update(&self, instance_id: &str, payload: &Value) -> AppResult<Instance> {
        let mut guard = self.lock();
        let current = guard.find_or_404(instance_id)?.clone();
        let input = guard.validate_payload(payload, Some(&current))?;
        self.update_registry(&mut guard, |registry| {
            if input.url != current.url {
                registry.tokens.remove(instance_id);
            }
            let position = registry.instances.iter().position(|i| i.id == instance_id);
            let stored = StoredInstance {
                name: input.name,
                url: input.url,
                ..current
            };
            if let Some(position) = position {
                registry.instances[position] = stored.clone();
            }
            registry.to_instance(&stored)
        })
    }

    /// `remove_instance(instanceId, deleteData)` → `null`. The active instance cannot be removed;
    /// `deleteData` deletes the database of a local instance. If that database is the one `db`
    /// holds (last local instance while a remote one is active), `db` switches to an in-memory
    /// database first.
    pub fn remove(&self, db: &DbState, instance_id: &str, delete_data: bool) -> AppResult<()> {
        let mut guard = self.lock();
        let removed = guard.find_or_404(instance_id)?.clone();
        if guard.active_id == instance_id {
            return Err(AppError::conflict("errors.instance_active"));
        }
        self.update_registry(&mut guard, |registry| {
            registry.instances.retain(|i| i.id != instance_id);
            registry.tokens.remove(instance_id);
            if registry.last_local_id.as_deref() == Some(instance_id) {
                registry.last_local_id = None;
            }
        })?;
        if delete_data && removed.kind == InstanceKind::Local {
            let path = local_db_path(&self.data_dir, instance_id);
            if db.db_path() == path.to_string_lossy() {
                let conn = db::open_in_memory_connection().map_err(internal)?;
                db.replace_connection(conn, db::IN_MEMORY_PATH.to_string())?;
            }
            delete_db_files(&path).map_err(internal)?;
        }
        Ok(())
    }

    /// `select_instance(instanceId)` → `Instance`. A local instance: its database is opened (or
    /// created and migrated, with the local administrator) and replaces the connection of `db`,
    /// the session is back to the local administrator. A remote instance: nothing is opened. Then
    /// `active_id` is saved.
    pub fn select(&self, db: &DbState, instance_id: &str) -> AppResult<Instance> {
        let mut guard = self.lock();
        let selected = guard.find_or_404(instance_id)?.clone();
        let opened = match selected.kind {
            InstanceKind::Local => {
                let path = local_db_path(&self.data_dir, instance_id);
                let conn = db::open_connection(&path).map_err(internal)?;
                Some((conn, path.to_string_lossy().into_owned()))
            }
            InstanceKind::Remote => None,
        };
        let instance = self.update_registry(&mut guard, |registry| {
            registry.active_id = instance_id.to_string();
            if selected.kind == InstanceKind::Local {
                registry.last_local_id = Some(instance_id.to_string());
            }
            registry.to_instance(&selected)
        })?;
        if let Some((conn, path)) = opened {
            db.replace_connection(conn, path)?;
        }
        Ok(instance)
    }

    /// The active instance if it is remote (`remote_call`).
    pub fn remote_target(&self) -> Option<RemoteTarget> {
        self.lock().remote_target()
    }

    /// Stores the token change of a `remote_call` response (see
    /// [`Registry::apply_session_response`]).
    pub fn apply_session_response(
        &self,
        target: &RemoteTarget,
        status: u16,
        session_header: Option<&str>,
    ) -> AppResult<()> {
        let mut guard = self.lock();
        self.update_registry(&mut guard, |registry| {
            registry.apply_session_response(
                &target.instance_id,
                &target.url,
                status,
                session_header,
            );
        })
    }
}

#[cfg(test)]
mod tests;
