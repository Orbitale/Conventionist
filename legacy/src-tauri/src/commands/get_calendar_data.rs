use crate::db::Db;
use crate::entities::calendar::{self, CalendarData, StatesFilter};
use crate::error::AppResult;

/// `get_calendar_data(eventId, states?)` → `CalendarData`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_calendar_data(
    db: Db<'_>,
    event_id: String,
    states: Option<StatesFilter>,
) -> AppResult<CalendarData> {
    let ctx = db.context();
    let user = ctx.user()?;
    let states = StatesFilter::states(states.as_ref())?;
    let conn = db.lock()?;
    calendar::get(&conn, &ctx, user, &event_id, states)
}
