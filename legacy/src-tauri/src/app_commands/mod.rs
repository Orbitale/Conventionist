//! The app's own Tauri commands (`docs/INSTANCES.md` §2–§3): the registry of Conventionist
//! instances and `remote_call`. They are NOT part of the shared command contract
//! (`docs/COMMANDS.md`, the TS registry, `crate::commands`, `crate::dispatch`): they only exist in
//! the Tauri app and never go through a remote instance. Thin wrappers over `crate::instances` and
//! `crate::remote`, which hold the logic and its tests.

pub mod add_instance;
pub mod list_instances;
pub mod remote_call;
pub mod remove_instance;
pub mod select_instance;
pub mod update_instance;

/// Managed state of the instance commands.
pub type Instances<'a> = tauri::State<'a, crate::instances::InstanceStore>;
