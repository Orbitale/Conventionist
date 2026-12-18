use crate::db::Db;
use crate::entities::venues::{self, VenueListItem};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;

/// `list_venues(page, perPage, sort, direction, search)` → `Paginated<VenueListItem>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_venues(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
) -> AppResult<Paginated<VenueListItem>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(&venues::SORTS, page, per_page, sort, direction, search)?;
    let conn = db.lock()?;
    venues::list(&conn, user, &list)
}
