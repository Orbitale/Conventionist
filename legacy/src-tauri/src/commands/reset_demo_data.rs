use crate::db::Db;
use crate::error::AppResult;
use crate::fixtures::{demo_fixtures, reset_to_fixtures};

/// `reset_demo_data()` → `null`: replaces the data with `database/fixtures/demo.json` (local
/// targets only, F-02: the web target has no such command).
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn reset_demo_data(db: Db<'_>) -> AppResult<()> {
    let ctx = db.context();
    ctx.admin()?;
    let mut conn = db.lock()?;
    reset_to_fixtures(&mut conn, &demo_fixtures()?, &ctx.now)
}
