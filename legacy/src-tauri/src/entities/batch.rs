//! Batch delete (ADM-023, SPEC D-5): port of `src/lib/backend/commands/batch.ts` (legacy EasyAdmin
//! `batchDelete`).

use rusqlite::Connection;

use crate::context::Ctx;
use crate::entities::{activities, booths, events, floors, rooms, time_slots, venues};
use crate::error::{AppError, AppResult, ErrorCode};
use crate::models::{DeletableEntity, DeleteManyRefusal, DeleteManyResult};

/// Most ids accepted by one `delete_many` call (the largest list page, `perPage` ≤ 100).
pub const MAX_IDS: usize = 100;

/// The ids without duplicates (order kept): 1 to 100 of them, else `invalid_params`.
pub fn unique_ids(ids: Vec<String>) -> AppResult<Vec<String>> {
    let mut unique: Vec<String> = Vec::new();
    for id in ids {
        if !unique.contains(&id) {
            unique.push(id);
        }
    }
    if unique.is_empty() || unique.len() > MAX_IDS {
        return Err(AppError::invalid_params(format!(
            "Invalid argument `ids`: expected 1 to {MAX_IDS} identifiers"
        )));
    }
    Ok(unique)
}

/// Deletes each id with the rules of the entity's single `delete_*` command (permission, children
/// blocking the deletion: OQ-016); a refused item does not stop the others.
pub fn delete_many(
    conn: &Connection,
    ctx: &Ctx,
    entity: DeletableEntity,
    ids: &[String],
) -> DeleteManyResult {
    let mut result = DeleteManyResult::default();
    for id in ids {
        let deleted = match entity {
            DeletableEntity::Venue => venues::delete(conn, ctx, id),
            DeletableEntity::Floor => floors::delete(conn, ctx, id),
            DeletableEntity::Room => rooms::delete(conn, ctx, id),
            DeletableEntity::Booth => booths::delete(conn, ctx, id),
            DeletableEntity::Event => events::delete(conn, ctx, id),
            DeletableEntity::TimeSlot => time_slots::delete(conn, ctx, id),
            DeletableEntity::Activity => activities::delete(conn, ctx, id),
        };
        match deleted {
            Ok(()) => result.deleted.push(id.clone()),
            Err(error) => {
                if error.code == ErrorCode::Internal {
                    eprintln!(
                        "[conventionist] delete_many: deleting {} {id} failed: {}",
                        entity.as_str(),
                        error.message
                    );
                }
                result.refused.push(DeleteManyRefusal {
                    id: id.clone(),
                    code: error.code.as_str().to_string(),
                    message: error.message,
                    blocking: error.blocking.unwrap_or_default(),
                });
            }
        }
    }
    result
}
