use serde_json::Value;

use crate::db::Db;
use crate::entities::time_slots::{self, TimeSlot, TimeSlotInput};
use crate::error::AppResult;
use crate::permissions::Permission;

/// `update_time_slot(timeSlotId, payload)` → `TimeSlot`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_time_slot(db: Db<'_>, time_slot_id: String, payload: Value) -> AppResult<TimeSlot> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let slot = time_slots::find_granted(&conn, &ctx, Permission::TimeSlotEdit, &time_slot_id)?;
    let input = TimeSlotInput::from_payload(&conn, &ctx, &payload, Some(&slot.id))?;
    time_slots::update(&conn, &ctx, &slot, input)
}
