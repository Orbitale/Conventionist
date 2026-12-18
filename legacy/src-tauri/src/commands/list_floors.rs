use crate::db::Db;
use crate::entities::floors::{self, Floor};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;
use crate::validation::normalize_id;

/// `list_floors(page, perPage, sort, direction, search, venueId?)` → `Paginated<Floor>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_floors(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
    venue_id: Option<String>,
) -> AppResult<Paginated<Floor>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(&floors::SORTS, page, per_page, sort, direction, search)?;
    let conn = db.lock()?;
    floors::list(&conn, user, &list, normalize_id(venue_id))
}
