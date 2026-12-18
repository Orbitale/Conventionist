use serde_json::Value;

use super::Instances;
use crate::error::AppResult;
use crate::instances::Instance;

/// `add_instance(payload: InstancePayload)` → `Instance`
#[tauri::command(async)]
pub fn add_instance(instances: Instances<'_>, payload: Value) -> AppResult<Instance> {
    instances.add(&payload, &chrono::Local::now().naive_local())
}
