use crate::db::Db;
use crate::entities::activities;
use crate::error::AppResult;
use crate::models::Ref;

/// `list_activity_options()` → `Ref[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_activity_options(db: Db<'_>) -> AppResult<Vec<Ref>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    activities::options(&conn, user)
}
