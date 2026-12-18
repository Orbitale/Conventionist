use crate::db::Db;
use crate::entities::volunteer_assignments;
use crate::error::AppResult;

/// `unassign_volunteer(assignmentId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn unassign_volunteer(db: Db<'_>, assignment_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let assignment = volunteer_assignments::find_managed(&conn, &ctx, &assignment_id)?;
    volunteer_assignments::remove(&conn, &ctx, &assignment)
}
