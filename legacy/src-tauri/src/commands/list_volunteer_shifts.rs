use crate::db::Db;
use crate::entities::volunteer_shifts::{self, VolunteerShift};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;
use crate::validation::normalize_id;

/// `list_volunteer_shifts(page, perPage, sort, direction, search, eventId?, teamId?, postId?)` →
/// `Paginated<VolunteerShift>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_volunteer_shifts(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
    event_id: Option<String>,
    team_id: Option<String>,
    post_id: Option<String>,
) -> AppResult<Paginated<VolunteerShift>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(
        &volunteer_shifts::SORTS,
        page,
        per_page,
        sort,
        direction,
        search,
    )?;
    let conn = db.lock()?;
    volunteer_shifts::list(
        &conn,
        user,
        &list,
        normalize_id(event_id),
        normalize_id(team_id),
        normalize_id(post_id),
    )
}
