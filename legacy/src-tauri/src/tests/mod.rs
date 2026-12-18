//! Unit tests of the commands, run by name through the test dispatcher (`crate::dispatch`) on a
//! fresh in-memory database: happy paths, validation, not found, conflicts and permissions.

mod batch;
mod dispatch;
mod domains;
mod system;
mod venues;
mod volunteers;

pub(crate) mod support;
