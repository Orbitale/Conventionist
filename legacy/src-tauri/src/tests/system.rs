use crate::context::LOCAL_USER_ID;
use crate::entities::users::CurrentUser;
use crate::error::ErrorCode;
use crate::tests::support::*;
use serde_json::{json, Value};

#[test]
fn current_user_is_the_context_user() {
    let db = test_db();
    let user: CurrentUser = ok(&db, &local(), "current_user", json!({}));
    assert_eq!(user.id, LOCAL_USER_ID);
    assert!(user.is_admin);
    assert_eq!(
        call(&db, &anonymous(), "current_user", Value::Null).unwrap(),
        Value::Null
    );
}

#[test]
fn reset_demo_data_loads_the_fixtures_and_is_admin_only() {
    let db = test_db();
    // Access gate, checked in a local mode (in `Mode::Web` the command does not exist).
    let demo_mode = |c: crate::context::Ctx| c.with_mode(crate::context::Mode::Demo);
    assert_code(
        &err(&db, &demo_mode(ctx(&owner())), "reset_demo_data", json!({})),
        ErrorCode::Forbidden,
    );
    assert_code(
        &err(&db, &demo_mode(anonymous()), "reset_demo_data", json!({})),
        ErrorCode::Unauthenticated,
    );
    // The test users have the fixture ids: they are replaced, the local user is kept.
    assert_eq!(
        call(&db, &local(), "reset_demo_data", json!({})).unwrap(),
        Value::Null
    );
    assert_eq!(count(&db, "SELECT COUNT(*) FROM venues"), 2);
    assert_eq!(count(&db, "SELECT COUNT(*) FROM users"), 5);
    assert_eq!(
        call(&db, &local(), "reset_demo_data", json!({})).unwrap(),
        Value::Null
    );
    assert_eq!(count(&db, "SELECT COUNT(*) FROM venues"), 2);
}

#[test]
fn unknown_and_web_only_commands() {
    let db = test_db();
    let error = err(&db, &local(), "login", json!({}));
    assert_code(&error, ErrorCode::UnknownCommand);
    assert_eq!(error.message, "Command login not found");
    assert_code(
        &err(&db, &local(), "list_venues", json!([])),
        ErrorCode::InvalidParams,
    );
}

/// F-02 / R-2: `reset_demo_data` only exists in the local targets, like the TS registry
/// `targets: LOCAL_TARGETS`; in `Mode::Web` it is unknown, even for an admin.
#[test]
fn reset_demo_data_is_local_only() {
    let db = test_db();
    let error = err(&db, &ctx(&admin()), "reset_demo_data", json!({}));
    assert_code(&error, ErrorCode::UnknownCommand);
    assert_eq!(error.message, "Command reset_demo_data not found");
    assert_eq!(count(&db, "SELECT COUNT(*) FROM events"), 0);
    // Unknown before the access gate: anonymous web visitors get the same answer.
    assert_code(
        &err(&db, &anonymous(), "reset_demo_data", json!({})),
        ErrorCode::UnknownCommand,
    );
    assert!(call(&db, &local(), "reset_demo_data", json!({})).is_ok());
}
