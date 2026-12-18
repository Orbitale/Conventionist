use crate::db::Db;
use crate::entities::volunteer_posts::{self, VolunteerPost};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;
use crate::validation::normalize_id;

/// `list_volunteer_posts(page, perPage, sort, direction, search, eventId?, teamId?)` →
/// `Paginated<VolunteerPost>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_volunteer_posts(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
    event_id: Option<String>,
    team_id: Option<String>,
) -> AppResult<Paginated<VolunteerPost>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(
        &volunteer_posts::SORTS,
        page,
        per_page,
        sort,
        direction,
        search,
    )?;
    let conn = db.lock()?;
    volunteer_posts::list(
        &conn,
        user,
        &list,
        normalize_id(event_id),
        normalize_id(team_id),
    )
}
