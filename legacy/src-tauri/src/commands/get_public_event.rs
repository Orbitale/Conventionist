use crate::db::Db;
use crate::entities::public::{self, PublicEventView};
use crate::error::AppResult;

/// `get_public_event(slug)` → `PublicEventView`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_public_event(db: Db<'_>, slug: String) -> AppResult<PublicEventView> {
    let ctx = db.context();
    let conn = db.lock()?;
    public::event_view(&conn, &ctx, &slug)
}
