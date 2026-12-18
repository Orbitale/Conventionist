//! URL de base d'une instance (SEC-20 f) et URL des requêtes qui lui sont adressées (SEC-20 b).
//!
//! Forme normalisée : schéma en minuscules, hôte en punycode, **port explicite**, chemin de base
//! conservé sans `/` final, ni identifiants, ni requête, ni fragment — par exemple
//! `https://xn--caf-dma.example:443/conv`. L'**origine** (`schéma://hôte:port`) est la clé de
//! tout cloisonnement : registre, jeton, et — côté vue — cache.

use url::Url;

use crate::error::{ErrorCode, ShellError, ShellResult};

/// Préfixe obligatoire de tout chemin passé à `api_request`.
pub const API_PREFIX: &str = "/api/";
const MAX_URL_LENGTH: usize = 2048;

/// Schémas admis. L'exception `http` locale **n'existe pas** dans une construction de production :
/// la variante n'y est pas compilée (SEC-20 b, FS MOB-02).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum SchemePolicy {
    HttpsOnly,
    /// `http` admis pour `localhost`, les adresses de bouclage et les adresses privées (dont
    /// `10.0.2.2`, l'hôte vu depuis l'émulateur Android).
    #[cfg(debug_assertions)]
    AllowLocalHttp,
}

impl SchemePolicy {
    /// Politique de cette construction.
    pub const fn of_build() -> Self {
        #[cfg(debug_assertions)]
        {
            SchemePolicy::AllowLocalHttp
        }
        #[cfg(not(debug_assertions))]
        {
            SchemePolicy::HttpsOnly
        }
    }

    fn allows(self, url: &Url) -> bool {
        match (self, url.scheme()) {
            (_, "https") => true,
            #[cfg(debug_assertions)]
            (SchemePolicy::AllowLocalHttp, "http") => url.host().is_some_and(|h| is_local_host(&h)),
            _ => false,
        }
    }
}

#[cfg(debug_assertions)]
fn is_local_host(host: &url::Host<&str>) -> bool {
    use std::net::{Ipv4Addr, Ipv6Addr};
    use url::Host;

    fn local_v4(ip: Ipv4Addr) -> bool {
        ip.is_loopback() || ip.is_private()
    }
    // Bouclage, adresses locales uniques (fc00::/7), et IPv4 locales « mappées ».
    fn local_v6(ip: Ipv6Addr) -> bool {
        ip.is_loopback()
            || (ip.segments()[0] & 0xfe00) == 0xfc00
            || ip.to_ipv4_mapped().is_some_and(local_v4)
    }
    match host {
        Host::Domain(domain) => *domain == "localhost",
        Host::Ipv4(ip) => local_v4(*ip),
        Host::Ipv6(ip) => local_v6(*ip),
    }
}

/// `schéma://hôte:port`, port toujours explicite ; l'hôte IPv6 garde ses crochets.
pub fn origin_of(url: &Url) -> Option<String> {
    let host = url.host_str().filter(|h| !h.is_empty())?;
    let port = url.port_or_known_default()?;
    Some(format!("{}://{host}:{port}", url.scheme()))
}

fn has_forbidden_char(raw: &str) -> bool {
    raw.chars()
        .any(|c| c.is_control() || c.is_whitespace() || c == '\\')
}

/// URL de base normalisée d'une instance.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct BaseUrl {
    /// Forme normalisée (voir le module), sans `/` final.
    normalized: String,
    origin: String,
    /// Hôte à afficher en permanence (SEC-20 c) : punycode, avec le port s'il n'est pas celui du
    /// schéma.
    host: String,
    /// Chemin de base, `""` ou `/conv` (jamais de `/` final).
    base_path: String,
}

