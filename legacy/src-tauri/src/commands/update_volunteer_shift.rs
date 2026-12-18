use serde_json::Value;

use crate::db::Db;
use crate::entities::volunteer_shifts::{self, VolunteerShift, VolunteerShiftInput};
use crate::error::AppResult;

/// `update_volunteer_shift(shiftId, payload)` → `VolunteerShift`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_volunteer_shift(
    db: Db<'_>,
    shift_id: String,
    payload: Value,
) -> AppResult<VolunteerShift> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let shift = volunteer_shifts::find_managed(&conn, &ctx, &shift_id)?;
    let input = VolunteerShiftInput::from_payload(&conn, &ctx, &payload, Some(&shift))?;
    volunteer_shifts::update(&conn, &ctx, &shift, input)
}
