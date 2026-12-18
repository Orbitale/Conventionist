use crate::db::Db;
use crate::entities::volunteers;
use crate::error::AppResult;

/// `delete_volunteer(volunteerId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_volunteer(db: Db<'_>, volunteer_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let volunteer = volunteers::find_managed(&conn, &ctx, &volunteer_id)?;
    volunteers::delete(&conn, &ctx, &volunteer)
}
