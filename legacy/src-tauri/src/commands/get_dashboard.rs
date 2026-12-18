use crate::db::Db;
use crate::entities::dashboard::{self, DashboardData};
use crate::error::AppResult;

/// `get_dashboard()` → `DashboardData`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn get_dashboard(db: Db<'_>) -> AppResult<DashboardData> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    dashboard::get(&conn, &ctx, user)
}
