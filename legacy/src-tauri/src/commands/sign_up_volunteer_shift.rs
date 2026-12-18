use crate::db::Db;
use crate::entities::volunteer_assignments::VolunteerAssignment;
use crate::entities::volunteer_public;
use crate::error::AppResult;

/// `sign_up_volunteer_shift(shiftId)` → `VolunteerAssignment`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn sign_up_volunteer_shift(db: Db<'_>, shift_id: String) -> AppResult<VolunteerAssignment> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    volunteer_public::sign_up(&conn, &ctx, &shift_id)
}
