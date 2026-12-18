use crate::db::Db;
use crate::entities::attendees::{self, Attendee};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;
use crate::validation::normalize_id;

/// `list_attendees(page, perPage, sort, direction, search, scheduledActivityId?)` →
/// `Paginated<Attendee>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_attendees(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
    scheduled_activity_id: Option<String>,
) -> AppResult<Paginated<Attendee>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(&attendees::SORTS, page, per_page, sort, direction, search)?;
    let conn = db.lock()?;
    attendees::list(&conn, user, &list, normalize_id(scheduled_activity_id))
}
