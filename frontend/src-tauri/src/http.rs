//! Client HTTP de la coquille (SEC-20 b) : `reqwest` + rustls, sans cookie, qui ne suit aucune
//! redirection vers une autre origine, et dont les délais suivent la définition « hors ligne » de
//! FS §4.13 (pas de réponse sous 8 s).
//!
//! Ce module ne sait rien des instances ni des jetons : `crate::shell` lui donne une URL déjà
//! vérifiée et, s'il y a lieu, le jeton à joindre.

use std::collections::BTreeMap;
use std::time::Duration;

use base64::Engine;
use reqwest::header::{HeaderMap, HeaderName, HeaderValue, ACCEPT, AUTHORIZATION, CONTENT_TYPE};
use reqwest::{multipart, Method};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use url::Url;

use crate::base_url::{origin_of, SchemePolicy};
use crate::error::{ErrorCode, ShellError, ShellResult};
use crate::token_store::Secret;
use crate::version::CLIENT_VERSION;

/// Délai sans réponse au-delà duquel l'appareil est considéré hors ligne (FS §4.13).
pub const RESPONSE_TIMEOUT: Duration = Duration::from_secs(8);
/// Délai le plus long que la vue peut demander (génération d'un PDF de badges, par exemple).
pub const MAX_RESPONSE_TIMEOUT: Duration = Duration::from_secs(180);
/// Délai accordé à l'en-tête de réponse d'un envoi de fichier (le téléversement en fait partie).
pub const UPLOAD_TIMEOUT: Duration = Duration::from_secs(60);
/// Durée totale maximale de lecture d'un corps de réponse.
pub const BODY_TIMEOUT: Duration = Duration::from_secs(120);
/// Taille maximale d'un corps de réponse (exports PDF de badges compris).
pub const MAX_RESPONSE_BYTES: usize = 50 * 1024 * 1024;
/// Taille maximale d'un fichier envoyé ou enregistré.
pub const MAX_FILE_BYTES: usize = 25 * 1024 * 1024;
const MAX_SAME_ORIGIN_REDIRECTS: usize = 5;

pub const CLIENT_HEADER: &str = "x-conventionist-client";
pub const CLIENT_HEADER_VALUE: &str = "app";
const DEFAULT_ACCEPT: &str =
    "application/ld+json, application/problem+json, application/json;q=0.9, */*;q=0.5";

/// En-têtes de requête que la vue peut fixer. `Authorization`, `Cookie`, `Host`, `Origin` et
/// `X-Conventionist-Client` ne sont jamais à sa main.
const ALLOWED_REQUEST_HEADERS: &[&str] = &[
    "accept",
    "accept-language",
    "if-match",
    "if-none-match",
    "if-modified-since",
];

/// En-têtes de réponse transmis à la vue. `Set-Cookie` et `X-Conventionist-Session` n'y sont pas.
const EXPOSED_RESPONSE_HEADERS: &[&str] = &[
    "content-type",
    "content-disposition",
    "content-language",
    "x-offline-cache",
    "retry-after",
    "etag",
    "last-modified",
    "cache-control",
    "link",
];

/// Marqueur de l'erreur de redirection vers une autre origine.
#[derive(Debug)]
struct ForeignRedirect;

impl std::fmt::Display for ForeignRedirect {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("redirect to a foreign origin")
    }
}

impl std::error::Error for ForeignRedirect {}

