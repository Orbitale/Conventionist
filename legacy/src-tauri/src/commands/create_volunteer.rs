use serde_json::Value;

use crate::db::Db;
use crate::entities::volunteers::{self, Volunteer, VolunteerInput};
use crate::error::AppResult;

/// `create_volunteer(payload)` → `Volunteer`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_volunteer(db: Db<'_>, payload: Value) -> AppResult<Volunteer> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let input = VolunteerInput::from_payload(&conn, &ctx, &payload, None)?;
    volunteers::create(&conn, &ctx, input)
}
