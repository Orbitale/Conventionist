//! SQLite connection and schema. The schema is the shared, append-only list of SQL migrations of
//! `database/migrations/*.sql` (embedded by `build.rs`), applied with `rusqlite_migration`,
//! which tracks the version in `PRAGMA user_version` exactly like the TS drivers do.

use rusqlite::{params, Connection};
use std::path::Path;
use std::sync::{Mutex, MutexGuard, PoisonError};

use crate::context::{Ctx, Session, LOCAL_USER_ID};
use crate::error::{AppError, AppResult};
use crate::sql::format_db_datetime;

include!(concat!(env!("OUT_DIR"), "/migrations.rs"));

pub const DB_FILE_NAME: &str = "conventionist.db";

/// The state managed by Tauri: the connection and the session the commands run as. The
/// connection (and its path) can be swapped when another local instance is selected
/// (`select_instance`, `docs/INSTANCES.md`).
pub struct DbState {
    pub conn: Mutex<Connection>,
    db_path: Mutex<String>,
    session: Mutex<Session>,
}

/// The database argument of every command: the managed state in the app, a plain reference
/// without the `app` feature (tests, contract scenarios), so that the same function is both.
#[cfg(feature = "app")]
pub type Db<'a> = tauri::State<'a, DbState>;
#[cfg(not(feature = "app"))]
pub type Db<'a> = &'a DbState;

impl DbState {
    fn new(conn: Connection, db_path: String) -> Self {
        DbState {
            conn: Mutex::new(conn),
            db_path: Mutex::new(db_path),
            session: Mutex::new(Session::default()),
        }
    }

    /// Path of the open database (`:memory:` in tests).
    pub fn db_path(&self) -> String {
        self.db_path
            .lock()
            .unwrap_or_else(PoisonError::into_inner)
            .clone()
    }

    /// Replaces the connection (the database of another local instance): the following commands
    /// use it, and the session is back to the local administrator.
    pub fn replace_connection(&self, conn: Connection, db_path: String) -> AppResult<()> {
        let mut guard = self.lock()?;
        *guard = conn;
        *self.db_path.lock().unwrap_or_else(PoisonError::into_inner) = db_path;
        drop(guard);
        self.set_session(Session::default());
        Ok(())
    }

    /// Locks the connection (once per command).
    pub fn lock(&self) -> AppResult<MutexGuard<'_, Connection>> {
        self.conn.lock().map_err(|e| {
            eprintln!("[conventionist] DB lock error: {e}");
            AppError::internal()
        })
    }

    /// Context of a command call: the session user and mode, the clock.
    pub fn context(&self) -> Ctx {
        self.session
            .lock()
            .unwrap_or_else(PoisonError::into_inner)
            .context()
    }

    /// Replaces the session (tests and contract scenarios; a future `login` command).
    pub fn set_session(&self, session: Session) {
        *self.session.lock().unwrap_or_else(PoisonError::into_inner) = session;
    }
}

pub fn migrations() -> rusqlite_migration::Migrations<'static> {
    rusqlite_migration::Migrations::new(
        MIGRATIONS
            .iter()
            .map(|(_, sql)| rusqlite_migration::M::up(sql))
            .collect(),
    )
}

fn prepare(conn: &mut Connection) -> Result<(), String> {
    conn.execute_batch("PRAGMA foreign_keys=ON;")
        .map_err(|e| format!("Failed to enable foreign keys: {e}"))?;
    crate::search::register(conn)
        .map_err(|e| format!("Failed to register the search functions: {e}"))?;
    migrations()
        .to_latest(conn)
        .map_err(|e| format!("Failed to apply migrations: {e}"))?;
    ensure_local_user(conn, &chrono::Local::now().naive_local())
        .map_err(|e| format!("Failed to create the local user: {e}"))?;
    Ok(())
}

/// The built-in local administrator (`LOCAL_USER` of `src/lib/backend/context.ts`): a real row of
/// `users` so that `submitted_by_id` / `registered_by_id` foreign keys stay valid. Its password is
/// not a valid hash: it can never log in on the web target.
pub fn ensure_local_user(conn: &Connection, now: &chrono::NaiveDateTime) -> rusqlite::Result<()> {
    let timestamp = format_db_datetime(now);
    conn.execute(
        "INSERT OR IGNORE INTO users
            (id, username, email, roles, password, email_confirmed_at, timezone, locale, created_at, updated_at)
         VALUES (?1, 'local-admin', 'local-admin@conventionist.localhost', '[\"ROLE_ADMIN\"]', '!', ?2,
                 'Europe/Paris', 'fr', ?2, ?2)",
        params![LOCAL_USER_ID, timestamp],
    )?;
    Ok(())
}

/// Path given to [`DbState`] for in-memory databases.
pub const IN_MEMORY_PATH: &str = ":memory:";

/// Fresh in-memory connection with the migrations applied and the local user.
pub fn open_in_memory_connection() -> Result<Connection, String> {
    let mut conn = Connection::open_in_memory()
        .map_err(|e| format!("Failed to open in-memory database: {e}"))?;
    prepare(&mut conn)?;
    Ok(conn)
}

