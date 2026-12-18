use super::*;
use crate::context::{local_user, Session};
use crate::error::ErrorCode;
use serde_json::json;

fn now() -> NaiveDateTime {
    NaiveDateTime::parse_from_str("2026-01-15 10:30:00", "%Y-%m-%d %H:%M:%S").unwrap()
}

fn later(minutes: i64) -> NaiveDateTime {
    now() + chrono::Duration::minutes(minutes)
}

/// Temporary config + data directories, removed on drop.
struct Dirs {
    root: PathBuf,
}

impl Dirs {
    fn new() -> Self {
        let root =
            std::env::temp_dir().join(format!("conventionist-instances-{}", uuid::Uuid::new_v4()));
        std::fs::create_dir_all(&root).unwrap();
        Dirs { root }
    }

    fn config(&self) -> PathBuf {
        self.root.join("config")
    }

    fn data(&self) -> PathBuf {
        self.root.join("data")
    }

    fn store(&self) -> InstanceStore {
        InstanceStore::open(self.config(), self.data(), &now()).unwrap()
    }

    fn registry_file(&self) -> Registry {
        load_registry(&self.config().join(REGISTRY_FILE_NAME))
            .unwrap()
            .unwrap()
    }
}

impl Drop for Dirs {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.root);
    }
}

fn local(name: &str) -> Value {
    json!({ "name": name, "kind": "local" })
}

fn remote(name: &str, url: &str) -> Value {
    json!({ "name": name, "kind": "remote", "url": url })
}

fn pairs(error: &AppError) -> Vec<(&str, &str)> {
    error.violation_pairs()
}

#[test]
fn first_launch_creates_the_default_local_instance_on_the_historical_database() {
    let dirs = Dirs::new();
    let store = dirs.store();
    let state = store.list();
    assert_eq!(state.active_id, DEFAULT_INSTANCE_ID);
    assert_eq!(
        serde_json::to_value(&state).unwrap(),
        json!({
            "active_id": DEFAULT_INSTANCE_ID,
            "instances": [{
                "id": DEFAULT_INSTANCE_ID, "name": "Conventionist", "kind": "local", "url": null,
                "created_at": "2026-01-15 10:30:00", "logged_in": false
            }]
        })
    );
    assert_eq!(
        store.startup_db_path(),
        dirs.data().join(crate::db::DB_FILE_NAME)
    );
    // Written to disk, in the documented shape.
    let raw: Value =
        serde_json::from_slice(&std::fs::read(dirs.config().join(REGISTRY_FILE_NAME)).unwrap())
            .unwrap();
    assert_eq!(raw["version"], 1);
    assert_eq!(raw["active_id"], DEFAULT_INSTANCE_ID);
    assert_eq!(raw["tokens"], json!({}));
    assert_eq!(raw["instances"][0]["kind"], "local");
    // Reopening keeps it.
    let reopened = dirs.store();
    assert_eq!(reopened.snapshot(), store.snapshot());
}

#[cfg(unix)]
#[test]
fn the_registry_file_is_private() {
    use std::os::unix::fs::PermissionsExt;
    let dirs = Dirs::new();
    dirs.store();
    let mode = std::fs::metadata(dirs.config().join(REGISTRY_FILE_NAME))
        .unwrap()
        .permissions()
        .mode();
    assert_eq!(mode & 0o077, 0);
    assert!(!dirs.config().join("instances.json.tmp").exists());
}

#[test]
fn an_invalid_registry_is_kept_aside_and_recreated() {
    let dirs = Dirs::new();
    std::fs::create_dir_all(dirs.config()).unwrap();
    std::fs::write(dirs.config().join(REGISTRY_FILE_NAME), b"{ not json").unwrap();
    let store = dirs.store();
    assert_eq!(store.list().active_id, DEFAULT_INSTANCE_ID);
    assert_eq!(
        std::fs::read(dirs.config().join("instances.json.invalid")).unwrap(),
        b"{ not json"
    );
}

