use crate::db::Db;
use crate::entities::volunteer_assignments::{self, VolunteerAssignment};
use crate::error::AppResult;

/// `check_out_volunteer(assignmentId, at?)` → `VolunteerAssignment`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn check_out_volunteer(
    db: Db<'_>,
    assignment_id: String,
    at: Option<String>,
) -> AppResult<VolunteerAssignment> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let assignment = volunteer_assignments::find_managed(&conn, &ctx, &assignment_id)?;
    volunteer_assignments::check_out(&conn, &ctx, &assignment, at.as_deref())
}
