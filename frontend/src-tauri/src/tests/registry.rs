//! Registre des instances : ajout, doublon, choix, renommage, retrait, fichier.

use crate::base_url::{BaseUrl, SchemePolicy};
use crate::error::ErrorCode;
use crate::instance_info::InstanceInfo;
use crate::registry::{Registry, RegistryFile, REGISTRY_FILE_NAME};
use crate::tests::TempDir;

const POLICY: SchemePolicy = SchemePolicy::HttpsOnly;

fn info(name: &str) -> InstanceInfo {
    InstanceInfo {
        name: name.to_string(),
        api_version: "1.0.0".to_string(),
        min_client_version: "0.1.0".to_string(),
        locales: vec!["fr".to_string()],
        demo: false,
        logo_path: None,
        registration_open: None,
    }
}

fn add(registry: &mut Registry, url: &str, id: &str) -> Result<(), ErrorCode> {
    let base = BaseUrl::parse(url, POLICY).unwrap();
    registry
        .add(&base, info(id), id.to_string(), 1_800_000_000, POLICY)
        .map(|_| ())
        .map_err(|e| e.code)
}

#[test]
fn the_first_instance_becomes_active() {
    let mut registry = Registry::default();
    assert_eq!(registry.active_id, None);
    add(&mut registry, "https://a.example", "a").unwrap();
    add(&mut registry, "https://b.example", "b").unwrap();
    assert_eq!(registry.active_id.as_deref(), Some("a"));
    assert_eq!(
        registry.find("a").unwrap().base_url,
        "https://a.example:443"
    );
    registry.select("b").unwrap();
    assert_eq!(registry.active().unwrap().id, "b");
    assert_eq!(
        registry.select("nope").unwrap_err().code,
        ErrorCode::NotFound
    );
    assert_eq!(registry.active().unwrap().id, "b");
}

#[test]
fn one_instance_per_exact_origin() {
    let mut registry = Registry::default();
    add(&mut registry, "https://a.example", "a").unwrap();
    for same_origin in [
        "https://a.example",
        "HTTPS://A.EXAMPLE:443/",
        "a.example",
        "https://a.example/other/base/path",
    ] {
        assert_eq!(
            add(&mut registry, same_origin, "dup"),
            Err(ErrorCode::DuplicateInstance),
            "{same_origin}"
        );
    }
    assert_eq!(registry.instances.len(), 1);
    // Autre port, autre sous-domaine : d'autres origines.
    add(&mut registry, "https://a.example:8443", "port").unwrap();
    add(&mut registry, "https://www.a.example", "www").unwrap();
    assert_eq!(registry.instances.len(), 3);
}

#[test]
fn renames_with_inert_text_and_resets_with_a_blank_name() {
    let mut registry = Registry::default();
    add(&mut registry, "https://a.example", "a").unwrap();
    registry
        .rename("a", "  Ma <b>convention</b>\u{202E}\n ")
        .unwrap();
    assert_eq!(
        registry.find("a").unwrap().display_name(),
        "Ma <b>convention</b>"
    );
    registry.rename("a", "   ").unwrap();
    assert_eq!(registry.find("a").unwrap().label, None);
    assert_eq!(registry.find("a").unwrap().display_name(), "a");
    assert_eq!(
        registry.rename("a", &"x".repeat(1000)).unwrap_err().code,
        ErrorCode::InvalidParams
    );
    assert_eq!(
        registry.rename("nope", "x").unwrap_err().code,
        ErrorCode::NotFound
    );
}

#[test]
fn removing_the_active_instance_leaves_none_active() {
    let mut registry = Registry::default();
    add(&mut registry, "https://a.example", "a").unwrap();
    add(&mut registry, "https://b.example", "b").unwrap();
    assert_eq!(registry.remove("b").unwrap().id, "b");
    assert_eq!(registry.active_id.as_deref(), Some("a"));
    registry.remove("a").unwrap();
    assert_eq!(registry.active_id, None);
    assert!(registry.instances.is_empty());
    assert_eq!(registry.remove("a").unwrap_err().code, ErrorCode::NotFound);
    // L'origine est de nouveau libre, et la nouvelle instance redevient active.
    add(&mut registry, "https://a.example", "a2").unwrap();
    assert_eq!(registry.active_id.as_deref(), Some("a2"));
}

