use serde_json::Value;

use crate::db::Db;
use crate::entities::volunteer_teams::{self, VolunteerTeam, VolunteerTeamInput};
use crate::error::AppResult;

/// `create_volunteer_team(payload)` → `VolunteerTeam`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_volunteer_team(db: Db<'_>, payload: Value) -> AppResult<VolunteerTeam> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let input = VolunteerTeamInput::from_payload(&conn, &ctx, &payload, None)?;
    volunteer_teams::create(&conn, &ctx, input)
}
