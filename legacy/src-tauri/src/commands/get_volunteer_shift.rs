use crate::db::Db;
use crate::entities::volunteer_shifts::{self, VolunteerShift};
use crate::error::AppResult;

/// `get_volunteer_shift(shiftId)` → `VolunteerShift`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_volunteer_shift(db: Db<'_>, shift_id: String) -> AppResult<VolunteerShift> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    volunteer_shifts::find_visible(&conn, &ctx, &shift_id)
}
