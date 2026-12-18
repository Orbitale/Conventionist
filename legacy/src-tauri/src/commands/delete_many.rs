use crate::db::Db;
use crate::entities::batch;
use crate::error::AppResult;
use crate::models::{DeletableEntity, DeleteManyResult};

/// `delete_many(entity, ids)` → `DeleteManyResult`
#[cfg_attr(feature = "app", tauri::command(async))]
pub fn delete_many(
    db: Db<'_>,
    entity: DeletableEntity,
    ids: Vec<String>,
) -> AppResult<DeleteManyResult> {
    let ctx = db.context();
    ctx.admin()?;
    let ids = batch::unique_ids(ids)?;
    let conn = db.lock()?;
    Ok(batch::delete_many(&conn, &ctx, entity, &ids))
}