pub fn build_client(policy: SchemePolicy) -> ShellResult<reqwest::Client> {
    let redirect = reqwest::redirect::Policy::custom(|attempt| {
        let same_origin = attempt
            .previous()
            .first()
            .is_some_and(|first| origin_of(first) == origin_of(attempt.url()));
        if !same_origin {
            attempt.error(ForeignRedirect)
        } else if attempt.previous().len() > MAX_SAME_ORIGIN_REDIRECTS {
            // Boucle : la dernière réponse 3xx est rendue telle quelle.
            attempt.stop()
        } else {
            attempt.follow()
        }
    });
    reqwest::Client::builder()
        .redirect(redirect)
        .https_only(policy == SchemePolicy::HttpsOnly)
        .connect_timeout(RESPONSE_TIMEOUT)
        // Pas de `read_timeout` : il courrait aussi pendant l'attente de l'en-tête et couperait à 8 s
        // les envois de fichiers et les exports longs. `send` borne chaque étape elle-même.
        .referer(false)
        .user_agent(format!("Conventionist-App/{CLIENT_VERSION}"))
        .build()
        .map_err(|e| ShellError::new(ErrorCode::Internal, format!("HTTP client: {e}")))
}

/// Corps de requête reçu de la vue.
#[derive(Debug, Clone, Deserialize)]
#[serde(tag = "kind", rename_all = "camelCase", deny_unknown_fields)]
pub enum ApiBody {
    /// Envoyé en `application/json`.
    Json { value: Value },
    /// Envoyé en `multipart/form-data` (envoi de fichier).
    Multipart { parts: Vec<ApiPart> },
}

/// Champ d'un formulaire `multipart` : texte (`value`) **ou** fichier (`dataBase64`).
#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct ApiPart {
    pub name: String,
    #[serde(default)]
    pub value: Option<String>,
    #[serde(default)]
    pub data_base64: Option<String>,
    #[serde(default)]
    pub file_name: Option<String>,
    #[serde(default)]
    pub content_type: Option<String>,
}

/// Paramètres de la commande `api_request`.
#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct ApiRequest {
    pub method: String,
    pub path: String,
    #[serde(default)]
    pub query: Vec<(String, String)>,
    #[serde(default)]
    pub body: Option<ApiBody>,
    #[serde(default)]
    pub headers: BTreeMap<String, String>,
    /// Délai sans réponse, en millisecondes (défaut : 8 s, 60 s pour un envoi de fichier).
    #[serde(default)]
    pub timeout_ms: Option<u64>,
    /// Instance pour laquelle la vue a préparé la requête : refus `instance_changed` si l'instance
    /// active a changé entre-temps (la réponse irait dans le cache de la mauvaise instance).
    #[serde(default)]
    pub instance_id: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
#[serde(tag = "kind", rename_all = "camelCase")]
pub enum ApiResponseBody {
    Empty,
    /// Réponse `application/json` ou `…+json` lisible.
    Json {
        value: Value,
    },
    /// Tout le reste (PDF, images, CSV…), en base64.
    Binary {
        base64: String,
    },
}

/// Réponse HTTP rendue à la vue, quel que soit son statut.
#[derive(Debug, Clone, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ApiResponse {
    pub status: u16,
    /// En-têtes utiles, noms en minuscules (liste fermée).
    pub headers: BTreeMap<String, String>,
    pub body: ApiResponseBody,
    /// Vrai si la requête portait le jeton et que l'instance a répondu 401 : le jeton a été purgé.
    pub session_ended: bool,
}

/// Bornes d'une requête.
#[derive(Debug, Clone, Copy)]
pub struct Limits {
    pub max_bytes: usize,
    /// Délai jusqu'à l'en-tête de réponse ; `None` : celui du type de corps.
    pub response_timeout: Option<Duration>,
}

impl Limits {
    pub fn bytes(max_bytes: usize) -> Self {
        Limits {
            max_bytes,
            response_timeout: None,
        }
    }

    /// Délai demandé par la vue, borné : ni nul, ni sans fin.
    pub fn with_timeout_ms(mut self, timeout_ms: Option<u64>) -> Self {
        self.response_timeout = timeout_ms.map(|ms| {
            Duration::from_millis(ms).clamp(Duration::from_secs(1), MAX_RESPONSE_TIMEOUT)
        });
        self
    }
}

pub struct RawResponse {
    pub status: u16,
    pub headers: HeaderMap,
    pub body: Vec<u8>,
}

