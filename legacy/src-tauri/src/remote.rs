//! Pure part of `remote_call` (`docs/INSTANCES.md` §3): the request URL and the mapping of the
//! responses of a remote Conventionist server to the errors the front receives. The HTTP client
//! itself (`reqwest`) is in `crate::app_commands::remote_call`, behind the `app` feature.

use serde::Serialize;
use serde_json::Value;

use crate::error::AppError;

/// Header sent with every request so that the server answers with the session token.
pub const CLIENT_HEADER: &str = "X-Conventionist-Client";
pub const CLIENT_HEADER_VALUE: &str = "app";
/// Response header carrying the session token (empty = logged out).
pub const SESSION_HEADER: &str = "X-Conventionist-Session";
pub const TIMEOUT_SECONDS: u64 = 30;

/// Rejection of `remote_call`: `{ code, message, violations?, blocking?, status }`. `code` is the
/// server's (any string: the web target has codes the Rust backend does not, such as
/// `too_many_requests`); `status` is the HTTP status, `0` when no response was received.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct RemoteError {
    pub code: String,
    pub message: String,
    /// Boxed: keeps the error small (`clippy::result_large_err`); serialised as the plain value.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub violations: Option<Box<Value>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub blocking: Option<Box<Value>>,
    pub status: u16,
}

impl RemoteError {
    pub fn new(code: &str, message: &str, status: u16) -> Self {
        RemoteError {
            code: code.to_string(),
            message: message.to_string(),
            violations: None,
            blocking: None,
            status,
        }
    }

    /// The server could not be reached (DNS, connection, TLS, timeout).
    pub fn network() -> Self {
        Self::new("network", "errors.network", 0)
    }

    pub fn internal(status: u16) -> Self {
        Self::new("internal", "errors.internal", status)
    }

    /// No remote instance is active: the front must call the command with `invoke()`.
    pub fn not_remote() -> Self {
        Self::new("conflict", "errors.instance_not_remote", 0)
    }
}

/// A local failure (registry write...) with `status: 0`.
impl From<AppError> for RemoteError {
    fn from(error: AppError) -> Self {
        let value = serde_json::to_value(&error).unwrap_or(Value::Null);
        RemoteError {
            code: error.code.as_str().to_string(),
            message: error.message,
            violations: value.get("violations").cloned().map(Box::new),
            blocking: value.get("blocking").cloned().map(Box::new),
            status: 0,
        }
    }
}

/// Command names are `snake_case` identifiers: anything else would change the request path.
pub fn is_valid_command_name(command: &str) -> bool {
    !command.is_empty()
        && command
            .bytes()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'_')
}

/// `{url}/api/commands/{command}` (`url` is normalised: no trailing `/`).
pub fn command_url(base_url: &str, command: &str) -> Result<String, RemoteError> {
    if !is_valid_command_name(command) {
        return Err(RemoteError::new(
            "invalid_params",
            &format!("Invalid argument `command`: unknown command {command:?}"),
            0,
        ));
    }
    Ok(format!(
        "{}/api/commands/{command}",
        base_url.trim_end_matches('/')
    ))
}

/// The `params` sent as JSON body: `null`/missing → `{}`.
pub fn request_body(params: Option<Value>) -> Value {
    match params {
        None | Some(Value::Null) => Value::Object(Default::default()),
        Some(params) => params,
    }
}

/// The result of a response: 2xx → its JSON body as is (empty body → `null`); otherwise the
/// error of [`error_from_response`].
pub fn map_response(status: u16, body: &[u8]) -> Result<Value, RemoteError> {
    if (200..300).contains(&status) {
        if body.iter().all(u8::is_ascii_whitespace) {
            return Ok(Value::Null);
        }
        return serde_json::from_slice(body).map_err(|_| RemoteError::internal(status));
    }
    Err(error_from_response(status, body))
}

