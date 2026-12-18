use crate::db::Db;
use crate::entities::public::{self, PublicTimeSlotPage};
use crate::error::AppResult;

/// `get_public_time_slot(timeSlotId)` → `PublicTimeSlotPage`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_public_time_slot(db: Db<'_>, time_slot_id: String) -> AppResult<PublicTimeSlotPage> {
    let ctx = db.context();
    let conn = db.lock()?;
    public::time_slot_page(&conn, &ctx, &time_slot_id)
}
