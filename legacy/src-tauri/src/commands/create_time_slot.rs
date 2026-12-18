use serde_json::Value;

use crate::db::Db;
use crate::entities::time_slots::{self, TimeSlot, TimeSlotInput};
use crate::error::AppResult;

/// `create_time_slot(payload)` → `TimeSlot`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_time_slot(db: Db<'_>, payload: Value) -> AppResult<TimeSlot> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let input = TimeSlotInput::from_payload(&conn, &ctx, &payload, None)?;
    time_slots::create(&conn, &ctx, input)
}