/// An error response: `{ error: { code, message, violations?, blocking? } }` → `{ code, message,
/// violations?, blocking?, status }`; 413 → `payload_too_large`; an unreadable body → `internal`.
pub fn error_from_response(status: u16, body: &[u8]) -> RemoteError {
    if status == 413 {
        return RemoteError::new("payload_too_large", "errors.payload_too_large", 413);
    }
    let Ok(json) = serde_json::from_slice::<Value>(body) else {
        return RemoteError::internal(status);
    };
    let Some(error) = json.get("error").and_then(Value::as_object) else {
        return RemoteError::internal(status);
    };
    let Some(code) = error
        .get("code")
        .and_then(Value::as_str)
        .filter(|c| !c.is_empty())
    else {
        return RemoteError::internal(status);
    };
    let message = error
        .get("message")
        .and_then(Value::as_str)
        .map(str::to_string)
        .unwrap_or_else(|| format!("errors.{code}"));
    let present = |key: &str| {
        error
            .get(key)
            .filter(|v| !v.is_null())
            .cloned()
            .map(Box::new)
    };
    RemoteError {
        code: code.to_string(),
        message,
        violations: present("violations"),
        blocking: present("blocking"),
        status,
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn builds_the_command_url() {
        assert_eq!(
            command_url("https://conv.example.org/app", "list_events").unwrap(),
            "https://conv.example.org/app/api/commands/list_events"
        );
        assert_eq!(
            command_url("https://conv.example.org/", "get_venue2").unwrap(),
            "https://conv.example.org/api/commands/get_venue2"
        );
        for bad in ["", "../login", "list events", "List", "a/b", "a?b"] {
            let error = command_url("https://x.org", bad).unwrap_err();
            assert_eq!(error.code, "invalid_params", "{bad}");
            assert_eq!(error.status, 0);
        }
    }

    #[test]
    fn request_body_defaults_to_an_empty_object() {
        assert_eq!(request_body(None), json!({}));
        assert_eq!(request_body(Some(Value::Null)), json!({}));
        assert_eq!(request_body(Some(json!({ "a": 1 }))), json!({ "a": 1 }));
    }

    #[test]
    fn success_bodies_are_returned_as_is() {
        assert_eq!(
            map_response(200, br#"{"items":[1],"total":1}"#).unwrap(),
            json!({ "items": [1], "total": 1 })
        );
        assert_eq!(map_response(200, b"null").unwrap(), Value::Null);
        assert_eq!(map_response(204, b"").unwrap(), Value::Null);
        assert_eq!(
            map_response(200, b"<html>").unwrap_err(),
            RemoteError::internal(200)
        );
    }

    #[test]
    fn error_bodies_become_remote_errors_with_the_status() {
        let body = json!({ "error": {
            "code": "validation_failed",
            "message": "errors.validation_failed",
            "violations": [{ "field": "name", "message": "validators.name_blank" }]
        }});
        let error = map_response(422, body.to_string().as_bytes()).unwrap_err();
        assert_eq!(
            serde_json::to_value(&error).unwrap(),
            json!({
                "code": "validation_failed",
                "message": "errors.validation_failed",
                "violations": [{ "field": "name", "message": "validators.name_blank" }],
                "status": 422
            })
        );

        let body = json!({ "error": {
            "code": "conflict", "message": "errors.delete_has_dependents",
            "blocking": [{ "kind": "floors", "count": 2 }]
        }});
        let error = error_from_response(409, body.to_string().as_bytes());
        assert_eq!(
            error.blocking,
            Some(Box::new(json!([{ "kind": "floors", "count": 2 }])))
        );
        assert_eq!(error.violations, None);

        let error = error_from_response(401, br#"{"error":{"code":"unauthenticated"}}"#);
        assert_eq!(
            error,
            RemoteError::new("unauthenticated", "errors.unauthenticated", 401)
        );
        assert_eq!(
            serde_json::to_value(RemoteError::new("forbidden", "errors.forbidden", 403)).unwrap(),
            json!({ "code": "forbidden", "message": "errors.forbidden", "status": 403 })
        );
    }

    #[test]
    fn unreadable_error_bodies_are_internal_errors() {
        for body in [
            &b""[..],
            b"Bad gateway",
            b"{}",
            br#"{"error":"nope"}"#,
            br#"{"error":{"message":"x"}}"#,
        ] {
            assert_eq!(error_from_response(502, body), RemoteError::internal(502));
        }
    }

    #[test]
    fn payload_too_large_ignores_the_body() {
        let error = error_from_response(413, b"<html>Request Entity Too Large</html>");
        assert_eq!(
            serde_json::to_value(error).unwrap(),
            json!({ "code": "payload_too_large", "message": "errors.payload_too_large", "status": 413 })
        );
    }

    #[test]
    fn local_errors_have_status_zero() {
        assert_eq!(
            serde_json::to_value(RemoteError::network()).unwrap(),
            json!({ "code": "network", "message": "errors.network", "status": 0 })
        );
        let error = RemoteError::from(AppError::validation(vec![crate::error::Violation::new(
            "url",
            "validators.url_blank",
        )]));
        assert_eq!(error.status, 0);
        assert_eq!(error.code, "validation_failed");
        assert_eq!(
            error.violations,
            Some(Box::new(
                json!([{ "field": "url", "message": "validators.url_blank" }])
            ))
        );
        assert_eq!(
            RemoteError::from(AppError::internal()),
            RemoteError::internal(0)
        );
    }
}
