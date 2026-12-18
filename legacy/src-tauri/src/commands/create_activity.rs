use serde_json::Value;

use crate::db::Db;
use crate::entities::activities::{self, Activity, ActivityInput};
use crate::error::AppResult;
use crate::permissions::{deny_unless_granted, Permission};

/// `create_activity(payload)` → `Activity`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_activity(db: Db<'_>, payload: Value) -> AppResult<Activity> {
    let ctx = db.context();
    let user = ctx.user()?;
    deny_unless_granted(&ctx, Permission::ActivityCreate, None)?;
    let conn = db.lock()?;
    let input = ActivityInput::from_payload(&conn, user, &payload)?;
    activities::create(&conn, &ctx, input)
}
