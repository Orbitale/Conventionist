use super::Instances;
use crate::db::Db;
use crate::error::AppResult;
use crate::instances::Instance;

/// `select_instance(instanceId)` → `Instance` (the front reloads the whole app afterwards).
#[tauri::command(async)]
pub fn select_instance(
    instances: Instances<'_>,
    db: Db<'_>,
    instance_id: String,
) -> AppResult<Instance> {
    instances.select(&db, &instance_id)
}
