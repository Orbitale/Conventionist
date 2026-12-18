use crate::error::ErrorCode;
use crate::tests::support::{self as t, assert_code, call, err, test_db};
use serde_json::json;

/// The command files declared in `commands/mod.rs`, read from the source so that this test also
/// runs without the `app` feature.
fn command_names() -> Vec<String> {
    include_str!("../commands/mod.rs")
        .lines()
        .filter_map(|line| line.strip_prefix("pub mod "))
        .map(|rest| rest.trim_end_matches(';').to_string())
        .collect()
}

/// Every command file defines its `#[tauri::command]`, is listed in `generate_handler!` and is
/// known to the dispatcher (and so covered by the contract scenarios).
#[test]
fn every_command_is_registered_and_dispatched() {
    let names = command_names();
    assert_eq!(names.len(), 101);
    let lib = include_str!("../lib.rs");
    let start = lib.find("generate_handler![").unwrap() + "generate_handler![".len();
    let end = start + lib[start..].find(']').unwrap();
    let handlers: Vec<String> = lib[start..end]
        .lines()
        .filter(|line| !line.trim_start().starts_with("//"))
        .flat_map(|line| line.split(|c: char| c == ',' || c.is_whitespace()))
        .filter(|n| !n.is_empty())
        .map(str::to_string)
        .collect();
    // The app's own commands (instances) are registered too, but are not part of the contract.
    let (app_handlers, registered): (Vec<String>, Vec<String>) = handlers
        .into_iter()
        .partition(|n| n.starts_with("app_commands::"));
    let mut app_expected: Vec<String> = include_str!("../app_commands/mod.rs")
        .lines()
        .filter_map(|line| line.strip_prefix("pub mod "))
        .map(|rest| {
            let n = rest.trim_end_matches(';');
            format!("app_commands::{n}::{n}")
        })
        .collect();
    let mut app_sorted = app_handlers.clone();
    app_sorted.sort();
    app_expected.sort();
    assert_eq!(app_sorted, app_expected);
    assert!(app_expected
        .iter()
        .all(|n| !names.iter().any(|c| n.ends_with(&format!("::{c}")))));
    let mut expected: Vec<String> = names
        .iter()
        .map(|n| format!("commands::{n}::{n}"))
        .collect();
    let mut sorted = registered.clone();
    sorted.sort();
    expected.sort();
    assert_eq!(sorted, expected);
    let db = test_db();
    call(&db, &t::local(), "reset_demo_data", json!({})).unwrap();
    for name in &names {
        let path = format!("{}/src/commands/{name}.rs", env!("CARGO_MANIFEST_DIR"));
        let source = std::fs::read_to_string(&path).unwrap();
        assert!(
            source.contains(&format!(
                "#[cfg_attr(feature = \"app\", tauri::command(async))]\npub fn {name}(\n    db: Db<'_>"
            )) || source.contains(&format!(
                "#[cfg_attr(feature = \"app\", tauri::command(async))]\npub fn {name}(db: Db<'_>"
            )),
            "{path} does not define the command {name}"
        );
        if let Err(error) = call(&db, &t::local(), name, json!({})) {
            assert_ne!(error.code, ErrorCode::UnknownCommand, "{name}");
            assert_ne!(error.code, ErrorCode::Internal, "{name}: {error:?}");
        }
    }
}

#[test]
fn web_only_and_unknown_commands() {
    let db = test_db();
    for name in ["login", "register", "list_users", "nope"] {
        let error = err(&db, &t::local(), name, json!({}));
        assert_code(&error, ErrorCode::UnknownCommand);
        assert_eq!(error.message, format!("Command {name} not found"));
    }
}

#[test]
fn the_gate_runs_before_the_parameters_are_read() {
    let db = test_db();
    // A non-object or wrongly typed parameter is not reported to someone who may not call.
    assert_code(
        &err(&db, &t::anonymous(), "get_venue", json!([])),
        ErrorCode::Unauthenticated,
    );
    assert_code(
        &err(
            &db,
            &t::ctx(&t::owner()),
            "delete_venue",
            json!({ "venueId": 1 }),
        ),
        ErrorCode::Forbidden,
    );
    let e = err(
        &db,
        &t::ctx(&t::admin()),
        "delete_venue",
        json!({ "venueId": 1 }),
    );
    assert_code(&e, ErrorCode::InvalidParams);
    assert_eq!(e.message, "Invalid argument `venueId`: expected a string");
    assert_code(
        &err(&db, &t::anonymous(), "current_user", json!([])),
        ErrorCode::InvalidParams,
    );
}

#[test]
fn list_parameters_keep_the_ts_messages() {
    let db = test_db();
    let c = t::ctx(&t::admin());
    for (params, message) in [
        (
            json!({ "page": "2" }),
            "Invalid argument `page`: expected an integer",
        ),
        (
            json!({ "perPage": null }),
            "Invalid argument `perPage`: expected an integer",
        ),
        (
            json!({ "search": 1 }),
            "Invalid argument `search`: expected a string",
        ),
        (
            json!({ "sort": 1 }),
            "Invalid argument `sort`: expected one of name, venue_name",
        ),
        (
            json!({ "direction": null }),
            "Invalid argument `direction`: expected one of asc, desc",
        ),
        (
            json!({ "venueId": 3 }),
            "Invalid argument `venueId`: expected a string or null",
        ),
    ] {
        let e = err(&db, &c, "list_floors", params);
        assert_code(&e, ErrorCode::InvalidParams);
        assert_eq!(e.message, message);
    }
    let e = err(&db, &c, "list_scheduled_activities", json!({ "state": 1 }));
    assert_eq!(
        e.message,
        "Invalid argument `state`: expected one of created, pending_review, rejected, accepted"
    );
    let e = err(&db, &c, "create_venue", json!({}));
    assert_eq!(e.message, "Invalid argument `payload`: expected an object");
    let e = err(&db, &c, "create_venue", json!({ "payload": { "name": 1 } }));
    assert_eq!(
        e.message,
        "Invalid argument `payload.name`: expected a string"
    );
}
