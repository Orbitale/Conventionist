use crate::args::check_one_of;
use crate::db::Db;
use crate::entities::volunteer_common::STATUSES;
use crate::entities::volunteers::{self, Volunteer};
use crate::error::AppResult;

/// `set_volunteer_status(volunteerId, status)` → `Volunteer`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn set_volunteer_status(
    db: Db<'_>,
    volunteer_id: String,
    status: String,
) -> AppResult<Volunteer> {
    let ctx = db.context();
    ctx.user()?;
    check_one_of("status", &status, &STATUSES)?;
    let conn = db.lock()?;
    let volunteer = volunteers::find_managed(&conn, &ctx, &volunteer_id)?;
    volunteers::set_status(&conn, &ctx, &volunteer, &status)
}
