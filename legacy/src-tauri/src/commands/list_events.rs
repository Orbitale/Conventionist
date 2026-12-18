use crate::db::Db;
use crate::entities::events::{self, Event};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;

/// `list_events(page, perPage, sort, direction, search)` → `Paginated<Event>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_events(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
) -> AppResult<Paginated<Event>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(&events::SORTS, page, per_page, sort, direction, search)?;
    let conn = db.lock()?;
    events::list(&conn, user, &list)
}
