use crate::db::Db;
use crate::entities::booths::{self, Booth};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;
use crate::validation::normalize_id;

/// `list_booths(page, perPage, sort, direction, search, roomId?, floorId?, venueId?)` →
/// `Paginated<Booth>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_booths(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
    room_id: Option<String>,
    floor_id: Option<String>,
    venue_id: Option<String>,
) -> AppResult<Paginated<Booth>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(&booths::SORTS, page, per_page, sort, direction, search)?;
    let conn = db.lock()?;
    booths::list(
        &conn,
        user,
        &list,
        normalize_id(room_id),
        normalize_id(floor_id),
        normalize_id(venue_id),
    )
}
