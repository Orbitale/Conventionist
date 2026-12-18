use crate::db::Db;
use crate::entities::public::{self, PublicEventSummary};
use crate::error::AppResult;

/// `list_public_events()` → `PublicEventSummary[]`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_public_events(db: Db<'_>) -> AppResult<Vec<PublicEventSummary>> {
    let ctx = db.context();
    let conn = db.lock()?;
    public::events(&conn, &ctx)
}
