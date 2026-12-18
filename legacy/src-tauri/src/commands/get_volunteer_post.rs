use crate::db::Db;
use crate::entities::volunteer_posts::{self, VolunteerPost};
use crate::error::AppResult;

/// `get_volunteer_post(postId)` → `VolunteerPost`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_volunteer_post(db: Db<'_>, post_id: String) -> AppResult<VolunteerPost> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    volunteer_posts::find_visible(&conn, &ctx, &post_id)
}
