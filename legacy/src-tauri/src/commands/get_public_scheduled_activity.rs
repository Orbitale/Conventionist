use crate::db::Db;
use crate::entities::public::{self, PublicScheduledActivityPage};
use crate::error::AppResult;

/// `get_public_scheduled_activity(scheduledActivityId)` → `PublicScheduledActivityPage`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_public_scheduled_activity(
    db: Db<'_>,
    scheduled_activity_id: String,
) -> AppResult<PublicScheduledActivityPage> {
    let ctx = db.context();
    let conn = db.lock()?;
    public::scheduled_activity_page(&conn, &ctx, &scheduled_activity_id)
}
