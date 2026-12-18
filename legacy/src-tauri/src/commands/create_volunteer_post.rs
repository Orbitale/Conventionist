use serde_json::Value;

use crate::db::Db;
use crate::entities::volunteer_posts::{self, VolunteerPost, VolunteerPostInput};
use crate::error::AppResult;

/// `create_volunteer_post(payload)` → `VolunteerPost`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_volunteer_post(db: Db<'_>, payload: Value) -> AppResult<VolunteerPost> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let input = VolunteerPostInput::from_payload(&conn, &ctx, &payload, None)?;
    volunteer_posts::create(&conn, &ctx, input)
}
