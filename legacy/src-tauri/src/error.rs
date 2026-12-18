//! Error type of every command, serialised exactly like the TS `BackendError`
//! (`src/lib/backend/errors.ts`): `{ code, message, violations? }`. Tauri rejects `invoke()` with
//! this object and `api_call` turns it into an `ApiError`.

use serde::Serialize;
use serde_json::{Map, Value};

use crate::models::DeleteBlocker;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ErrorCode {
    NotFound,
    ValidationFailed,
    Forbidden,
    Unauthenticated,
    Conflict,
    /// `register_attendee` when the context user is already registered (BR-031, Q-03).
    AlreadyRegistered,
    InvalidParams,
    UnknownCommand,
    Internal,
}

impl ErrorCode {
    pub fn as_str(self) -> &'static str {
        match self {
            ErrorCode::NotFound => "not_found",
            ErrorCode::ValidationFailed => "validation_failed",
            ErrorCode::Forbidden => "forbidden",
            ErrorCode::Unauthenticated => "unauthenticated",
            ErrorCode::Conflict => "conflict",
            ErrorCode::AlreadyRegistered => "already_registered",
            ErrorCode::InvalidParams => "invalid_params",
            ErrorCode::UnknownCommand => "unknown_command",
            ErrorCode::Internal => "internal",
        }
    }
}

/// A payload rule failure: `field` is the payload field, `message` a `validators.*` i18n key.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Violation {
    pub field: String,
    pub message: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub params: Option<Map<String, Value>>,
}

impl Violation {
    pub fn new(field: &str, message: &str) -> Self {
        Violation {
            field: field.to_string(),
            message: message.to_string(),
            params: None,
        }
    }

    pub fn with_param(mut self, key: &str, value: impl Into<Value>) -> Self {
        self.params
            .get_or_insert_with(Map::new)
            .insert(key.to_string(), value.into());
        self
    }
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct AppError {
    pub code: ErrorCode,
    /// i18n key when possible (`errors.not_found`), plain text otherwise.
    pub message: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub violations: Option<Vec<Violation>>,
    /// `delete_*` conflicts: the children that block the deletion (QUIRKS-1 Q-23).
    #[serde(skip_serializing_if = "Option::is_none")]
    pub blocking: Option<Vec<DeleteBlocker>>,
}

pub type AppResult<T> = Result<T, AppError>;

impl AppError {
    pub fn new(code: ErrorCode, message: impl Into<String>) -> Self {
        AppError {
            code,
            message: message.into(),
            violations: None,
            blocking: None,
        }
    }

    /// Error with the default message `errors.<code>` (TS `new BackendError(code)`).
    pub fn of(code: ErrorCode) -> Self {
        Self::new(code, format!("errors.{}", code.as_str()))
    }

    pub fn not_found() -> Self {
        Self::of(ErrorCode::NotFound)
    }

    pub fn forbidden() -> Self {
        Self::of(ErrorCode::Forbidden)
    }

    pub fn unauthenticated() -> Self {
        Self::of(ErrorCode::Unauthenticated)
    }

    pub fn conflict(message: &str) -> Self {
        Self::new(ErrorCode::Conflict, message)
    }

    pub fn invalid_params(message: impl Into<String>) -> Self {
        Self::new(ErrorCode::InvalidParams, message)
    }

    pub fn internal() -> Self {
        Self::of(ErrorCode::Internal)
    }

    pub fn validation(violations: Vec<Violation>) -> Self {
        AppError {
            code: ErrorCode::ValidationFailed,
            message: "errors.validation_failed".to_string(),
            violations: Some(violations),
            blocking: None,
        }
    }

    /// `conflict` `errors.delete_has_dependents` naming the children that block a `delete_*`
    /// (Q-23). Only the kinds with a non-zero count are listed, in the given order.
    pub fn has_dependents(blocking: Vec<DeleteBlocker>) -> Self {
        AppError {
            blocking: Some(blocking.into_iter().filter(|b| b.count > 0).collect()),
            ..Self::conflict("errors.delete_has_dependents")
        }
    }

    /// Fields of the violations, for tests and logs.
    pub fn violation_fields(&self) -> Vec<&str> {
        self.violations
            .iter()
            .flatten()
            .map(|v| v.field.as_str())
            .collect()
    }

    /// `(field, message)` pairs of the violations.
    pub fn violation_pairs(&self) -> Vec<(&str, &str)> {
        self.violations
            .iter()
            .flatten()
            .map(|v| (v.field.as_str(), v.message.as_str()))
            .collect()
    }
}

impl std::fmt::Display for AppError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "{}: {}", self.code.as_str(), self.message)
    }
}

impl std::error::Error for AppError {}

/// Port of `toBackendError()`: SQLite constraint failures the command did not anticipate become
/// `conflict` errors (foreign key → `errors.delete_has_dependents`, unique → `errors.conflict`),
/// anything else is `internal` (details only in the logs).
impl From<rusqlite::Error> for AppError {
    fn from(error: rusqlite::Error) -> Self {
        let message = error.to_string();
        if message.contains("FOREIGN KEY constraint failed") {
            return AppError::conflict("errors.delete_has_dependents");
        }
        if message.contains("UNIQUE constraint failed") {
            return AppError::of(ErrorCode::Conflict);
        }
        eprintln!("[conventionist] database error: {message}");
        AppError::internal()
    }
}

impl From<serde_json::Error> for AppError {
    fn from(error: serde_json::Error) -> Self {
        AppError::invalid_params(format!("Invalid arguments: {error}"))
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn serialises_like_the_ts_backend_error() {
        assert_eq!(
            serde_json::to_value(AppError::not_found()).unwrap(),
            json!({ "code": "not_found", "message": "errors.not_found" })
        );
        let error = AppError::validation(vec![
            Violation::new("name", "validators.name_blank"),
            Violation::new("city", "validators.too_long").with_param("max", 255),
        ]);
        assert_eq!(
            serde_json::to_value(error).unwrap(),
            json!({
                "code": "validation_failed",
                "message": "errors.validation_failed",
                "violations": [
                    { "field": "name", "message": "validators.name_blank" },
                    { "field": "city", "message": "validators.too_long", "params": { "max": 255 } }
                ]
            })
        );
    }

    #[test]
    fn maps_sqlite_constraint_errors() {
        let conn = rusqlite::Connection::open_in_memory().unwrap();
        conn.execute_batch(
            "PRAGMA foreign_keys=ON; CREATE TABLE p (id TEXT PRIMARY KEY);
             CREATE TABLE c (id TEXT PRIMARY KEY, p TEXT REFERENCES p(id));
             INSERT INTO p VALUES ('a'); INSERT INTO c VALUES ('x', 'a');",
        )
        .unwrap();
        let fk: AppError = conn.execute("DELETE FROM p", []).unwrap_err().into();
        assert_eq!(fk, AppError::conflict("errors.delete_has_dependents"));
        let unique: AppError = conn
            .execute("INSERT INTO p VALUES ('a')", [])
            .unwrap_err()
            .into();
        assert_eq!(unique.code, ErrorCode::Conflict);
        assert_eq!(unique.message, "errors.conflict");
        let other: AppError = conn.execute("SELECT nope", []).unwrap_err().into();
        assert_eq!(other.code, ErrorCode::Internal);
    }
}