#[test]
fn a_registry_without_valid_active_instance_is_repaired() {
    let dirs = Dirs::new();
    let registry = json!({
        "version": 1,
        "active_id": "gone",
        "instances": [
            { "id": "r1", "name": "Remote", "kind": "remote", "url": "https://a.org", "created_at": "2026-01-01 00:00:00" },
            { "id": "l1", "name": "Local", "kind": "local", "url": "https://ignored.org", "created_at": "2026-01-02 00:00:00" }
        ],
        "tokens": { "r1": "t1", "l1": "nope", "gone": "x" }
    });
    std::fs::create_dir_all(dirs.config()).unwrap();
    std::fs::write(dirs.config().join(REGISTRY_FILE_NAME), registry.to_string()).unwrap();
    let store = dirs.store();
    let snapshot = store.snapshot();
    assert_eq!(snapshot.active_id, "r1");
    assert_eq!(snapshot.tokens.keys().collect::<Vec<_>>(), vec!["r1"]);
    assert_eq!(snapshot.find("l1").unwrap().url, None);
    assert_eq!(dirs.registry_file(), snapshot);
    // Remote active, no last local instance: the historical database stays open.
    assert_eq!(
        store.startup_db_path(),
        dirs.data().join(crate::db::DB_FILE_NAME)
    );
}

#[test]
fn add_instance_validates_and_normalises_the_payload() {
    let dirs = Dirs::new();
    let store = dirs.store();
    let added = store
        .add(
            &json!({ "name": "  Festival 2027 ", "kind": "remote", "url": " https://Conv.Example.org/app/ " }),
            &later(1),
        )
        .unwrap();
    assert_eq!(added.name, "Festival 2027");
    assert_eq!(added.kind, InstanceKind::Remote);
    assert_eq!(added.url.as_deref(), Some("https://conv.example.org/app"));
    assert_eq!(added.created_at, "2026-01-15 10:31:00");
    assert!(!added.logged_in);
    assert!(uuid::Uuid::parse_str(&added.id).is_ok());

    // A local instance ignores the URL.
    let local_one = store
        .add(
            &json!({ "name": "Perso", "kind": "local", "url": "https://x.org" }),
            &later(2),
        )
        .unwrap();
    assert_eq!(local_one.url, None);

    assert_eq!(dirs.registry_file(), store.snapshot());
    let names: Vec<_> = store.list().instances.into_iter().map(|i| i.name).collect();
    assert_eq!(names, vec!["Conventionist", "Festival 2027", "Perso"]);
}

#[test]
fn instances_are_ordered_by_creation_then_name() {
    let dirs = Dirs::new();
    let store = dirs.store();
    store.add(&local("zeta"), &later(-5)).unwrap();
    store.add(&local("beta"), &later(5)).unwrap();
    store.add(&local("Alpha"), &later(5)).unwrap();
    let names: Vec<_> = store.list().instances.into_iter().map(|i| i.name).collect();
    assert_eq!(names, vec!["zeta", "Conventionist", "Alpha", "beta"]);
}

#[test]
fn payload_violations_are_reported_in_order() {
    let dirs = Dirs::new();
    let store = dirs.store();

    let error = store
        .add(
            &json!({ "name": "   ", "kind": "remote", "url": "" }),
            &now(),
        )
        .unwrap_err();
    assert_eq!(error.code, ErrorCode::ValidationFailed);
    assert_eq!(
        pairs(&error),
        vec![
            ("name", "validators.name_blank"),
            ("url", "validators.url_blank")
        ]
    );

    let error = store
        .add(&json!({ "kind": "remote", "url": null }), &now())
        .unwrap_err();
    assert_eq!(
        pairs(&error),
        vec![
            ("name", "validators.name_blank"),
            ("url", "validators.url_blank")
        ]
    );

    let error = store.add(&local(&"é".repeat(101)), &now()).unwrap_err();
    assert_eq!(pairs(&error), vec![("name", "validators.too_long")]);
    assert_eq!(
        serde_json::to_value(&error).unwrap()["violations"][0]["params"],
        json!({ "max": 100 })
    );
    assert!(store.add(&local(&"é".repeat(100)), &now()).is_ok());

    let error = store
        .add(&remote("CONVENTIONIST", "ftp://x.org"), &now())
        .unwrap_err();
    assert_eq!(
        pairs(&error),
        vec![
            ("name", "validators.instance_name_taken"),
            ("url", "validators.url_invalid")
        ]
    );
    // Nothing was saved.
    assert_eq!(store.list().instances.len(), 2);
}