impl BaseUrl {
    /// Valide et normalise l'URL saisie. Sans schéma, `https://` est supposé.
    pub fn parse(raw: &str, policy: SchemePolicy) -> ShellResult<Self> {
        let raw = raw.trim();
        if raw.is_empty() {
            return Err(ShellError::invalid_url("empty URL"));
        }
        if raw.len() > MAX_URL_LENGTH || has_forbidden_char(raw) {
            return Err(ShellError::invalid_url("forbidden character or length"));
        }
        // `//hôte` (URL relative au schéma) et `/chemin` ne sont pas des URL de base.
        if raw.starts_with('/') {
            return Err(ShellError::invalid_url("relative URL"));
        }
        let candidate = if raw.contains("://") {
            raw.to_string()
        } else {
            format!("https://{raw}")
        };
        // Exactement « schéma://hôte » : l'analyse WHATWG tolérerait `https:///hôte`.
        let authority = candidate.split_once("://").map_or("", |(_, rest)| rest);
        if authority.is_empty() || authority.starts_with('/') {
            return Err(ShellError::invalid_url("missing host"));
        }
        let url = Url::parse(&candidate).map_err(|_| ShellError::invalid_url("unparsable URL"))?;
        if !matches!(url.scheme(), "http" | "https") {
            return Err(ShellError::invalid_url("unsupported scheme"));
        }
        if !url.username().is_empty() || url.password().is_some() {
            return Err(ShellError::invalid_url("credentials are not allowed"));
        }
        if url.query().is_some() || url.fragment().is_some() {
            return Err(ShellError::invalid_url(
                "query and fragment are not allowed",
            ));
        }
        let origin = origin_of(&url).ok_or_else(|| ShellError::invalid_url("missing host"))?;
        if !policy.allows(&url) {
            return Err(ShellError::new(ErrorCode::InsecureUrl, "https is required"));
        }
        let base_path = url.path().trim_end_matches('/').to_string();
        if base_path.contains("//") {
            return Err(ShellError::invalid_url("empty path segment"));
        }
        let host_name = url.host_str().unwrap_or_default();
        let host = match url.port() {
            Some(port) => format!("{host_name}:{port}"),
            None => host_name.to_string(),
        };
        Ok(BaseUrl {
            normalized: format!("{origin}{base_path}"),
            origin,
            host,
            base_path,
        })
    }

    pub fn as_str(&self) -> &str {
        &self.normalized
    }

    pub fn origin(&self) -> &str {
        &self.origin
    }

    pub fn host(&self) -> &str {
        &self.host
    }

    /// URL d'une requête d'API : `chemin de base + path + query`.
    ///
    /// `path` est un chemin absolu sous `/api/`, sans requête ni fragment (la requête passe par
    /// `query`, encodée ici). Sont refusés : `//hôte`, `\`, segments `.` et `..` (même encodés),
    /// caractères de contrôle. L'URL obtenue est revérifiée : même origine, sous le chemin de base.
    pub fn endpoint(&self, path: &str, query: &[(String, String)]) -> ShellResult<Url> {
        let foreign = |message: &str| ShellError::new(ErrorCode::ForeignOrigin, message);
        if !path.starts_with(API_PREFIX) {
            return Err(foreign("the path must start with /api/"));
        }
        if path.len() > MAX_URL_LENGTH
            || has_forbidden_char(path)
            || path.contains(['?', '#'])
            || path.contains("//")
        {
            return Err(foreign("forbidden character in path"));
        }
        let dotted = path.split('/').any(|segment| {
            let decoded = segment.to_ascii_lowercase().replace("%2e", ".");
            decoded == "." || decoded == ".."
        });
        if dotted
            || path.to_ascii_lowercase().contains("%2f")
            || path.contains("%5c")
            || path.contains("%5C")
        {
            return Err(foreign("dot segment or encoded separator in path"));
        }
        let mut url = Url::parse(&format!("{}{path}", self.normalized))
            .map_err(|_| foreign("unparsable request URL"))?;
        if !query.is_empty() {
            url.query_pairs_mut()
                .extend_pairs(query.iter().map(|(k, v)| (k.as_str(), v.as_str())));
        }
        let expected_prefix = format!("{}{API_PREFIX}", self.base_path);
        if origin_of(&url).as_deref() != Some(self.origin.as_str())
            || !url.path().starts_with(&expected_prefix)
            || !url.username().is_empty()
            || url.password().is_some()
            || url.fragment().is_some()
        {
            return Err(foreign("the request URL leaves the active instance"));
        }
        Ok(url)
    }

    /// Chemin (relatif au chemin de base, sous `/api/`) d'une ressource annoncée par l'instance,
    /// donnée en chemin absolu ou en URL complète. `None` si elle sort de l'instance.
    pub fn api_path_of(&self, reference: &str) -> Option<String> {
        let reference = reference.trim();
        let path = if reference.starts_with('/') && !reference.starts_with("//") {
            let relative = reference
                .strip_prefix(&self.base_path)
                .filter(|rest| rest.starts_with(API_PREFIX))
                .unwrap_or(reference);
            relative.to_string()
        } else {
            let url = Url::parse(reference).ok()?;
            if origin_of(&url).as_deref() != Some(self.origin.as_str())
                || url.query().is_some()
                || url.fragment().is_some()
            {
                return None;
            }
            url.path().strip_prefix(&self.base_path)?.to_string()
        };
        self.endpoint(&path, &[]).ok().map(|_| path)
    }
}