/// Méthodes admises (pas de `PATCH` dans l'API, ARCHITECTURE §3.2).
pub fn parse_method(raw: &str) -> ShellResult<Method> {
    match raw.to_ascii_uppercase().as_str() {
        "GET" => Ok(Method::GET),
        "HEAD" => Ok(Method::HEAD),
        "POST" => Ok(Method::POST),
        "PUT" => Ok(Method::PUT),
        "DELETE" => Ok(Method::DELETE),
        _ => Err(ShellError::invalid_params("unsupported HTTP method")),
    }
}

pub fn is_read(method: &Method) -> bool {
    method == Method::GET || method == Method::HEAD
}

pub fn request_headers(custom: &BTreeMap<String, String>) -> ShellResult<HeaderMap> {
    let mut headers = HeaderMap::new();
    headers.insert(ACCEPT, HeaderValue::from_static(DEFAULT_ACCEPT));
    for (name, value) in custom {
        let lower = name.to_ascii_lowercase();
        if !ALLOWED_REQUEST_HEADERS.contains(&lower.as_str()) {
            return Err(ShellError::invalid_params(format!(
                "request header not allowed: {lower}"
            )));
        }
        let name = HeaderName::from_bytes(lower.as_bytes())
            .map_err(|_| ShellError::invalid_params("invalid header name"))?;
        let value = HeaderValue::from_str(value)
            .map_err(|_| ShellError::invalid_params("invalid header value"))?;
        headers.insert(name, value);
    }
    headers.insert(CLIENT_HEADER, HeaderValue::from_static(CLIENT_HEADER_VALUE));
    Ok(headers)
}

fn multipart_form(parts: Vec<ApiPart>) -> ShellResult<multipart::Form> {
    let mut form = multipart::Form::new();
    let mut total = 0usize;
    for part in parts {
        if part.name.is_empty() || part.name.chars().any(|c| c.is_control() || c == '"') {
            return Err(ShellError::invalid_params("invalid multipart field name"));
        }
        let field = match (part.value, part.data_base64) {
            (Some(value), None) => multipart::Part::text(value),
            (None, Some(data)) => {
                let bytes = crate::save::decode_content(&data)?;
                total += bytes.len();
                if total > MAX_FILE_BYTES {
                    return Err(ShellError::new(ErrorCode::TooLarge, "files too large"));
                }
                let file_name =
                    crate::save::safe_file_name(part.file_name.as_deref().unwrap_or("file"));
                multipart::Part::bytes(bytes)
                    .file_name(file_name)
                    .mime_str(
                        part.content_type
                            .as_deref()
                            .unwrap_or("application/octet-stream"),
                    )
                    .map_err(|_| ShellError::invalid_params("invalid multipart content type"))?
            }
            _ => {
                return Err(ShellError::invalid_params(
                    "a multipart part needs either `value` or `dataBase64`",
                ))
            }
        };
        form = form.part(part.name, field);
    }
    Ok(form)
}