#[test]
fn invalid_kinds_and_types_are_invalid_params() {
    let dirs = Dirs::new();
    let store = dirs.store();
    let error = store
        .add(&json!({ "name": "", "kind": "cloud" }), &now())
        .unwrap_err();
    assert_eq!(error.code, ErrorCode::InvalidParams);
    assert_eq!(
        error.message,
        "Invalid argument `payload.kind`: expected one of local, remote"
    );
    assert_eq!(
        store.add(&json!({ "name": "x" }), &now()).unwrap_err().code,
        ErrorCode::InvalidParams
    );
    assert_eq!(
        store
            .add(&json!({ "name": 3, "kind": "local" }), &now())
            .unwrap_err()
            .code,
        ErrorCode::InvalidParams
    );
    assert_eq!(
        store
            .add(&json!({ "name": "x", "kind": "remote", "url": 3 }), &now())
            .unwrap_err()
            .code,
        ErrorCode::InvalidParams
    );
    let error = store.add(&json!("x"), &now()).unwrap_err();
    assert_eq!(
        error.message,
        "Invalid argument `payload`: expected an object"
    );
}

#[test]
fn urls_are_validated_and_normalised() {
    let ok = [
        (
            "https://Conv.Example.org/app/",
            "https://conv.example.org/app",
        ),
        ("HTTP://LOCALHOST:5173", "http://localhost:5173"),
        ("https://conv.example.org", "https://conv.example.org"),
        ("https://conv.example.org:443/", "https://conv.example.org"),
        ("http://192.168.1.10:3000/", "http://192.168.1.10:3000"),
        (
            "https://conv.example.org/a/b//",
            "https://conv.example.org/a/b",
        ),
    ];
    for (raw, expected) in ok {
        assert_eq!(normalize_url(raw), Ok(expected.to_string()), "{raw}");
    }
    assert_eq!(normalize_url("  "), Err("validators.url_blank"));
    for bad in [
        "conv.example.org",
        "/relative",
        "ftp://conv.example.org",
        "file:///etc/passwd",
        "mailto:a@b.org",
        "https://",
        "https://user:pass@conv.example.org",
        "https://user@conv.example.org",
        "https://conv.example.org/?a=1",
        "https://conv.example.org/?",
        "https://conv.example.org/#top",
        "https://conv example.org",
    ] {
        assert_eq!(normalize_url(bad), Err("validators.url_invalid"), "{bad}");
    }
}

#[test]
fn update_instance_keeps_the_kind_and_clears_the_token_of_a_new_url() {
    let dirs = Dirs::new();
    let store = dirs.store();
    let added = store
        .add(&remote("Remote", "https://a.org"), &now())
        .unwrap();
    store
        .select(&crate::db::open_in_memory().unwrap(), &added.id)
        .unwrap();
    let target = store.remote_target().unwrap();
    store
        .apply_session_response(&target, 200, Some("token-1"))
        .unwrap();
    assert!(store.list().instances.iter().any(|i| i.logged_in));

    // Same URL (after normalisation): the token stays.
    let updated = store
        .update(&added.id, &remote("Renamed", "https://A.org/"))
        .unwrap();
    assert_eq!(updated.name, "Renamed");
    assert!(updated.logged_in);
    assert_eq!(updated.created_at, added.created_at);

    // Another URL: cleared.
    let updated = store
        .update(&added.id, &remote("Renamed", "https://b.org"))
        .unwrap();
    assert_eq!(updated.url.as_deref(), Some("https://b.org"));
    assert!(!updated.logged_in);
    assert!(dirs.registry_file().tokens.is_empty());

    // Its own name (other case) is not "taken"; the kind cannot change.
    assert!(store
        .update(&added.id, &remote("RENAMED", "https://b.org"))
        .is_ok());
    let error = store
        .update(
            &added.id,
            &json!({ "name": "Conventionist", "kind": "local" }),
        )
        .unwrap_err();
    assert_eq!(
        pairs(&error),
        vec![
            ("name", "validators.instance_name_taken"),
            ("kind", "validators.cannot_change")
        ]
    );
    assert_eq!(
        store.update("nope", &local("x")).unwrap_err().code,
        ErrorCode::NotFound
    );
}

