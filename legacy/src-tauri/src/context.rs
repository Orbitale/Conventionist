//! Who runs a command, when, and for which target (port of `src/lib/backend/context.ts`).
//!
//! The [`Session`] lives in the managed [`crate::db::DbState`]: every command reads it with
//! `db.context()`, which gives the [`Ctx`] of this call. The app starts as the local administrator;
//! a future `login` command only has to replace the session user (`DbState::set_session`).

use chrono::{NaiveDateTime, Timelike};

use crate::entities::users::CurrentUser;
use crate::error::{AppError, AppResult};
use crate::permissions::is_admin;

/// Id of the built-in local administrator (same as the TS `LOCAL_USER`).
pub const LOCAL_USER_ID: &str = "00000000-0000-4000-8000-000000000001";

/// Target the commands run for (the TS `AppMode`). The Tauri app is always [`Mode::Tauri`]; the
/// other values let tests (unit and shared contract scenarios) reproduce the TS behaviour of a
/// web visitor, since a few rules depend on it (BR-036 / D-4: selectable activities).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Default)]
pub enum Mode {
    #[default]
    Tauri,
    Demo,
    Web,
}

impl Mode {
    /// `tauri` and `demo`: single local user, no login (`ctx.mode !== 'web'` in TS).
    pub fn is_local(self) -> bool {
        self != Mode::Web
    }
}

/// The session of the app: its user (`None` = anonymous), its target and its clock.
#[derive(Debug, Clone)]
pub struct Session {
    pub user: Option<CurrentUser>,
    pub mode: Mode,
    /// Fixed clock (tests); `None` = the local wall clock.
    pub clock: Option<NaiveDateTime>,
}

impl Default for Session {
    /// The Tauri app: the local administrator, the local clock.
    fn default() -> Self {
        Session {
            user: Some(local_user()),
            mode: Mode::Tauri,
            clock: None,
        }
    }
}

impl Session {
    /// The context of one command call.
    pub fn context(&self) -> Ctx {
        let now = self.clock.unwrap_or_else(|| {
            let now = chrono::Local::now().naive_local();
            now.with_nanosecond(0).unwrap_or(now)
        });
        Ctx {
            user: self.user.clone(),
            now,
            mode: self.mode,
        }
    }
}

/// Execution context of one command call.
#[derive(Debug, Clone)]
pub struct Ctx {
    /// `None` = anonymous visitor (only possible in tests: the app runs as the local admin).
    pub user: Option<CurrentUser>,
    /// Local wall-clock time of the call.
    pub now: NaiveDateTime,
    pub mode: Mode,
}

impl Ctx {
    /// Context in [`Mode::Tauri`] (tests).
    pub fn new(user: Option<CurrentUser>, now: NaiveDateTime) -> Self {
        Ctx {
            user,
            now,
            mode: Mode::Tauri,
        }
    }

    /// Same context in another mode (tests reproducing the web target).
    pub fn with_mode(mut self, mode: Mode) -> Self {
        self.mode = mode;
        self
    }

    /// The session that gives this context (tests: fixed clock).
    pub fn session(&self) -> Session {
        Session {
            user: self.user.clone(),
            mode: self.mode,
            clock: Some(self.now),
        }
    }

    /// Registry access `user`: an authenticated user, `unauthenticated` otherwise.
    pub fn user(&self) -> AppResult<&CurrentUser> {
        self.user.as_ref().ok_or_else(AppError::unauthenticated)
    }

    /// Registry access `admin`: `unauthenticated` without user, `forbidden` for non-admins.
    pub fn admin(&self) -> AppResult<&CurrentUser> {
        let user = self.user()?;
        if !is_admin(Some(user)) {
            return Err(AppError::forbidden());
        }
        Ok(user)
    }
}

pub fn local_user() -> CurrentUser {
    CurrentUser {
        id: LOCAL_USER_ID.to_string(),
        username: "local-admin".to_string(),
        email: "local-admin@conventionist.localhost".to_string(),
        roles: vec!["ROLE_USER".to_string(), "ROLE_ADMIN".to_string()],
        locale: "fr".to_string(),
        timezone: "Europe/Paris".to_string(),
        is_admin: true,
    }
}
