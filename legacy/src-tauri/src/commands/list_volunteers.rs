use crate::db::Db;
use crate::entities::volunteers::{self, Volunteer};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;
use crate::validation::normalize_id;

/// `list_volunteers(page, perPage, sort, direction, search, eventId?, status?, teamId?)` →
/// `Paginated<Volunteer>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_volunteers(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
    event_id: Option<String>,
    status: Option<String>,
    team_id: Option<String>,
) -> AppResult<Paginated<Volunteer>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(&volunteers::SORTS, page, per_page, sort, direction, search)?;
    let status = volunteers::status_filter(status)?;
    let conn = db.lock()?;
    volunteers::list(
        &conn,
        user,
        &list,
        normalize_id(event_id),
        status,
        normalize_id(team_id),
    )
}
