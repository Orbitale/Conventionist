//! `remote_call(command, params)`: runs a command of the shared contract on the active remote
//! instance (`docs/INSTANCES.md` §3). The token of the instance is added here and stored from the
//! responses: the JavaScript side never sees it.

use std::time::Duration;

use serde_json::Value;

use super::Instances;
use crate::remote::{self, RemoteError};

/// The HTTP client of the remote instances (managed state, one connection pool).
pub struct RemoteClient(reqwest::Client);

impl RemoteClient {
    /// 30 s timeout; no redirects (the token is only sent to the URL of its instance, and a
    /// redirected POST would not be the same call).
    pub fn new() -> Result<Self, String> {
        reqwest::Client::builder()
            .timeout(Duration::from_secs(remote::TIMEOUT_SECONDS))
            .redirect(reqwest::redirect::Policy::none())
            .build()
            .map(RemoteClient)
            .map_err(|e| format!("Failed to create the HTTP client: {e}"))
    }
}

/// `remote_call(command, params)` → the JSON of the server, or `{ code, message, violations?,
/// blocking?, status }`.
#[tauri::command]
pub async fn remote_call(
    instances: Instances<'_>,
    client: tauri::State<'_, RemoteClient>,
    command: String,
    params: Option<Value>,
) -> Result<Value, RemoteError> {
    let target = instances
        .remote_target()
        .ok_or_else(RemoteError::not_remote)?;
    let url = remote::command_url(&target.url, &command)?;
    let mut request = client
        .0
        .post(url)
        .header(reqwest::header::ACCEPT, "application/json")
        .header(remote::CLIENT_HEADER, remote::CLIENT_HEADER_VALUE)
        .json(&remote::request_body(params));
    if let Some(token) = &target.token {
        request = request.bearer_auth(token);
    }
    let response = request.send().await.map_err(|e| {
        eprintln!("[conventionist] remote_call {command}: {e}");
        RemoteError::network()
    })?;
    let status = response.status().as_u16();
    let session = response
        .headers()
        .get(remote::SESSION_HEADER)
        .and_then(|value| value.to_str().ok())
        .map(str::to_string);
    instances.apply_session_response(&target, status, session.as_deref())?;
    let body = response.bytes().await.map_err(|e| {
        eprintln!("[conventionist] remote_call {command}: {e}");
        RemoteError::network()
    })?;
    remote::map_response(status, &body)
}
