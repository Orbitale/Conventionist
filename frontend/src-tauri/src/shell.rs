//! Les services natifs de la coquille (ARCHITECTURE §4.5), sans Tauri : registre des instances,
//! session par instance, requêtes HTTP. `crate::app` n'en est que l'habillage en commandes.
//!
//! Invariants (SEC-20) :
//! - aucune valeur rendue par ce module ne contient de jeton (les types de retour sont
//!   sérialisables, [`crate::token_store::Secret`] ne l'est pas) ;
//! - un jeton n'est joint qu'à une requête dont l'URL a été construite par
//!   [`BaseUrl::endpoint`] à partir de l'instance **qui l'a émis** ;
//! - une instance ne reçoit rien qui concerne une autre instance.

use std::path::Path;
use std::time::{SystemTime, UNIX_EPOCH};

use reqwest::Method;
use serde::Serialize;
use serde_json::{json, Value};

use crate::auth_contract::{self, Credentials};
use crate::base_url::BaseUrl;
use crate::error::{ErrorCode, ShellError, ShellResult};
use crate::http::{
    self, ApiBody, ApiRequest, ApiResponse, ApiResponseBody, Limits, RawResponse,
    MAX_RESPONSE_BYTES,
};
use crate::instance_info::{parse_instance_info, InstanceInfo, INSTANCE_INFO_PATH, MAX_INFO_BYTES};
use crate::registry::{Registry, RegistryFile, StoredInstance};
use crate::token_store::{
    PendingRevocation, StorageKind, TokenStore, TokenVault, PENDING_REVOCATION_TTL_SECONDS,
};
use crate::version::{compatibility, Compatibility, CLIENT_VERSION};

pub use crate::base_url::SchemePolicy;

const MAX_LOGO_BYTES: usize = 2 * 1024 * 1024;
const LOGO_TYPES: &[&str] = &[
    "image/png",
    "image/jpeg",
    "image/webp",
    "image/gif",
    "image/svg+xml",
];

/// Une instance du registre, telle que la vue la reçoit.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct InstanceView {
    pub id: String,
    /// Nom à afficher : celui choisi par l'utilisateur, sinon celui annoncé par l'instance.
    /// Texte inerte : à afficher comme du texte, jamais comme du HTML.
    pub name: String,
    /// Nom annoncé par l'instance.
    pub instance_name: String,
    /// Nom choisi par l'utilisateur, s'il y en a un.
    pub label: Option<String>,
    pub base_url: String,
    /// `schéma://hôte:port` : clé de cloisonnement du cache côté vue (SEC-15).
    pub origin: String,
    /// Hôte à afficher en permanence à côté du nom (SEC-20 c).
    pub host: String,
    /// Chemin du logo, à lire par `api_request` ; `null` s'il n'y en a pas.
    pub logo_path: Option<String>,
    pub api_version: String,
    pub min_client_version: String,
    pub locales: Vec<String>,
    pub demo: bool,
    pub registration_open: Option<bool>,
    pub compatibility: Compatibility,
    pub active: bool,
    pub logged_in: bool,
    pub created_at: u64,
    pub refreshed_at: u64,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct InstancesState {
    pub active_id: Option<String>,
    /// Dans l'ordre d'ajout.
    pub instances: Vec<InstanceView>,
    /// Version de cette application (comparée au `minClientVersion` des instances).
    pub client_version: String,
}

/// Résultat de `probe_instance` : ce que l'écran d'ajout affiche avant d'enregistrer.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct InstanceProbe {
    pub base_url: String,
    pub origin: String,
    pub host: String,
    pub info: InstanceInfo,
    pub compatibility: Compatibility,
    /// Identifiant de l'instance de même origine déjà enregistrée, s'il y en a une.
    pub registered_id: Option<String>,
    /// Logo servi par l'instance elle-même, à afficher en image inerte (`<img>`, SEC-20 c).
    pub logo: Option<InlineImage>,
}

