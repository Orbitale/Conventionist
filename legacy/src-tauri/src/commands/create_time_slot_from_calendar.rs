use crate::db::Db;
use crate::entities::time_slots::{self, TimeSlot, TimeSlotInput};
use crate::error::AppResult;

/// `create_time_slot_from_calendar(eventId, boothId, startsAt, endsAt)` → `TimeSlot`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_time_slot_from_calendar(
    db: Db<'_>,
    event_id: String,
    booth_id: String,
    starts_at: Option<String>,
    ends_at: Option<String>,
) -> AppResult<TimeSlot> {
    let ctx = db.context();
    ctx.user()?;
    let conn = db.lock()?;
    let input = TimeSlotInput::from_calendar(
        &conn,
        &ctx,
        &event_id,
        &booth_id,
        starts_at.as_deref(),
        ends_at.as_deref(),
    )?;
    time_slots::create(&conn, &ctx, input)
}
