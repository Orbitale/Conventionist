//! Erreur renvoyée à la vue par toutes les commandes : `{ code, message, details? }`.
//!
//! `code` est stable (contrat du transport TypeScript) ; `message` est un texte de diagnostic en
//! anglais, jamais affiché tel quel (la vue traduit à partir du code). Une erreur ne contient
//! jamais de jeton ni de mot de passe.

use serde::Serialize;
use serde_json::Value;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ErrorCode {
    /// Paramètre de commande invalide (méthode, chemin, corps, nom de fichier…).
    InvalidParams,
    /// L'URL saisie n'est pas une URL de base d'instance acceptable.
    InvalidUrl,
    /// Schéma `http` refusé (`https` obligatoire ; exception locale en débogage seulement).
    InsecureUrl,
    /// Aucune réponse : DNS, connexion, TLS, coupure.
    Network,
    /// Pas de réponse dans le délai (8 s).
    Timeout,
    /// L'URL répond, mais pas comme une instance Conventionist (`GET /api/instance`).
    NotAnInstance,
    /// L'instance exige une application plus récente (MOB-04).
    ClientTooOld,
    /// L'instance est trop ancienne pour cette application (MOB-04).
    InstanceTooOld,
    /// Une instance de même origine est déjà enregistrée.
    DuplicateInstance,
    /// Instance inconnue du registre.
    NotFound,
    /// L'instance active n'est plus celle pour laquelle la requête a été préparée.
    InstanceChanged,
    /// Aucune instance active.
    NoActiveInstance,
    /// L'URL de la requête sort de l'origine (ou du chemin de base) de l'instance active.
    ForeignOrigin,
    /// La réponse redirigeait vers une autre origine : non suivie.
    ForeignRedirect,
    /// Chemin réservé aux commandes de session (`login`, `logout`) : il délivre ou révoque un jeton.
    ReservedPath,
    /// Écriture refusée : l'instance active est incompatible avec cette application (MOB-04).
    IncompatibleInstance,
    /// Réponse (ou fichier) dépassant la taille admise.
    TooLarge,
    /// Stockage local défaillant (registre, trousseau, fichier à enregistrer).
    Storage,
    Internal,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct ShellError {
    pub code: ErrorCode,
    pub message: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub details: Option<Value>,
}

pub type ShellResult<T> = Result<T, ShellError>;

impl ShellError {
    pub fn new(code: ErrorCode, message: impl Into<String>) -> Self {
        ShellError {
            code,
            message: message.into(),
            details: None,
        }
    }

    pub fn with_details(mut self, details: Value) -> Self {
        self.details = Some(details);
        self
    }

    pub fn invalid_params(message: impl Into<String>) -> Self {
        Self::new(ErrorCode::InvalidParams, message)
    }

    pub fn invalid_url(message: impl Into<String>) -> Self {
        Self::new(ErrorCode::InvalidUrl, message)
    }

    pub fn not_found() -> Self {
        Self::new(ErrorCode::NotFound, "unknown instance")
    }

    pub fn no_active_instance() -> Self {
        Self::new(ErrorCode::NoActiveInstance, "no active instance")
    }

    /// Défaillance locale : le détail va dans le journal, pas dans la vue.
    pub fn storage(context: &str, detail: impl std::fmt::Display) -> Self {
        eprintln!("[conventionist] {context}: {detail}");
        Self::new(ErrorCode::Storage, context)
    }
}

impl std::fmt::Display for ShellError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "{:?}: {}", self.code, self.message)
    }
}

impl std::error::Error for ShellError {}
