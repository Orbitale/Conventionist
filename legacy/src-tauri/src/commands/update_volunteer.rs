use serde_json::Value;

use crate::db::Db;
use crate::entities::volunteers::{self, Volunteer, VolunteerInput};
use crate::error::AppResult;

/// `update_volunteer(volunteerId, payload)` → `Volunteer`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_volunteer(db: Db<'_>, volunteer_id: String, payload: Value) -> AppResult<Volunteer> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let volunteer = volunteers::find_managed(&conn, &ctx, &volunteer_id)?;
    let input = VolunteerInput::from_payload(&conn, &ctx, &payload, Some(&volunteer))?;
    volunteers::update(&conn, &ctx, &volunteer, input)
}
