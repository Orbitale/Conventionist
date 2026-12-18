use crate::db::Db;
use crate::entities::volunteer_posts;
use crate::error::AppResult;

/// `delete_volunteer_post(postId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_volunteer_post(db: Db<'_>, post_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let post = volunteer_posts::find_managed(&conn, &ctx, &post_id)?;
    volunteer_posts::delete(&conn, &post)
}
