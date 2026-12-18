//! One module per entity: its serialisable type(s), its row mapping, and plain functions over a
//! `&Connection` running readable raw SQL, with the domain rules that need the database
//! (permissions checked on a loaded row, dependents blocking a delete, nested layout, scheduling
//! conflicts, public submissions). `dashboard`, `calendar` and `public` are the read models of
//! those pages; `batch` is the batch delete. `volunteer_*`, `volunteers` and `volunteering` are
//! the volunteer module (docs/VOLUNTEERS.md), `volunteer_common` its shared rules. The commands
//! (`crate::commands`) only validate their arguments, call these functions and return the result.

pub mod activities;
pub mod attendees;
pub mod batch;
pub mod booths;
pub mod calendar;
pub mod dashboard;
pub mod events;
pub mod floors;
pub mod layout;
pub mod public;
pub mod rooms;
pub mod scheduled_activities;
pub mod time_slots;
pub mod users;
pub mod venues;
pub mod volunteer_assignments;
pub mod volunteer_common;
pub mod volunteer_posts;
pub mod volunteer_public;
pub mod volunteer_shifts;
pub mod volunteer_teams;
pub mod volunteering;
pub mod volunteers;
