//! Informations publiques d'une instance (`GET {base}/api/instance`, FS INST-08), lues avant tout
//! enregistrement (FS MOB-02). Tout ce qui vient de l'instance est une **donnée inerte** : du
//! texte borné, sans caractère de contrôle, jamais interprété ici (SEC-20 c).

use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::base_url::BaseUrl;
use crate::error::{ErrorCode, ShellError, ShellResult};
use crate::version::parse_version;

pub const INSTANCE_INFO_PATH: &str = "/api/instance";
/// Taille maximale de la réponse d'informations d'instance.
pub const MAX_INFO_BYTES: usize = 64 * 1024;
pub const MAX_NAME_CHARS: usize = 100;
const MAX_LOCALES: usize = 20;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct InstanceInfo {
    /// Nom annoncé par l'instance (texte inerte, 100 caractères au plus).
    pub name: String,
    pub api_version: String,
    pub min_client_version: String,
    pub locales: Vec<String>,
    pub demo: bool,
    /// Chemin du logo sous `/api/` (à lire par `api_request`), s'il est servi par l'instance
    /// elle-même ; `None` sinon.
    pub logo_path: Option<String>,
    /// Ouverture de la création de comptes, si l'instance l'annonce.
    pub registration_open: Option<bool>,
}

/// Caractère qui ne se voit pas mais change ce qu'on lit : contrôle, sens d'écriture, largeur nulle,
/// remplissage. Même liste que `src/lib/i18n/invisible.ts` (catégories Cc et Cf d'Unicode, plus les
/// blancs de remplissage).
pub fn is_invisible(c: char) -> bool {
    c.is_control()
        || matches!(c,
            '\u{00AD}' | '\u{034F}' | '\u{0600}'..='\u{0605}' | '\u{061C}' | '\u{06DD}' | '\u{070F}'
            | '\u{0890}'..='\u{0891}' | '\u{08E2}' | '\u{115F}'..='\u{1160}' | '\u{17B4}'..='\u{17B5}'
            | '\u{180B}'..='\u{180F}' | '\u{200B}'..='\u{200F}' | '\u{202A}'..='\u{202E}'
            | '\u{2060}'..='\u{206F}' | '\u{3164}' | '\u{FEFF}' | '\u{FFA0}' | '\u{FFF9}'..='\u{FFFB}'
            | '\u{110BD}' | '\u{110CD}' | '\u{13430}'..='\u{1343F}' | '\u{1BCA0}'..='\u{1BCA3}'
            | '\u{1D173}'..='\u{1D17A}' | '\u{E0000}'..='\u{E007F}')
}

/// Texte d'affichage inerte : sans caractère de contrôle ni caractère de mise en forme
/// bidirectionnelle ou invisible (usurpation d'affichage), espaces réduits, longueur bornée.
pub fn inert_text(raw: &str, max_chars: usize) -> String {
    let cleaned: String = raw
        .chars()
        .map(|c| if c.is_whitespace() { ' ' } else { c })
        .filter(|c| !is_invisible(*c))
        .collect();
    cleaned
        .split(' ')
        .filter(|part| !part.is_empty())
        .collect::<Vec<_>>()
        .join(" ")
        .chars()
        .take(max_chars)
        .collect::<String>()
        .trim_end()
        .to_string()
}

fn is_locale(tag: &str) -> bool {
    let mut parts = tag.split('-');
    let alpha = |part: &str, min: usize, max: usize| {
        (min..=max).contains(&part.len()) && part.bytes().all(|b| b.is_ascii_alphanumeric())
    };
    parts
        .next()
        .is_some_and(|p| alpha(p, 2, 3) && p.bytes().all(|b| b.is_ascii_alphabetic()))
        && parts.all(|p| alpha(p, 2, 8))
}

fn version_field(json: &Value, field: &str) -> ShellResult<String> {
    json.get(field)
        .and_then(Value::as_str)
        .map(str::trim)
        .filter(|v| v.len() <= 32 && parse_version(v).is_some())
        .map(str::to_string)
        .ok_or_else(|| {
            ShellError::new(
                ErrorCode::NotAnInstance,
                format!("missing or invalid `{field}`"),
            )
        })
}

/// Lit le corps de `GET /api/instance`. Erreur `not_an_instance` si ce n'est pas la description
/// d'une instance Conventionist.
pub fn parse_instance_info(body: &[u8], base: &BaseUrl) -> ShellResult<InstanceInfo> {
    let not_an_instance = |message: &str| ShellError::new(ErrorCode::NotAnInstance, message);
    if body.len() > MAX_INFO_BYTES {
        return Err(not_an_instance("instance information too large"));
    }
    let json: Value =
        serde_json::from_slice(body).map_err(|_| not_an_instance("the response is not JSON"))?;
    if !json.is_object() {
        return Err(not_an_instance("the response is not a JSON object"));
    }
    let name = json
        .get("name")
        .and_then(Value::as_str)
        .map(|name| inert_text(name, MAX_NAME_CHARS))
        .ok_or_else(|| not_an_instance("missing `name`"))?;
    let name = if name.is_empty() {
        base.host().to_string()
    } else {
        name
    };
    let locales = json
        .get("locales")
        .and_then(Value::as_array)
        .map(|locales| {
            locales
                .iter()
                .filter_map(Value::as_str)
                .filter(|tag| is_locale(tag))
                .take(MAX_LOCALES)
                .map(str::to_string)
                .collect()
        })
        .unwrap_or_default();
    Ok(InstanceInfo {
        name,
        api_version: version_field(&json, "version")?,
        min_client_version: version_field(&json, "minClientVersion")?,
        locales,
        demo: json.get("demo").and_then(Value::as_bool).unwrap_or(false),
        logo_path: json
            .get("logo")
            .and_then(Value::as_str)
            .and_then(|logo| base.api_path_of(logo)),
        registration_open: json.get("registrationOpen").and_then(Value::as_bool),
    })
}