/// Fresh in-memory database with the migrations applied and the local user (tests).
pub fn open_in_memory() -> Result<DbState, String> {
    Ok(DbState::new(
        open_in_memory_connection()?,
        IN_MEMORY_PATH.to_string(),
    ))
}

/// Opens (or creates, with its parent directory) a database file in WAL mode, applies the
/// migrations and inserts the local administrator.
pub fn open_connection(db_path: &Path) -> Result<Connection, String> {
    if let Some(parent) = db_path.parent().filter(|p| !p.as_os_str().is_empty()) {
        std::fs::create_dir_all(parent)
            .map_err(|e| format!("Failed to create {}: {e}", parent.display()))?;
    }
    let mut conn = Connection::open(db_path)
        .map_err(|e| format!("Failed to open database at {}: {e}", db_path.display()))?;
    conn.execute_batch("PRAGMA journal_mode=WAL;")
        .map_err(|e| format!("Failed to set WAL mode: {e}"))?;
    prepare(&mut conn)?;
    Ok(conn)
}

pub fn open_db(db_path: &Path) -> Result<DbState, String> {
    Ok(DbState::new(
        open_connection(db_path)?,
        db_path.to_string_lossy().into_owned(),
    ))
}

/// Startup of the app: loads (or creates) the instance registry of the platform's app config
/// directory, then opens (and migrates) the database of the active local instance — or of the
/// last local instance used when a remote one is active — in the app data directory (desktop and
/// mobile). See `docs/INSTANCES.md`.
#[cfg(feature = "app")]
pub fn init_db(
    app_handle: &tauri::AppHandle,
) -> Result<(DbState, crate::instances::InstanceStore), String> {
    use tauri::Manager;

    let path = app_handle.path();
    let data_dir = path
        .app_data_dir()
        .map_err(|e| format!("Failed to resolve app data dir: {e}"))?;
    let config_dir = path
        .app_config_dir()
        .map_err(|e| format!("Failed to resolve app config dir: {e}"))?;
    std::fs::create_dir_all(&data_dir)
        .map_err(|e| format!("Failed to create app data dir: {e}"))?;
    let store = crate::instances::InstanceStore::open(
        config_dir,
        data_dir,
        &chrono::Local::now().naive_local(),
    )
    .map_err(|e| format!("Failed to load the instances: {e}"))?;
    let db = open_db(&store.startup_db_path())?;
    Ok((db, store))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn migrations_are_valid_and_ordered() {
        assert!(migrations().validate().is_ok());
        assert_eq!(MIGRATIONS[0].0, "0001-init.sql");
        let mut names: Vec<_> = MIGRATIONS.iter().map(|(n, _)| *n).collect();
        names.sort();
        assert_eq!(
            names,
            MIGRATIONS.iter().map(|(n, _)| *n).collect::<Vec<_>>()
        );
    }

    #[test]
    fn in_memory_database_is_migrated_with_the_local_user() {
        let db = open_in_memory().unwrap();
        let conn = db.lock().unwrap();
        let version: i64 = conn
            .query_row("PRAGMA user_version", [], |r| r.get(0))
            .unwrap();
        assert_eq!(version, MIGRATIONS.len() as i64);
        let (username, roles): (String, String) = conn
            .query_row(
                "SELECT username, roles FROM users WHERE id = ?1",
                [LOCAL_USER_ID],
                |r| Ok((r.get(0)?, r.get(1)?)),
            )
            .unwrap();
        // Migrations appended after 0001 (picked up by build.rs) are applied too.
        assert!(MIGRATIONS
            .iter()
            .any(|(name, _)| *name == "0002-password-reset-sessions.sql"));
        let tables: i64 = conn
            .query_row(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'password_reset_sessions'",
                [],
                |r| r.get(0),
            )
            .unwrap();
        assert_eq!(tables, 1);
        // 0003: the local administrator keeps `password_set = 1` (Q-07).
        let password_set: i64 = conn
            .query_row(
                "SELECT password_set FROM users WHERE id = ?1",
                [LOCAL_USER_ID],
                |r| r.get(0),
            )
            .unwrap();
        assert_eq!(password_set, 1);
        assert_eq!(username, "local-admin");
        assert_eq!(roles, "[\"ROLE_ADMIN\"]");
        // Idempotent.
        ensure_local_user(&conn, &chrono::Local::now().naive_local()).unwrap();
    }

    #[test]
    fn file_database_is_reopened_without_reapplying_migrations() {
        let dir = std::env::temp_dir().join(format!("conventionist-test-{}", uuid::Uuid::new_v4()));
        std::fs::create_dir_all(&dir).unwrap();
        let path = dir.join(DB_FILE_NAME);
        drop(open_db(&path).unwrap());
        let db = open_db(&path).unwrap();
        assert_eq!(db.db_path(), path.to_string_lossy());
        drop(db);
        std::fs::remove_dir_all(&dir).unwrap();
    }
}
