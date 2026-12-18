use serde_json::Value;

use crate::db::Db;
use crate::entities::venues::{self, Venue, VenueInput};
use crate::error::AppResult;
use crate::models::LayoutSaveResult;

/// `update_venue(venueId, payload)` → `LayoutSaveResult<Venue>`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn update_venue(
    db: Db<'_>,
    venue_id: String,
    payload: Value,
) -> AppResult<LayoutSaveResult<Venue>> {
    let ctx = db.context();
    let user = ctx.user()?;
    let conn = db.lock()?;
    let venue = venues::find_editable(&conn, &ctx, &venue_id)?;
    let input = VenueInput::from_payload(&conn, user, &payload)?;
    venues::update(&conn, &ctx, &venue, input)
}