fn map_send_error(error: reqwest::Error) -> ShellError {
    let mut source: Option<&(dyn std::error::Error + 'static)> = Some(&error);
    while let Some(current) = source {
        if current.is::<ForeignRedirect>() {
            return ShellError::new(
                ErrorCode::ForeignRedirect,
                "the instance redirected to another origin",
            );
        }
        source = current.source();
    }
    if error.is_timeout() {
        ShellError::new(ErrorCode::Timeout, "no response in time")
    } else {
        // Le détail (hôte, cause) reste dans le journal natif.
        eprintln!("[conventionist] network error: {}", error.without_url());
        ShellError::new(ErrorCode::Network, "the instance could not be reached")
    }
}

/// Envoie la requête et lit la réponse, bornée à `max_bytes`.
///
/// `url` doit déjà avoir été vérifiée (`BaseUrl::endpoint`). Toute réponse HTTP, quel que soit son
/// statut, est un succès de transport ; une erreur signifie qu'aucune réponse exploitable n'est
/// arrivée (`network`, `timeout`, `foreign_redirect`, `too_large`).
pub async fn send(
    client: &reqwest::Client,
    method: Method,
    url: Url,
    mut headers: HeaderMap,
    bearer: Option<&Secret>,
    body: Option<ApiBody>,
    limits: Limits,
) -> ShellResult<RawResponse> {
    let max_bytes = limits.max_bytes;
    if let Some(token) = bearer {
        let mut value = HeaderValue::from_str(&format!("Bearer {}", token.expose()))
            .map_err(|_| ShellError::new(ErrorCode::Internal, "invalid session token"))?;
        value.set_sensitive(true);
        headers.insert(AUTHORIZATION, value);
    }
    if body.is_some() && is_read(&method) {
        return Err(ShellError::invalid_params("a read request has no body"));
    }
    let mut timeout = RESPONSE_TIMEOUT;
    let is_write = !is_read(&method);
    let mut request = client.request(method, url);
    match body {
        // Même contrat que le site : une écriture sans corps s'annonce en JSON.
        None if is_write => {
            headers.insert(CONTENT_TYPE, HeaderValue::from_static("application/json"));
        }
        None => {}
        Some(ApiBody::Json { value }) => {
            let bytes = serde_json::to_vec(&value)
                .map_err(|_| ShellError::invalid_params("unserialisable JSON body"))?;
            headers.insert(CONTENT_TYPE, HeaderValue::from_static("application/json"));
            request = request.body(bytes);
        }
        Some(ApiBody::Multipart { parts }) => {
            timeout = UPLOAD_TIMEOUT;
            request = request.multipart(multipart_form(parts)?);
        }
    }
    let timeout = limits.response_timeout.unwrap_or(timeout);
    let timed_out = || ShellError::new(ErrorCode::Timeout, "no response in time");
    let mut response = tokio::time::timeout(timeout, request.headers(headers).send())
        .await
        .map_err(|_| timed_out())?
        .map_err(map_send_error)?;

    let status = response.status().as_u16();
    let headers = response.headers().clone();
    let too_large = || ShellError::new(ErrorCode::TooLarge, "response too large");
    if response
        .content_length()
        .is_some_and(|length| length > max_bytes as u64)
    {
        return Err(too_large());
    }
    let read_body = async {
        let mut body = Vec::new();
        while let Some(chunk) = tokio::time::timeout(RESPONSE_TIMEOUT, response.chunk())
            .await
            .map_err(|_| timed_out())?
            .map_err(map_send_error)?
        {
            if body.len() + chunk.len() > max_bytes {
                return Err(too_large());
            }
            body.extend_from_slice(&chunk);
        }
        Ok(body)
    };
    let body = tokio::time::timeout(BODY_TIMEOUT, read_body)
        .await
        .map_err(|_| timed_out())??;
    Ok(RawResponse {
        status,
        headers,
        body,
    })
}

pub fn is_json_content_type(headers: &HeaderMap) -> bool {
    headers
        .get(CONTENT_TYPE)
        .and_then(|value| value.to_str().ok())
        .map(|value| {
            value
                .split(';')
                .next()
                .unwrap_or("")
                .trim()
                .to_ascii_lowercase()
        })
        .is_some_and(|mime| mime == "application/json" || mime.ends_with("+json"))
}

pub fn exposed_headers(headers: &HeaderMap) -> BTreeMap<String, String> {
    EXPOSED_RESPONSE_HEADERS
        .iter()
        .filter_map(|name| {
            let value = headers.get(*name)?.to_str().ok()?;
            Some((name.to_string(), value.to_string()))
        })
        .collect()
}

pub fn response_body(headers: &HeaderMap, body: &[u8]) -> ApiResponseBody {
    if body.is_empty() {
        return ApiResponseBody::Empty;
    }
    if is_json_content_type(headers) {
        if let Ok(value) = serde_json::from_slice(body) {
            return ApiResponseBody::Json { value };
        }
    }
    ApiResponseBody::Binary {
        base64: base64::engine::general_purpose::STANDARD.encode(body),
    }
}
