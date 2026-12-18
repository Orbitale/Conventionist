use crate::args::check_one_of;
use crate::db::Db;
use crate::entities::scheduled_activities::{self, ScheduledActivity, STATES};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;
use crate::validation::normalize_id;

/// `list_scheduled_activities(page, perPage, sort, direction, search, eventId?, timeSlotId?,
/// activityId?, state?)` → `Paginated<ScheduledActivity>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_scheduled_activities(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
    event_id: Option<String>,
    time_slot_id: Option<String>,
    activity_id: Option<String>,
    state: Option<String>,
) -> AppResult<Paginated<ScheduledActivity>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(
        &scheduled_activities::SORTS,
        page,
        per_page,
        sort,
        direction,
        search,
    )?;
    if let Some(state) = &state {
        check_one_of("state", state, &STATES)?;
    }
    let conn = db.lock()?;
    scheduled_activities::list(
        &conn,
        user,
        &list,
        normalize_id(event_id),
        normalize_id(time_slot_id),
        normalize_id(activity_id),
        state,
    )
}
