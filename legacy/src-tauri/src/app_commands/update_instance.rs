use serde_json::Value;

use super::Instances;
use crate::error::AppResult;
use crate::instances::Instance;

/// `update_instance(instanceId, payload: InstancePayload)` → `Instance`
#[tauri::command(async)]
pub fn update_instance(
    instances: Instances<'_>,
    instance_id: String,
    payload: Value,
) -> AppResult<Instance> {
    instances.update(&instance_id, &payload)
}
