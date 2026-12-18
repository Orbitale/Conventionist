use serde_json::Value;

use crate::db::Db;
use crate::entities::volunteer_public::{self, MyVolunteerApplication};
use crate::error::AppResult;

/// `register_volunteer(eventId, payload, locale?)` → `MyVolunteerApplication`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn register_volunteer(
    db: Db<'_>,
    event_id: String,
    payload: Value,
    locale: Option<String>,
) -> AppResult<MyVolunteerApplication> {
    let ctx = db.context();
    let conn = db.lock()?;
    volunteer_public::register(&conn, &ctx, &event_id, &payload, locale.as_deref())
}
