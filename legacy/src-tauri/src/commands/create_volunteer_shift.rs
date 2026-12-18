use serde_json::Value;

use crate::db::Db;
use crate::entities::volunteer_shifts::{self, VolunteerShift, VolunteerShiftInput};
use crate::error::AppResult;

/// `create_volunteer_shift(payload)` → `VolunteerShift`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_volunteer_shift(db: Db<'_>, payload: Value) -> AppResult<VolunteerShift> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let input = VolunteerShiftInput::from_payload(&conn, &ctx, &payload, None)?;
    volunteer_shifts::create(&conn, &ctx, input)
}