#[test]
fn select_a_local_instance_swaps_the_database_and_resets_the_session() {
    let dirs = Dirs::new();
    let store = dirs.store();
    let db = crate::db::open_db(&store.startup_db_path()).unwrap();
    db.lock()
        .unwrap()
        .execute_batch("CREATE TABLE marker (x INTEGER)")
        .unwrap();
    db.set_session(Session {
        user: None,
        ..Session::default()
    });

    let other = store.add(&local("Other"), &later(1)).unwrap();
    let selected = store.select(&db, &other.id).unwrap();
    assert_eq!(selected, other);
    let other_path = dirs
        .data()
        .join(INSTANCES_DIR_NAME)
        .join(format!("{}.db", other.id));
    assert_eq!(db.db_path(), other_path.to_string_lossy());
    assert!(other_path.exists());
    // Migrated, with the local administrator, and without the marker of the other database.
    {
        let conn = db.lock().unwrap();
        let users: i64 = conn
            .query_row(
                "SELECT COUNT(*) FROM users WHERE id = ?1",
                [crate::context::LOCAL_USER_ID],
                |r| r.get(0),
            )
            .unwrap();
        assert_eq!(users, 1);
        let marker: i64 = conn
            .query_row(
                "SELECT COUNT(*) FROM sqlite_master WHERE name = 'marker'",
                [],
                |r| r.get(0),
            )
            .unwrap();
        assert_eq!(marker, 0);
    }
    assert_eq!(db.context().user, Some(local_user()));
    assert_eq!(dirs.registry_file().active_id, other.id);
    assert_eq!(dirs.registry_file().last_local_id, Some(other.id.clone()));

    // A remote instance: the database stays open, and is the one reopened at startup.
    let far = store
        .add(&remote("Far", "https://far.example.org"), &later(2))
        .unwrap();
    store.select(&db, &far.id).unwrap();
    assert_eq!(db.db_path(), other_path.to_string_lossy());
    assert_eq!(store.list().active_id, far.id);
    assert_eq!(dirs.store().startup_db_path(), other_path);

    // Back to the first one: its data is still there.
    store.select(&db, DEFAULT_INSTANCE_ID).unwrap();
    let marker: i64 = db
        .lock()
        .unwrap()
        .query_row(
            "SELECT COUNT(*) FROM sqlite_master WHERE name = 'marker'",
            [],
            |r| r.get(0),
        )
        .unwrap();
    assert_eq!(marker, 1);
    assert_eq!(
        store.select(&db, "nope").unwrap_err().code,
        ErrorCode::NotFound
    );
}

#[test]
fn select_fails_with_internal_when_the_database_cannot_be_opened() {
    let dirs = Dirs::new();
    let store = dirs.store();
    let db = crate::db::open_in_memory().unwrap();
    let other = store.add(&local("Other"), &now()).unwrap();
    // A directory where the database file should be.
    std::fs::create_dir_all(local_db_path(&dirs.data(), &other.id)).unwrap();
    let error = store.select(&db, &other.id).unwrap_err();
    assert_eq!(error.code, ErrorCode::Internal);
    assert_eq!(store.list().active_id, DEFAULT_INSTANCE_ID);
    assert_eq!(db.db_path(), crate::db::IN_MEMORY_PATH);
}

#[test]
fn remove_instance_refuses_the_active_one_and_deletes_data_on_demand() {
    let dirs = Dirs::new();
    let store = dirs.store();
    let db = crate::db::open_db(&store.startup_db_path()).unwrap();

    let error = store.remove(&db, DEFAULT_INSTANCE_ID, true).unwrap_err();
    assert_eq!(error.code, ErrorCode::Conflict);
    assert_eq!(error.message, "errors.instance_active");
    assert_eq!(
        store.remove(&db, "nope", false).unwrap_err().code,
        ErrorCode::NotFound
    );

    // Kept data.
    let kept = store.add(&local("Kept"), &now()).unwrap();
    store.select(&db, &kept.id).unwrap();
    store.select(&db, DEFAULT_INSTANCE_ID).unwrap();
    let kept_path = local_db_path(&dirs.data(), &kept.id);
    store.remove(&db, &kept.id, false).unwrap();
    assert!(kept_path.exists());
    assert!(store.snapshot().find(&kept.id).is_none());

    // Deleted data (.db, -wal, -shm).
    let gone = store.add(&local("Gone"), &now()).unwrap();
    store.select(&db, &gone.id).unwrap();
    store.select(&db, DEFAULT_INSTANCE_ID).unwrap();
    let gone_path = local_db_path(&dirs.data(), &gone.id);
    for suffix in ["-wal", "-shm"] {
        std::fs::write(format!("{}{suffix}", gone_path.display()), b"x").unwrap();
    }
    store.remove(&db, &gone.id, true).unwrap();
    assert!(!gone_path.exists());
    assert!(!PathBuf::from(format!("{}-wal", gone_path.display())).exists());
    assert!(!PathBuf::from(format!("{}-shm", gone_path.display())).exists());
    assert_eq!(dirs.registry_file(), store.snapshot());
}

