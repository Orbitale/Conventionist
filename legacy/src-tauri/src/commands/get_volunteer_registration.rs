use crate::db::Db;
use crate::entities::volunteer_public::{self, VolunteerRegistrationPage};
use crate::error::AppResult;

/// `get_volunteer_registration(slug)` → `VolunteerRegistrationPage`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_volunteer_registration(
    db: Db<'_>,
    slug: String,
) -> AppResult<VolunteerRegistrationPage> {
    let ctx = db.context();
    let conn = db.lock()?;
    volunteer_public::registration_page(&conn, &ctx, &slug)
}
