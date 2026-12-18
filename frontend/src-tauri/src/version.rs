//! Versions et compatibilité entre l'application et une instance (FS MOB-04).

use serde::{Deserialize, Serialize};

/// Version de ce client, annoncée à l'instance et comparée à son `minClientVersion` : celle du
/// frontend (`package.json`), relevée par `build.rs`.
pub const CLIENT_VERSION: &str = env!("CONVENTIONIST_CLIENT_VERSION");

/// Plus ancienne version d'API que cette application sait utiliser (« ou l'inverse » de MOB-04).
/// À relever quand le client cesse de gérer un ancien contrat.
pub const MIN_API_VERSION: &str = "0.1.0";

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Compatibility {
    Compatible,
    /// L'instance exige une application plus récente.
    ClientTooOld,
    /// L'instance est trop ancienne pour cette application.
    InstanceTooOld,
}

/// `majeur.mineur.correctif` ; un `v` initial, une pré-version (`-rc.1`) et des métadonnées
/// (`+build`) sont ignorés ; mineur et correctif absents valent 0. `None` si illisible.
pub fn parse_version(raw: &str) -> Option<(u64, u64, u64)> {
    let raw = raw.trim();
    let raw = raw.strip_prefix(['v', 'V']).unwrap_or(raw);
    let core = raw.split(['-', '+']).next()?;
    let mut parts = core.split('.');
    let mut next = |required: bool| -> Option<u64> {
        match parts.next() {
            Some(part) if !part.is_empty() && part.len() <= 9 => {
                part.bytes().all(|b| b.is_ascii_digit()).then_some(())?;
                part.parse().ok()
            }
            Some(_) => None,
            None if required => None,
            None => Some(0),
        }
    };
    let version = (next(true)?, next(false)?, next(false)?);
    parts.next().is_none().then_some(version)
}

/// Compatibilité de `client` (cette application) avec une instance qui annonce `api_version` et
/// `min_client_version`. Une version illisible rend l'instance incompatible (refus par défaut).
pub fn compatibility_of(
    client: &str,
    min_api: &str,
    api_version: &str,
    min_client_version: &str,
) -> Compatibility {
    let (Some(client), Some(min_api)) = (parse_version(client), parse_version(min_api)) else {
        return Compatibility::ClientTooOld;
    };
    match parse_version(min_client_version) {
        Some(min_client) if client >= min_client => {}
        _ => return Compatibility::ClientTooOld,
    }
    match parse_version(api_version) {
        Some(api) if api >= min_api => Compatibility::Compatible,
        _ => Compatibility::InstanceTooOld,
    }
}

/// Compatibilité de cette application avec une instance.
pub fn compatibility(api_version: &str, min_client_version: &str) -> Compatibility {
    compatibility_of(
        CLIENT_VERSION,
        MIN_API_VERSION,
        api_version,
        min_client_version,
    )
}
