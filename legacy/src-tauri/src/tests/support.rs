//! Test helpers (port of `src/lib/server/db/testing.ts`): fresh in-memory database per test,
//! the same users as the TS tests and contexts with a fixed clock.

use chrono::NaiveDateTime;
use serde::de::DeserializeOwned;
use serde_json::Value;

use crate::context::{local_user, Ctx, Mode};
use crate::db::{open_in_memory, DbState};
use crate::entities::users::CurrentUser;
use crate::error::{AppError, ErrorCode};

pub const FIXED_NOW: &str = "2026-01-15 10:30:00";

pub fn fixed_now() -> NaiveDateTime {
    NaiveDateTime::parse_from_str(FIXED_NOW, "%Y-%m-%d %H:%M:%S").unwrap()
}

fn user(id: &str, username: &str, admin: bool) -> CurrentUser {
    let mut roles = vec!["ROLE_USER".to_string()];
    if admin {
        roles.push("ROLE_ADMIN".to_string());
    }
    CurrentUser {
        id: id.to_string(),
        username: username.to_string(),
        email: format!("{username}@test.localhost"),
        roles,
        locale: "fr".into(),
        timezone: "Europe/Paris".into(),
        is_admin: admin,
    }
}

pub fn admin() -> CurrentUser {
    user("41f63479-09b0-41a6-b411-2ec5a5f98895", "admin", true)
}

/// `visitor` of the fixtures.
pub fn owner() -> CurrentUser {
    user("1042e551-2d75-4ff4-bdfa-4f3046041d36", "visitor", false)
}

/// `ash` of the fixtures.
pub fn other() -> CurrentUser {
    user("071cca41-faf6-4e7a-bc0f-a9d07d9bdb0e", "ash", false)
}

/// Context of a web user (like the TS `testContext`, whose default mode is `web`).
pub fn ctx(user: &CurrentUser) -> Ctx {
    Ctx::new(Some(user.clone()), fixed_now()).with_mode(Mode::Web)
}

/// Anonymous web visitor.
pub fn anonymous() -> Ctx {
    Ctx::new(None, fixed_now()).with_mode(Mode::Web)
}

pub fn local() -> Ctx {
    Ctx::new(Some(local_user()), fixed_now())
}

/// Migrated in-memory database with the local admin and `admin`, `owner`, `other` users.
pub fn test_db() -> DbState {
    let db = open_in_memory().unwrap();
    {
        let conn = db.lock().unwrap();
        for u in [admin(), owner(), other()] {
            let roles = if u.is_admin { "[\"ROLE_ADMIN\"]" } else { "[]" };
            conn.execute(
                "INSERT INTO users (id, username, email, roles, password, email_confirmed_at, created_at, updated_at)
                 VALUES (?1, ?2, ?3, ?4, '!', ?5, ?5, ?5)",
                rusqlite::params![u.id, u.username, u.email, roles, FIXED_NOW],
            )
            .unwrap();
        }
    }
    db
}

/// Runs a command by name through the test dispatcher (target filter and access gate included),
/// in a session with the user, mode and clock of `ctx`.
pub fn call(db: &DbState, ctx: &Ctx, command: &str, params: Value) -> Result<Value, AppError> {
    db.set_session(ctx.session());
    crate::dispatch::execute(db, command, &params)
}

/// Runs a command that must succeed and decodes its result.
pub fn ok<T: DeserializeOwned>(db: &DbState, ctx: &Ctx, command: &str, params: Value) -> T {
    let value = call(db, ctx, command, params)
        .unwrap_or_else(|e| panic!("{command} failed: {}", serde_json::to_string(&e).unwrap()));
    serde_json::from_value(value).unwrap_or_else(|e| panic!("{command}: bad result: {e}"))
}

/// Runs a command that must fail and returns its error.
pub fn err(db: &DbState, ctx: &Ctx, command: &str, params: Value) -> AppError {
    match call(db, ctx, command, params) {
        Ok(v) => panic!("{command} should fail, got {v}"),
        Err(e) => e,
    }
}

pub fn assert_code(error: &AppError, code: ErrorCode) {
    assert_eq!(error.code, code, "unexpected error {error:?}");
}

/// Raw SQL in tests.
pub fn exec(db: &DbState, sql: &str) {
    db.lock().unwrap().execute_batch(sql).unwrap();
}

pub fn count(db: &DbState, sql: &str) -> i64 {
    db.lock().unwrap().query_row(sql, [], |r| r.get(0)).unwrap()
}
