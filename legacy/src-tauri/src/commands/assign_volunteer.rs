use crate::db::Db;
use crate::entities::volunteer_assignments::{self, VolunteerAssignment};
use crate::error::AppResult;

/// `assign_volunteer(shiftId, volunteerId, force?)` → `VolunteerAssignment`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn assign_volunteer(
    db: Db<'_>,
    shift_id: String,
    volunteer_id: String,
    force: Option<bool>,
) -> AppResult<VolunteerAssignment> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    volunteer_assignments::assign(
        &conn,
        &ctx,
        &shift_id,
        &volunteer_id,
        force.unwrap_or(false),
    )
}
