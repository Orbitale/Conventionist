use crate::db::Db;
use crate::entities::time_slots;
use crate::error::AppResult;

/// `delete_time_slot(timeSlotId)` → `null`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_time_slot(db: Db<'_>, time_slot_id: String) -> AppResult<()> {
    let ctx = db.context();
    ctx.admin()?;
    let conn = db.lock()?;
    time_slots::delete(&conn, &ctx, &time_slot_id)
}
