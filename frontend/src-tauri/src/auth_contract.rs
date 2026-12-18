//! Contrat d'ouverture et de fermeture de session avec l'API — **la seule partie de la coquille
//! qui dépend du chantier C1**.
//!
//! Aligné sur `frontend/openapi.json` (`backend/src/ApiResource/Account/Login.php`) et exercé contre
//! le vrai backend par `make test-android` ; tout le reste de la coquille passe par les fonctions ci-dessous et n'a pas à changer.
//!
//! Contrat (SEC-11, SEC-13) :
//! - `POST /api/auth/login`, corps JSON `{ "email", "password", "totpCode"? }`, en-tête
//!   `X-Conventionist-Client: app` → 200 `{ "token", "expiresAt", "userId" }` ; le jeton `Bearer`
//!   opaque n'est rendu qu'une fois, dans `token` (l'en-tête `X-Conventionist-Session` est aussi
//!   accepté, s'il venait à être préféré). Échecs : 401 `invalid_credentials`, `totp_required`,
//!   `invalid_totp` ; 403 `email_not_verified`, `account_disabled` ; 429 avec `Retry-After`.
//! - `POST /api/auth/logout`, corps JSON `{}`, `Authorization: Bearer <jeton>` → 204 ; 2xx ou 401
//!   (jeton déjà invalide) valent « révoqué ».
//! - Aucune autre opération ne délivre de jeton.

use reqwest::header::HeaderMap;
use serde::Deserialize;
use serde_json::{json, Value};

use crate::token_store::Secret;

pub const LOGIN_PATH: &str = "/api/auth/login";
pub const LOGOUT_PATH: &str = "/api/auth/logout";
/// En-tête de réponse pouvant porter le jeton ; jamais transmis à la vue.
pub const SESSION_HEADER: &str = "x-conventionist-session";
const TOKEN_FIELD: &str = "token";

/// Chemins que `api_request` refuse : ils délivrent ou révoquent un jeton, et seules les commandes
/// `login` et `logout` les appellent (sinon la réponse, donc le jeton, reviendrait à la vue).
const RESERVED_PATHS: &[&str] = &[LOGIN_PATH, LOGOUT_PATH];

/// Identifiants saisis, reçus de la vue par la commande `login`.
#[derive(Clone, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct Credentials {
    pub email: String,
    pub password: String,
    #[serde(default)]
    pub totp_code: Option<String>,
}

impl std::fmt::Debug for Credentials {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("Credentials(***)")
    }
}

/// Vrai si `path` (tel que reçu de la vue) désigne un chemin réservé, y compris sous une forme
/// encodée (`/api/%6Cogin`), avec un `/` final ou un sous-chemin.
pub fn is_reserved_path(path: &str) -> bool {
    let decoded = percent_encoding::percent_decode_str(path).decode_utf8_lossy();
    let decoded = decoded.trim_end_matches('/');
    RESERVED_PATHS.iter().any(|reserved| {
        decoded
            .strip_prefix(reserved)
            .is_some_and(|rest| rest.is_empty() || rest.starts_with(['/', ';']))
    })
}

pub fn login_body(credentials: &Credentials) -> Value {
    let mut body = json!({ "email": credentials.email, "password": credentials.password });
    if let Some(code) = credentials
        .totp_code
        .as_deref()
        .map(str::trim)
        .filter(|c| !c.is_empty())
    {
        body["totpCode"] = Value::String(code.to_string());
    }
    body
}

/// Retire le jeton d'une réponse de connexion réussie (en-tête, sinon champ du corps) et le
/// renvoie. Le corps rendu à la vue ne le contient plus.
pub fn take_token(headers: &HeaderMap, body: &mut Value) -> Option<Secret> {
    let from_body = body
        .as_object_mut()
        .and_then(|object| object.remove(TOKEN_FIELD))
        .as_ref()
        .and_then(Value::as_str)
        .and_then(Secret::new);
    let from_header = headers
        .get(SESSION_HEADER)
        .and_then(|value| value.to_str().ok())
        .and_then(Secret::new);
    let token = from_header.or(from_body)?;
    scrub(body, &token);
    Some(token)
}

/// Remplace toute occurrence exacte du jeton dans le corps (défense en profondeur).
fn scrub(value: &mut Value, token: &Secret) {
    match value {
        Value::String(text) if text.contains(token.expose()) => *value = Value::Null,
        Value::Array(items) => items.iter_mut().for_each(|item| scrub(item, token)),
        Value::Object(object) => object.values_mut().for_each(|item| scrub(item, token)),
        _ => {}
    }
}

/// Codes d'un 401 qui juge des **identifiants saisis** (ré-authentification, action confirmée par
/// mot de passe), pas la session : le jeton reste valable.
const CREDENTIAL_CODES: &[&str] = &["invalid_credentials", "totp_required", "invalid_totp"];

/// Vrai si cette réponse met fin à la session (SEC-15) : tout 401, sauf un refus d'identifiants.
/// Un mot de passe mal saisi dans la modale de ré-authentification ne doit pas déconnecter.
pub fn ends_session(status: u16, body: &[u8]) -> bool {
    if status != 401 {
        return false;
    }
    let code = serde_json::from_slice::<Value>(body)
        .ok()
        .and_then(|json| json.get("code")?.as_str().map(str::to_string));
    !code.is_some_and(|code| CREDENTIAL_CODES.contains(&code.as_str()))
}

/// Corps de la requête de déconnexion.
pub fn logout_body() -> Value {
    json!({})
}

/// Vrai si la réponse à la requête de déconnexion clôt la révocation en attente.
pub fn revocation_done(status: u16) -> bool {
    (200..300).contains(&status) || status == 401
}
