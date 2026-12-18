use super::Instances;
use crate::db::Db;
use crate::error::AppResult;

/// `remove_instance(instanceId, deleteData)` → `null`
#[tauri::command(async)]
pub fn remove_instance(
    instances: Instances<'_>,
    db: Db<'_>,
    instance_id: String,
    delete_data: bool,
) -> AppResult<()> {
    instances.remove(&db, &instance_id, delete_data)
}
