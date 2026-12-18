use crate::db::Db;
use crate::entities::volunteer_teams::{self, VolunteerTeam};
use crate::error::AppResult;

/// `get_volunteer_team(teamId)` → `VolunteerTeam`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_volunteer_team(db: Db<'_>, team_id: String) -> AppResult<VolunteerTeam> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    volunteer_teams::find_visible(&conn, &ctx, &team_id)
}
