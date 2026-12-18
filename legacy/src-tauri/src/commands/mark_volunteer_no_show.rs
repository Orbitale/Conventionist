use crate::db::Db;
use crate::entities::volunteer_assignments::{self, VolunteerAssignment};
use crate::error::AppResult;

/// `mark_volunteer_no_show(assignmentId)` → `VolunteerAssignment`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn mark_volunteer_no_show(db: Db<'_>, assignment_id: String) -> AppResult<VolunteerAssignment> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let assignment = volunteer_assignments::find_managed(&conn, &ctx, &assignment_id)?;
    volunteer_assignments::mark_no_show(&conn, &ctx, &assignment)
}
