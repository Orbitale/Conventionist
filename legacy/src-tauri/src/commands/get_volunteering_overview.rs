use crate::db::Db;
use crate::entities::volunteering::{self, VolunteeringOverview};
use crate::error::AppResult;

/// `get_volunteering_overview(eventId)` → `VolunteeringOverview`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_volunteering_overview(db: Db<'_>, event_id: String) -> AppResult<VolunteeringOverview> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    volunteering::overview(&conn, &ctx, &event_id)
}
