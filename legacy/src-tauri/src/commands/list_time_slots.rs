use crate::db::Db;
use crate::entities::time_slots::{self, TimeSlot};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;
use crate::validation::normalize_id;

/// `list_time_slots(page, perPage, sort, direction, search, eventId?, boothId?)` →
/// `Paginated<TimeSlot>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_time_slots(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
    event_id: Option<String>,
    booth_id: Option<String>,
) -> AppResult<Paginated<TimeSlot>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(&time_slots::SORTS, page, per_page, sort, direction, search)?;
    let conn = db.lock()?;
    time_slots::list(
        &conn,
        user,
        &list,
        normalize_id(event_id),
        normalize_id(booth_id),
    )
}
