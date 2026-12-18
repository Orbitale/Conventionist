use super::Instances;
use crate::error::AppResult;
use crate::instances::InstancesState;

/// `list_instances()` → `InstancesState`
#[tauri::command(async)]
pub fn list_instances(instances: Instances<'_>) -> AppResult<InstancesState> {
    Ok(instances.list())
}
