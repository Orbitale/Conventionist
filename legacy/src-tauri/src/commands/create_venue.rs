use serde_json::Value;

use crate::db::Db;
use crate::entities::venues::{self, Venue, VenueInput};
use crate::error::AppResult;
use crate::models::LayoutSaveResult;
use crate::permissions::{deny_unless_granted, Permission};

/// `create_venue(payload)` → `LayoutSaveResult<Venue>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn create_venue(db: Db<'_>, payload: Value) -> AppResult<LayoutSaveResult<Venue>> {
    let ctx = db.context();
    let user = ctx.user()?;
    deny_unless_granted(&ctx, Permission::VenueCreate, None)?;
    let conn = db.lock()?;
    let input = VenueInput::from_payload(&conn, user, &payload)?;
    venues::create(&conn, &ctx, user, input)
}
