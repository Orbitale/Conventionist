use serde_json::Value;

use crate::db::Db;
use crate::entities::volunteer_posts::{self, VolunteerPost, VolunteerPostInput};
use crate::error::AppResult;

/// `update_volunteer_post(postId, payload)` → `VolunteerPost`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_volunteer_post(
    db: Db<'_>,
    post_id: String,
    payload: Value,
) -> AppResult<VolunteerPost> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let post = volunteer_posts::find_managed(&conn, &ctx, &post_id)?;
    let input = VolunteerPostInput::from_payload(&conn, &ctx, &payload, Some(&post))?;
    volunteer_posts::update(&conn, &ctx, &post, input)
}