/// Image lue par la coquille, sans jeton, sur l'origine de l'instance.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct InlineImage {
    pub mime_type: String,
    pub base64: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct SessionState {
    pub instance_id: Option<String>,
    pub origin: Option<String>,
    pub logged_in: bool,
    /// Où le jeton est conservé sur cet appareil.
    pub storage: StorageKind,
    /// Faux si la session ne survit pas à la fermeture de l'application (`storage: "memory"`).
    pub persistent: bool,
    /// Révocations de session pas encore reçues par leur instance (déconnexions hors ligne).
    pub pending_revocations: usize,
    /// Vrai si l'une d'elles concerne l'instance active : sa session y est encore ouverte.
    pub revocation_pending: bool,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct LoginResponse {
    /// Vrai si l'instance a délivré un jeton, désormais conservé côté natif.
    pub logged_in: bool,
    /// Réponse de l'instance, **sans le jeton** (erreurs de validation, étape TOTP, 429…).
    pub response: ApiResponse,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct LogoutOutcome {
    pub was_logged_in: bool,
    /// Révocations en attente d'envoi (à purger par `flush_pending_revocations`).
    pub pending_revocations: usize,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct RevocationReport {
    pub revoked: usize,
    pub pending: usize,
}

pub fn unix_now() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs())
        .unwrap_or(0)
}

pub struct Shell {
    registry: RegistryFile,
    vault: TokenVault,
    client: reqwest::Client,
    policy: SchemePolicy,
    flushing: tokio::sync::Mutex<()>,
}

/// L'instance active, résolue au début d'une requête.
struct Target {
    id: String,
    base: BaseUrl,
    compatibility: Compatibility,
}

impl Shell {
    pub fn open(
        config_dir: &Path,
        store: Box<dyn TokenStore>,
        policy: SchemePolicy,
    ) -> ShellResult<Self> {
        Ok(Shell {
            registry: RegistryFile::open(config_dir, policy)?,
            vault: TokenVault::new(store),
            client: http::build_client(policy)?,
            policy,
            flushing: tokio::sync::Mutex::new(()),
        })
    }

    fn base_of(&self, instance: &StoredInstance) -> ShellResult<BaseUrl> {
        BaseUrl::parse(&instance.base_url, self.policy)
    }

    fn view(&self, registry: &Registry, instance: &StoredInstance) -> Option<InstanceView> {
        let base = self.base_of(instance).ok()?;
        Some(InstanceView {
            id: instance.id.clone(),
            name: instance.display_name().to_string(),
            instance_name: instance.info.name.clone(),
            label: instance.label.clone(),
            base_url: base.as_str().to_string(),
            origin: base.origin().to_string(),
            host: base.host().to_string(),
            logo_path: instance.info.logo_path.clone(),
            api_version: instance.info.api_version.clone(),
            min_client_version: instance.info.min_client_version.clone(),
            locales: instance.info.locales.clone(),
            demo: instance.info.demo,
            registration_open: instance.info.registration_open,
            compatibility: compatibility(
                &instance.info.api_version,
                &instance.info.min_client_version,
            ),
            active: registry.active_id.as_deref() == Some(instance.id.as_str()),
            logged_in: self.vault.session(base.origin()).is_some(),
            created_at: instance.created_at,
            refreshed_at: instance.refreshed_at,
        })
    }

    fn view_of(&self, id: &str) -> ShellResult<InstanceView> {
        let registry = self.registry.snapshot();
        let instance = registry.find(id)?;
        self.view(&registry, instance)
            .ok_or_else(ShellError::not_found)
    }

    fn target(&self) -> ShellResult<Target> {
        let registry = self.registry.snapshot();
        let active = registry
            .active()
            .ok_or_else(ShellError::no_active_instance)?;
        Ok(Target {
            id: active.id.clone(),
            base: self.base_of(active)?,
            compatibility: compatibility(&active.info.api_version, &active.info.min_client_version),
        })
    }

    /// `GET {base}/api/instance`, sans jeton : seules les informations publiques d'une instance
    /// sont lues avant toute authentification (SEC-20 f).
    async fn fetch_info(&self, base: &BaseUrl) -> ShellResult<InstanceInfo> {
        let url = base.endpoint(INSTANCE_INFO_PATH, &[])?;
        let headers = http::request_headers(&Default::default())?;
        let response = http::send(
            &self.client,
            Method::GET,
            url,
            headers,
            None,
            None,
            Limits::bytes(MAX_INFO_BYTES),
        )
        .await
        .map_err(|error| match error.code {
            ErrorCode::TooLarge | ErrorCode::ForeignRedirect => ShellError::new(
                ErrorCode::NotAnInstance,
                "the URL does not answer like a Conventionist instance",
            ),
            _ => error,
        })?;
        if response.status != 200 || !http::is_json_content_type(&response.headers) {
            return Err(ShellError::new(
                ErrorCode::NotAnInstance,
                "the URL does not answer like a Conventionist instance",
            )
            .with_details(json!({ "status": response.status })));
        }
        parse_instance_info(&response.body, base)
    }

    fn registered_id(&self, base: &BaseUrl) -> Option<String> {
        self.registry
            .snapshot()
            .instances
            .iter()
            .find(|i| self.base_of(i).is_ok_and(|b| b.origin() == base.origin()))
            .map(|i| i.id.clone())
    }

    /// `probe_instance(url)` : normalise l'URL, lit les informations publiques de l'instance et
    /// dit si elle est compatible — sans rien enregistrer.
    pub async fn probe_instance(&self, url: &str) -> ShellResult<InstanceProbe> {
        let base = BaseUrl::parse(url, self.policy)?;
        let info = self.fetch_info(&base).await?;
        Ok(InstanceProbe {
            base_url: base.as_str().to_string(),
            origin: base.origin().to_string(),
            host: base.host().to_string(),
            compatibility: compatibility(&info.api_version, &info.min_client_version),
            registered_id: self.registered_id(&base),
            logo: self.fetch_logo(&base, info.logo_path.as_deref()).await,
            info,
        })
    }

    /// Logo d'une instance : facultatif, donc tout échec vaut « pas de logo ». Comme les autres
    /// informations publiques, il est lu **sans jeton**.
    async fn fetch_logo(&self, base: &BaseUrl, path: Option<&str>) -> Option<InlineImage> {
        let url = base.endpoint(path?, &[]).ok()?;
        let headers = http::request_headers(&Default::default()).ok()?;
        let response = http::send(
            &self.client,
            Method::GET,
            url,
            headers,
            None,
            None,
            Limits::bytes(MAX_LOGO_BYTES),
        )
        .await
        .ok()?;
        if response.status != 200 {
            return None;
        }
        let declared = response.headers.get(reqwest::header::CONTENT_TYPE);
        let mime_type = crate::save::safe_mime_type(declared.and_then(|v| v.to_str().ok()))
            .filter(|mime| LOGO_TYPES.contains(&mime.as_str()))?;
        use base64::Engine;
        Some(InlineImage {
            mime_type,
            base64: base64::engine::general_purpose::STANDARD.encode(&response.body),
        })
    }

    /// `instance_logo(instanceId)` : logo d'une instance enregistrée, active ou non.
    pub async fn instance_logo(&self, id: &str) -> ShellResult<Option<InlineImage>> {
        let registry = self.registry.snapshot();
        let instance = registry.find(id)?;
        let base = self.base_of(instance)?;
        Ok(self
            .fetch_logo(&base, instance.info.logo_path.as_deref())
            .await)
    }

    /// `add_instance(url)` : relit l'instance puis l'enregistre. Refuse une origine déjà
    /// enregistrée et une instance incompatible (MOB-04). La première instance devient active.
    pub async fn add_instance(&self, url: &str) -> ShellResult<InstanceView> {
        let base = BaseUrl::parse(url, self.policy)?;
        if let Some(id) = self.registered_id(&base) {
            return Err(ShellError::new(
                ErrorCode::DuplicateInstance,
                "an instance with the same origin is already registered",
            )
            .with_details(json!({ "instanceId": id })));
        }
        let info = self.fetch_info(&base).await?;
        let code = match compatibility(&info.api_version, &info.min_client_version) {
            Compatibility::Compatible => None,
            Compatibility::ClientTooOld => Some(ErrorCode::ClientTooOld),
            Compatibility::InstanceTooOld => Some(ErrorCode::InstanceTooOld),
        };
        if let Some(code) = code {
            return Err(
                ShellError::new(code, "incompatible versions").with_details(json!({
                    "clientVersion": CLIENT_VERSION,
                    "apiVersion": info.api_version,
                    "minClientVersion": info.min_client_version,
                })),
            );
        }
        let id = uuid::Uuid::new_v4().to_string();
        let policy = self.policy;
        let stored = self
            .registry
            .update(|registry| registry.add(&base, info, id, unix_now(), policy))?;
        self.view_of(&stored.id)
    }

    /// `list_instances()`
    pub fn list_instances(&self) -> InstancesState {
        let registry = self.registry.snapshot();
        // L'ordre du registre est l'ordre d'ajout.
        let instances: Vec<InstanceView> = registry
            .instances
            .iter()
            .filter_map(|instance| self.view(&registry, instance))
            .collect();
        InstancesState {
            active_id: registry.active_id.clone(),
            instances,
            client_version: CLIENT_VERSION.to_string(),
        }
    }

    /// `select_instance(instanceId)`
    pub fn select_instance(&self, id: &str) -> ShellResult<InstancesState> {
        self.registry.update(|registry| registry.select(id))?;
        Ok(self.list_instances())
    }

    /// `rename_instance(instanceId, name)` ; un nom vide rétablit celui de l'instance.
    pub fn rename_instance(&self, id: &str, name: &str) -> ShellResult<InstanceView> {
        self.registry.update(|registry| registry.rename(id, name))?;
        self.view_of(id)
    }

    /// `refresh_instance(instanceId?)` : relit les informations publiques (nom, logo, versions) de
    /// l'instance — active par défaut — et met à jour sa compatibilité.
    pub async fn refresh_instance(&self, id: Option<&str>) -> ShellResult<InstanceView> {
        let registry = self.registry.snapshot();
        let instance = match id {
            Some(id) => registry.find(id)?,
            None => registry
                .active()
                .ok_or_else(ShellError::no_active_instance)?,
        };
        let id = instance.id.clone();
        let base = self.base_of(instance)?;
        let info = self.fetch_info(&base).await?;
        self.registry
            .update(|registry| registry.update_info(&id, info, unix_now()))?;
        self.view_of(&id)
    }

    /// `remove_instance(instanceId)` : purge le jeton de l'instance (révocation mise en attente),
    /// puis la retire du registre.
    pub fn remove_instance(&self, id: &str) -> ShellResult<InstancesState> {
        let registry = self.registry.snapshot();
        let base = self.base_of(registry.find(id)?)?;
        self.end_session(&base)?;
        self.registry.update(|registry| registry.remove(id))?;
        Ok(self.list_instances())
    }

    /// Purge locale immédiate du jeton de `base`, et mise en attente de sa révocation.
    fn end_session(&self, base: &BaseUrl) -> ShellResult<bool> {
        let (token, purge) = self.vault.take_session(base.origin());
        if let Some(token) = &token {
            let queued = self.vault.queue_revocation(PendingRevocation {
                base_url: base.as_str().to_string(),
                token: token.clone(),
                queued_at: unix_now(),
            });
            if let Err(error) = queued {
                // La purge locale prime : la session expirera côté serveur faute de révocation.
                eprintln!("[conventionist] cannot queue the revocation: {error}");
            }
        }
        purge.map_err(|e| ShellError::storage("cannot delete the session token", e))?;
        Ok(token.is_some())
    }

    /// Refuse d'agir si l'instance active n'est plus celle pour laquelle la vue a préparé l'action.
    fn ensure_instance(target: &Target, expected: Option<&str>) -> ShellResult<()> {
        if expected == Some(target.id.as_str()) {
            return Ok(());
        }
        Err(ShellError::new(
            ErrorCode::InstanceChanged,
            "the active instance changed before the request was sent",
        ))
    }

    /// `login(credentials, instanceId)` : ouvre une session sur l'instance active, qui doit être celle
    /// que montrait le formulaire : un mot de passe ne part pas vers une autre instance. Le jeton délivré est
    /// conservé côté natif ; la réponse rendue ne le contient pas.
    pub async fn login(
        &self,
        credentials: &Credentials,
        instance_id: Option<&str>,
    ) -> ShellResult<LoginResponse> {
        let target = self.target()?;
        Self::ensure_instance(&target, instance_id)?;
        self.ensure_writable(&target)?;
        let url = target.base.endpoint(auth_contract::LOGIN_PATH, &[])?;
        let raw = http::send(
            &self.client,
            Method::POST,
            url,
            http::request_headers(&Default::default())?,
            None,
            Some(ApiBody::Json {
                value: auth_contract::login_body(credentials),
            }),
            Limits::bytes(MAX_RESPONSE_BYTES),
        )
        .await?;

        let mut body = match http::response_body(&raw.headers, &raw.body) {
            ApiResponseBody::Json { value } => value,
            // Une réponse de connexion non JSON n'est pas transmise : elle pourrait porter le jeton.
            _ => Value::Null,
        };
        let token = (200..300)
            .contains(&raw.status)
            .then(|| auth_contract::take_token(&raw.headers, &mut body))
            .flatten();
        if let Some(token) = &token {
            // Une session précédente sur la même instance est révoquée, pas simplement écrasée.
            self.end_session(&target.base)?;
            self.vault
                .set_session(target.base.origin(), token)
                .map_err(|e| ShellError::storage("cannot store the session token", e))?;
        }
        Ok(LoginResponse {
            logged_in: token.is_some(),
            response: ApiResponse {
                status: raw.status,
                headers: http::exposed_headers(&raw.headers),
                body: match body {
                    Value::Null => ApiResponseBody::Empty,
                    value => ApiResponseBody::Json { value },
                },
                session_ended: false,
            },
        })
    }

    /// `logout(instanceId?)` : purge locale immédiate, même hors ligne (FS HL-04). La révocation
    /// côté serveur est mise en attente ; `flush_pending_revocations` l'envoie.
    pub fn logout(&self, id: Option<&str>) -> ShellResult<LogoutOutcome> {
        let registry = self.registry.snapshot();
        let instance = match id {
            Some(id) => registry.find(id)?,
            None => registry
                .active()
                .ok_or_else(ShellError::no_active_instance)?,
        };
        let was_logged_in = self.end_session(&self.base_of(instance)?)?;
        Ok(LogoutOutcome {
            was_logged_in,
            pending_revocations: self.vault.pending_revocations().len(),
        })
    }

    /// `session_state()` : connecté ou non sur l'instance active — jamais le jeton.
    pub fn session_state(&self) -> SessionState {
        let target = self.target().ok();
        let storage = self.vault.kind();
        let revocations = self.vault.pending_revocations();
        let revocation_pending = target.as_ref().is_some_and(|t| {
            revocations.iter().any(|revocation| {
                BaseUrl::parse(&revocation.base_url, self.policy)
                    .is_ok_and(|base| base.origin() == t.base.origin())
            })
        });
        SessionState {
            logged_in: target
                .as_ref()
                .is_some_and(|t| self.vault.session(t.base.origin()).is_some()),
            origin: target.as_ref().map(|t| t.base.origin().to_string()),
            instance_id: target.map(|t| t.id),
            storage,
            persistent: storage != StorageKind::Memory,
            pending_revocations: revocations.len(),
            revocation_pending,
        }
    }

    pub fn has_pending_revocations(&self) -> bool {
        !self.vault.pending_revocations().is_empty()
    }

    /// `flush_pending_revocations()` : envoie à chaque instance émettrice la révocation des jetons
    /// purgés localement. Chaque jeton ne part que vers l'instance qui l'a émis. Attend un envoi déjà
    /// en cours, qui a pu commencer avant la dernière déconnexion : le bilan rendu est à jour.
    pub async fn flush_pending_revocations(&self) -> RevocationReport {
        let running = self.flushing.lock().await;
        self.flush(running).await
    }

    /// Envoi d'arrière-plan : ne s'ajoute pas à un envoi en cours.
    pub async fn flush_unless_running(&self) {
        if let Ok(running) = self.flushing.try_lock() {
            self.flush(running).await;
        }
    }

    async fn flush(&self, _running: tokio::sync::MutexGuard<'_, ()>) -> RevocationReport {
        let now = unix_now();
        let mut revoked = 0;
        for revocation in self.vault.pending_revocations() {
            let expired = now.saturating_sub(revocation.queued_at) > PENDING_REVOCATION_TTL_SECONDS;
            let done = expired || self.revoke(&revocation).await;
            if done {
                revoked += usize::from(!expired);
                if let Err(error) = self.vault.retain_revocations(|p| p != &revocation) {
                    eprintln!("[conventionist] cannot update the revocations: {error}");
                }
            }
        }
        RevocationReport {
            revoked,
            pending: self.vault.pending_revocations().len(),
        }
    }

    /// Vrai si la révocation n'a plus à être tentée.
    async fn revoke(&self, revocation: &PendingRevocation) -> bool {
        // Une URL que cette construction n'accepte plus ne recevra jamais le jeton.
        let Ok(base) = BaseUrl::parse(&revocation.base_url, self.policy) else {
            return true;
        };
        let (Ok(url), Ok(headers)) = (
            base.endpoint(auth_contract::LOGOUT_PATH, &[]),
            http::request_headers(&Default::default()),
        ) else {
            return true;
        };
        let sent = http::send(
            &self.client,
            Method::POST,
            url,
            headers,
            Some(&revocation.token),
            Some(ApiBody::Json {
                value: auth_contract::logout_body(),
            }),
            Limits::bytes(MAX_INFO_BYTES),
        )
        .await;
        match sent {
            Ok(response) => auth_contract::revocation_done(response.status),
            // Une instance qui redirige ailleurs ne recevra pas le jeton : abandon.
            Err(error) => error.code == ErrorCode::ForeignRedirect,
        }
    }

    fn ensure_writable(&self, target: &Target) -> ShellResult<()> {
        if target.compatibility == Compatibility::Compatible {
            return Ok(());
        }
        Err(ShellError::new(
            ErrorCode::IncompatibleInstance,
            "the active instance is not compatible with this application: writes are refused",
        )
        .with_details(json!({ "compatibility": target.compatibility })))
    }

    /// `api_request(method, path, query, body, headers)` vers l'instance active.
    pub async fn api_request(&self, request: ApiRequest) -> ShellResult<ApiResponse> {
        let method = http::parse_method(&request.method)?;
        let target = self.target()?;
        if request.instance_id.is_some() {
            Self::ensure_instance(&target, request.instance_id.as_deref())?;
        }
        if auth_contract::is_reserved_path(&request.path) {
            return Err(ShellError::new(
                ErrorCode::ReservedPath,
                "use the `login` and `logout` commands",
            ));
        }
        let url = target.base.endpoint(&request.path, &request.query)?;
        if !http::is_read(&method) {
            self.ensure_writable(&target)?;
        }
        let headers = http::request_headers(&request.headers)?;
        let token = self.vault.session(target.base.origin());
        let raw: RawResponse = http::send(
            &self.client,
            method,
            url,
            headers,
            token.as_ref(),
            request.body,
            Limits::bytes(MAX_RESPONSE_BYTES).with_timeout_ms(request.timeout_ms),
        )
        .await?;
        // Session révoquée ou expirée (SEC-15) : le jeton est purgé, la vue purge son cache.
        let session_ended = auth_contract::ends_session(raw.status, &raw.body)
            && token
                .as_ref()
                .is_some_and(|t| self.vault.forget_session_if(target.base.origin(), t));
        let headers = http::exposed_headers(&raw.headers);
        // Défense en profondeur : une réponse qui renverrait le jeton tel quel (écho de l'en-tête
        // `Authorization`) n'est pas transmise à la vue.
        if let Some(token) = &token {
            let needle = token.expose().as_bytes();
            let echoed = raw
                .body
                .windows(needle.len())
                .any(|window| window == needle)
                || headers.values().any(|value| value.contains(token.expose()));
            if echoed {
                return Err(ShellError::new(
                    ErrorCode::Internal,
                    "response withheld: it contained the session token",
                ));
            }
        }
        Ok(ApiResponse {
            status: raw.status,
            headers,
            body: http::response_body(&raw.headers, &raw.body),
            session_ended,
        })
    }
}
