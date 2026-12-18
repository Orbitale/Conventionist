use crate::db::Db;
use crate::entities::users::CurrentUser;
use crate::error::AppResult;

/// `current_user()` → `CurrentUser | null`: the session user (the local administrator in the
/// app, `None` for an anonymous session).
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn current_user(db: Db<'_>) -> AppResult<Option<CurrentUser>> {
    Ok(db.context().user)
}
