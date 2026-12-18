use crate::db::Db;
use crate::entities::activities::{self, Activity};
use crate::error::AppResult;
use crate::list::ListQuery;
use crate::models::Paginated;

/// `list_activities(page, perPage, sort, direction, search)` → `Paginated<Activity>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn list_activities(
    db: Db<'_>,
    page: Option<i64>,
    per_page: Option<i64>,
    sort: Option<String>,
    direction: Option<String>,
    search: Option<String>,
) -> AppResult<Paginated<Activity>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let list = ListQuery::new(&activities::SORTS, page, per_page, sort, direction, search)?;
    let conn = db.lock()?;
    activities::list(&conn, user, &list)
}
