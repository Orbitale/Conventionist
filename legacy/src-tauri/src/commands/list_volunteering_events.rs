use crate::db::Db;
use crate::entities::volunteering;
use crate::error::AppResult;
use crate::models::Ref;

/// `list_volunteering_events()` → `Ref[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_volunteering_events(db: Db<'_>) -> AppResult<Vec<Ref>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    volunteering::events(&conn, user)
}
