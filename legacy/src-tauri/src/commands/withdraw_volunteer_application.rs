use crate::db::Db;
use crate::entities::volunteer_public::{self, MyVolunteerApplication};
use crate::error::AppResult;

/// `withdraw_volunteer_application(volunteerId)` → `MyVolunteerApplication`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn withdraw_volunteer_application(
    db: Db<'_>,
    volunteer_id: String,
) -> AppResult<MyVolunteerApplication> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    volunteer_public::withdraw_application(&conn, &ctx, &volunteer_id)
}