#[test]
fn remove_the_historical_instance_and_the_open_database() {
    let dirs = Dirs::new();
    let store = dirs.store();
    let db = crate::db::open_db(&store.startup_db_path()).unwrap();
    let historical = dirs.data().join(crate::db::DB_FILE_NAME);

    // A remote instance active: the historical database is still the open one.
    let far = store
        .add(&remote("Far", "https://far.example.org"), &now())
        .unwrap();
    store.select(&db, &far.id).unwrap();
    let target = store.remote_target().unwrap();
    store
        .apply_session_response(&target, 200, Some("t"))
        .unwrap();

    // Without deleteData the historical database stays.
    let mut copy = store.snapshot();
    store.remove(&db, DEFAULT_INSTANCE_ID, false).unwrap();
    assert!(historical.exists());
    assert_eq!(db.db_path(), historical.to_string_lossy());

    // Restore it and remove it with its data: the open connection switches to memory first.
    copy.active_id = far.id.clone();
    save_registry(&dirs.config().join(REGISTRY_FILE_NAME), &copy).unwrap();
    let store = dirs.store();
    store.remove(&db, DEFAULT_INSTANCE_ID, true).unwrap();
    assert!(!historical.exists());
    assert_eq!(db.db_path(), crate::db::IN_MEMORY_PATH);
    assert!(db.lock().is_ok());
    // The token of the remote instance is untouched; the startup falls back to the historical path.
    assert_eq!(
        store.snapshot().tokens.get(&far.id).map(String::as_str),
        Some("t")
    );
    assert_eq!(store.startup_db_path(), historical);

    // Removing a remote instance removes its token.
    let near = store
        .add(&remote("Near", "https://near.example.org"), &now())
        .unwrap();
    store.select(&db, &near.id).unwrap();
    store.remove(&db, &far.id, true).unwrap();
    assert!(dirs.registry_file().tokens.is_empty());
}

#[test]
fn session_tokens_follow_the_response_headers() {
    let dirs = Dirs::new();
    let store = dirs.store();
    let db = crate::db::open_in_memory().unwrap();
    assert_eq!(store.remote_target(), None);
    let far = store
        .add(&remote("Far", "https://far.example.org"), &now())
        .unwrap();
    store.select(&db, &far.id).unwrap();
    let target = store.remote_target().unwrap();
    assert_eq!(
        target,
        RemoteTarget {
            instance_id: far.id.clone(),
            url: "https://far.example.org".into(),
            token: None
        }
    );

    let token = |store: &InstanceStore| store.remote_target().unwrap().token;
    store.apply_session_response(&target, 200, None).unwrap();
    assert_eq!(token(&store), None);
    store
        .apply_session_response(&target, 200, Some("abc"))
        .unwrap();
    assert_eq!(token(&store).as_deref(), Some("abc"));
    assert_eq!(
        dirs.registry_file().tokens.get(&far.id).map(String::as_str),
        Some("abc")
    );
    assert!(store
        .list()
        .instances
        .iter()
        .any(|i| i.id == far.id && i.logged_in));
    // No header: unchanged, even on errors other than 401.
    store.apply_session_response(&target, 403, None).unwrap();
    assert_eq!(token(&store).as_deref(), Some("abc"));
    // Empty header: cleared.
    store
        .apply_session_response(&target, 200, Some(""))
        .unwrap();
    assert_eq!(token(&store), None);
    // 401: cleared.
    store
        .apply_session_response(&target, 200, Some("def"))
        .unwrap();
    store.apply_session_response(&target, 401, None).unwrap();
    assert_eq!(token(&store), None);
    assert!(dirs.registry_file().tokens.is_empty());

    // The instance changed its URL meanwhile: the token is not stored for the new URL.
    store
        .update(&far.id, &remote("Far", "https://other.example.org"))
        .unwrap();
    store
        .apply_session_response(&target, 200, Some("stale"))
        .unwrap();
    assert_eq!(token(&store), None);

    // A local instance never gets a token and is not a remote target.
    store.select(&db, DEFAULT_INSTANCE_ID).unwrap();
    assert_eq!(store.remote_target(), None);
    let mut registry = store.snapshot();
    assert!(!registry.apply_session_response(DEFAULT_INSTANCE_ID, "https://x.org", 200, Some("t")));
}
