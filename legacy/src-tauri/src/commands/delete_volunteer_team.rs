use crate::db::Db;
use crate::entities::volunteer_teams;
use crate::error::AppResult;

/// `delete_volunteer_team(teamId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_volunteer_team(db: Db<'_>, team_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let team = volunteer_teams::find_managed(&conn, &ctx, &team_id)?;
    volunteer_teams::delete(&conn, &team)
}
