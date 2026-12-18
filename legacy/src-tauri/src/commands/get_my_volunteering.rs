use crate::db::Db;
use crate::entities::volunteer_public::{self, MyVolunteering};
use crate::error::AppResult;

/// `get_my_volunteering(slug)` → `MyVolunteering`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_my_volunteering(db: Db<'_>, slug: String) -> AppResult<MyVolunteering> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    volunteer_public::my_volunteering(&conn, &ctx, &slug)
}
