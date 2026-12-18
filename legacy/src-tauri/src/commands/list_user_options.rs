use crate::db::Db;
use crate::entities::users;
use crate::error::AppResult;
use crate::models::Ref;

/// `list_user_options(search?)` → `Ref[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_user_options(db: Db<'_>, search: Option<String>) -> AppResult<Vec<Ref>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    users::options(&conn, user, search.as_deref().unwrap_or(""))
}
