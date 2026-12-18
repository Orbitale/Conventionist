use serde_json::Value;

use crate::db::Db;
use crate::entities::volunteer_teams::{self, VolunteerTeam, VolunteerTeamInput};
use crate::error::AppResult;

/// `update_volunteer_team(teamId, payload)` → `VolunteerTeam`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_volunteer_team(
    db: Db<'_>,
    team_id: String,
    payload: Value,
) -> AppResult<VolunteerTeam> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let team = volunteer_teams::find_managed(&conn, &ctx, &team_id)?;
    let input = VolunteerTeamInput::from_payload(&conn, &ctx, &payload, Some(&team))?;
    volunteer_teams::update(&conn, &ctx, &team, input)
}
