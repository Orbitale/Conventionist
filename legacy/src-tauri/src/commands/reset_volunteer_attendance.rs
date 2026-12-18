use crate::db::Db;
use crate::entities::volunteer_assignments::{self, VolunteerAssignment};
use crate::error::AppResult;

/// `reset_volunteer_attendance(assignmentId)` → `VolunteerAssignment`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn reset_volunteer_attendance(
    db: Db<'_>,
    assignment_id: String,
) -> AppResult<VolunteerAssignment> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let assignment = volunteer_assignments::find_managed(&conn, &ctx, &assignment_id)?;
    volunteer_assignments::reset_attendance(&conn, &ctx, &assignment)
}
