//! Partie pure de `save_file` (FS MOB-05) : nom de fichier sûr et décodage du contenu. Le choix de
//! l'emplacement (boîte de dialogue du système) est dans `crate::app`.

use base64::Engine;
use serde::{Deserialize, Serialize};

use crate::error::{ErrorCode, ShellError, ShellResult};
use crate::http::MAX_FILE_BYTES;
use crate::instance_info::is_invisible;

pub const DEFAULT_FILE_NAME: &str = "conventionist-export";
const MAX_FILE_NAME_CHARS: usize = 120;

/// Paramètres de la commande `save_file`.
#[derive(Debug, Clone, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct SaveFileRequest {
    /// Nom proposé (souvent tiré de `Content-Disposition`, donc fourni par l'instance).
    pub file_name: String,
    /// Type MIME, par exemple `application/pdf`.
    #[serde(default)]
    pub mime_type: Option<String>,
    pub data_base64: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct SaveFileOutcome {
    /// Faux si l'utilisateur a refermé la boîte de dialogue.
    pub saved: bool,
}

/// Nom de fichier sans chemin ni caractère réservé : ce nom vient de l'instance, qui ne doit pas
/// pouvoir viser un emplacement (`../../.bashrc`) ni un fichier caché, ni déguiser l'extension par un
/// caractère invisible (`rapport<RLO>fdp.exe`).
pub fn safe_file_name(raw: &str) -> String {
    let last = raw.rsplit(['/', '\\']).next().unwrap_or("");
    let cleaned: String = last
        .chars()
        .filter(|c| !is_invisible(*c) && !matches!(c, '<' | '>' | ':' | '"' | '|' | '?' | '*'))
        .collect();
    let cleaned = cleaned
        .trim()
        .trim_start_matches('.')
        .trim_end_matches(['.', ' ']);
    let name: String = cleaned.chars().take(MAX_FILE_NAME_CHARS).collect();
    if name.is_empty() {
        DEFAULT_FILE_NAME.to_string()
    } else {
        name
    }
}

/// Extension (sans point, en minuscules) d'un nom déjà assaini, si elle est simple.
pub fn extension_of(file_name: &str) -> Option<String> {
    let (stem, extension) = file_name.rsplit_once('.')?;
    let simple = !stem.is_empty()
        && (1..=8).contains(&extension.len())
        && extension.bytes().all(|b| b.is_ascii_alphanumeric());
    simple.then(|| extension.to_ascii_lowercase())
}

/// Type MIME simple (`type/sous-type`), sinon `None`.
pub fn safe_mime_type(raw: Option<&str>) -> Option<String> {
    let mime = raw?.split(';').next()?.trim().to_ascii_lowercase();
    let (kind, subtype) = mime.split_once('/')?;
    let token = |part: &str| {
        !part.is_empty()
            && part.len() <= 64
            && part
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'-' | b'+' | b'.'))
    };
    (token(kind) && token(subtype)).then_some(mime)
}

pub fn decode_content(data_base64: &str) -> ShellResult<Vec<u8>> {
    if data_base64.len() > MAX_FILE_BYTES / 3 * 4 + 4 {
        return Err(ShellError::new(ErrorCode::TooLarge, "file too large"));
    }
    base64::engine::general_purpose::STANDARD
        .decode(data_base64)
        .map_err(|_| ShellError::invalid_params("invalid base64 data"))
}