#[test]
fn persists_and_reloads() {
    let dir = TempDir::new();
    let file = RegistryFile::open(dir.path(), POLICY).unwrap();
    assert!(file.snapshot().instances.is_empty());
    assert!(!dir.path().join(REGISTRY_FILE_NAME).exists());
    file.update(|registry| {
        let base = BaseUrl::parse("https://a.example/conv", POLICY)?;
        registry.add(&base, info("A"), "a".to_string(), 1, POLICY)
    })
    .unwrap();
    // Une modification refusée ne change ni la mémoire ni le fichier.
    let before = std::fs::read(dir.path().join(REGISTRY_FILE_NAME)).unwrap();
    assert!(file.update(|registry| registry.select("nope")).is_err());
    assert_eq!(
        std::fs::read(dir.path().join(REGISTRY_FILE_NAME)).unwrap(),
        before
    );

    let reloaded = RegistryFile::open(dir.path(), POLICY).unwrap().snapshot();
    assert_eq!(reloaded, file.snapshot());
    assert_eq!(
        reloaded.active().unwrap().base_url,
        "https://a.example:443/conv"
    );
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        let mode = std::fs::metadata(dir.path().join(REGISTRY_FILE_NAME))
            .unwrap()
            .permissions()
            .mode();
        assert_eq!(mode & 0o777, 0o600);
    }
}

#[test]
fn an_unreadable_file_is_set_aside() {
    let dir = TempDir::new();
    std::fs::write(dir.path().join(REGISTRY_FILE_NAME), b"{ not json").unwrap();
    let file = RegistryFile::open(dir.path(), POLICY).unwrap();
    assert!(file.snapshot().instances.is_empty());
    assert!(dir.path().join("instances.json.invalid").exists());
}

#[test]
fn repairs_a_file_edited_by_hand() {
    let dir = TempDir::new();
    let entry = |id: &str, url: &str| {
        serde_json::json!({
            "id": id, "baseUrl": url, "label": "  \u{202E}  ", "createdAt": 1, "refreshedAt": 1,
            "info": { "name": "N\u{0007}om", "apiVersion": "1.0.0", "minClientVersion": "0.1.0",
                      "locales": [], "demo": false, "logoPath": null, "registrationOpen": null },
        })
    };
    let content = serde_json::json!({
        "version": 1,
        "activeId": "gone",
        "instances": [
            entry("ok", "HTTPS://A.Example/"),
            entry("dup", "https://a.example:443/x"),
            entry("plain", "http://localhost:8100"),
            entry("creds", "https://user:pw@b.example"),
            entry("junk", "not a url"),
            entry("", "https://c.example"),
        ],
    });
    std::fs::write(dir.path().join(REGISTRY_FILE_NAME), content.to_string()).unwrap();
    let registry = RegistryFile::open(dir.path(), POLICY).unwrap().snapshot();
    let ids: Vec<&str> = registry.instances.iter().map(|i| i.id.as_str()).collect();
    // En production, l'instance `http` locale enregistrée par une construction de débogage disparaît.
    assert_eq!(ids, ["ok"]);
    assert_eq!(registry.instances[0].base_url, "https://a.example:443");
    assert_eq!(registry.instances[0].info.name, "Nom");
    assert_eq!(registry.instances[0].label, None);
    assert_eq!(registry.active_id, None);
    // Le fichier réparé est réécrit.
    let written = std::fs::read_to_string(dir.path().join(REGISTRY_FILE_NAME)).unwrap();
    assert!(!written.contains("localhost") && !written.contains("user:pw"));
}

#[test]
fn the_legacy_registry_and_its_tokens_are_deleted() {
    let dir = TempDir::new();
    // Format de l'ancienne application : instances locales et distantes, jetons en clair.
    let legacy = serde_json::json!({
        "version": 1,
        "active_id": "00000000-0000-4000-8000-000000000000",
        "instances": [
            { "id": "00000000-0000-4000-8000-000000000000", "name": "Conventionist", "kind": "local",
              "url": null, "created_at": "2026-01-01 10:00:00" },
            { "id": "r", "name": "Asso", "kind": "remote", "url": "https://a.example",
              "created_at": "2026-01-02 10:00:00" },
        ],
        "tokens": { "r": "legacy-session-token" },
        "last_local_id": "00000000-0000-4000-8000-000000000000",
    });
    std::fs::write(dir.path().join(REGISTRY_FILE_NAME), legacy.to_string()).unwrap();
    let file = RegistryFile::open(dir.path(), POLICY).unwrap();
    assert!(file.snapshot().instances.is_empty());
    assert!(!dir.all_content().contains("legacy-session-token"));
    assert!(!dir.path().join("instances.json.invalid").exists());
}
