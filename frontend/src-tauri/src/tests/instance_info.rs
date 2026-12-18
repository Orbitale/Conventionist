//! Lecture de `GET /api/instance` : tout ce qu'annonce l'instance est une donnée inerte (SEC-20 c).

use serde_json::json;

use crate::base_url::{BaseUrl, SchemePolicy};
use crate::error::ErrorCode;
use crate::instance_info::{inert_text, parse_instance_info, MAX_INFO_BYTES};

fn base() -> BaseUrl {
    BaseUrl::parse("https://example.org", SchemePolicy::HttpsOnly).unwrap()
}

fn parse(value: serde_json::Value) -> Result<crate::instance_info::InstanceInfo, ErrorCode> {
    parse_instance_info(value.to_string().as_bytes(), &base()).map_err(|e| e.code)
}

#[test]
fn reads_the_public_information() {
    let info = parse(json!({
        "@context": "/api/contexts/Instance", "@id": "/api/instance", "@type": "Instance",
        "name": "Les Joutes du Téméraire", "version": "1.4.2", "minClientVersion": "0.1.0",
        "locales": ["fr", "en"], "demo": true, "logo": "/api/instance/logo",
        "registrationOpen": false,
    }))
    .unwrap();
    assert_eq!(info.name, "Les Joutes du Téméraire");
    assert_eq!(info.api_version, "1.4.2");
    assert_eq!(info.min_client_version, "0.1.0");
    assert_eq!(info.locales, ["fr", "en"]);
    assert!(info.demo);
    assert_eq!(info.logo_path.as_deref(), Some("/api/instance/logo"));
    assert_eq!(info.registration_open, Some(false));
}

#[test]
fn keeps_markup_as_inert_text() {
    let payload = "<img src=x onerror=alert(1)><script>alert(document.cookie)</script>";
    let info =
        parse(json!({ "name": payload, "version": "1.0.0", "minClientVersion": "0.1.0" })).unwrap();
    // Ni interprété, ni « nettoyé » en autre chose : c'est le texte reçu, que la vue affiche en texte.
    assert_eq!(info.name, payload);
    // Sérialisé, c'est une chaîne JSON et rien d'autre.
    let serialised = serde_json::to_value(&info).unwrap();
    assert_eq!(serialised["name"], json!(payload));
}

#[test]
fn strips_control_and_spoofing_characters_and_bounds_the_name() {
    let info = parse(json!({
        "name": "  Asso\u{0000}\r\n\tfesti\u{202E}lav\u{200B}\u{2066}  \u{FEFF}",
        "version": "1.0.0", "minClientVersion": "0.1.0",
    }))
    .unwrap();
    assert_eq!(info.name, "Asso festilav");
    let long = parse(
        json!({ "name": "é".repeat(10_000), "version": "1.0.0", "minClientVersion": "0.1.0" }),
    )
    .unwrap();
    assert_eq!(long.name.chars().count(), 100);
    // Nom vide : l'hôte, toujours affiché de toute façon.
    let blank =
        parse(json!({ "name": " \u{200B} ", "version": "1.0.0", "minClientVersion": "0.1.0" }))
            .unwrap();
    assert_eq!(blank.name, "example.org");
    assert_eq!(inert_text("a\u{00A0}\u{3000}b", 10), "a b");
}

#[test]
fn drops_a_logo_served_from_elsewhere() {
    for logo in [
        json!("https://evil.example/pixel.png"),
        json!("//evil.example/pixel.png"),
        json!("javascript:alert(1)"),
        json!("data:image/svg+xml,<svg onload=alert(1)>"),
        json!("/uploads/logo.svg"),
        json!("/api/../../etc/passwd"),
        json!({ "url": "/api/instance/logo" }),
        json!(42),
        json!(null),
    ] {
        let info = parse(
            json!({ "name": "A", "version": "1.0.0", "minClientVersion": "0.1.0", "logo": logo }),
        )
        .unwrap();
        assert_eq!(info.logo_path, None, "{logo}");
    }
}

#[test]
fn filters_locales_and_tolerates_wrong_types() {
    let info = parse(json!({
        "name": "A", "version": "1.0.0", "minClientVersion": "0.1.0",
        "locales": ["fr", "pt-BR", "<script>", "../x", 12, "x", "fr-", "zh-Hant-TW"],
        "demo": "yes", "registrationOpen": 1,
    }))
    .unwrap();
    assert_eq!(info.locales, ["fr", "pt-BR", "zh-Hant-TW"]);
    assert!(!info.demo);
    assert_eq!(info.registration_open, None);
    let many: Vec<String> = (0..500).map(|_| "fr".to_string()).collect();
    let info = parse(
        json!({ "name": "A", "version": "1.0.0", "minClientVersion": "0.1.0", "locales": many }),
    )
    .unwrap();
    assert_eq!(info.locales.len(), 20);
}

#[test]
fn refuses_what_is_not_an_instance() {
    for value in [
        json!([]),
        json!("instance"),
        json!(null),
        json!({}),
        json!({ "name": "A" }),
        json!({ "name": "A", "version": "1.0.0" }),
        json!({ "name": 12, "version": "1.0.0", "minClientVersion": "0.1.0" }),
        json!({ "name": "A", "version": "<script>", "minClientVersion": "0.1.0" }),
        json!({ "name": "A", "version": "1.0.0", "minClientVersion": { "$gt": "" } }),
        json!({ "name": "A", "version": "1.0.0".repeat(20), "minClientVersion": "0.1.0" }),
    ] {
        assert_eq!(
            parse(value.clone()),
            Err(ErrorCode::NotAnInstance),
            "{value}"
        );
    }
    let html = parse_instance_info(b"<!doctype html><title>Welcome</title>", &base());
    assert_eq!(html.unwrap_err().code, ErrorCode::NotAnInstance);
    let huge = format!(
        r#"{{"name":"{}","version":"1.0.0","minClientVersion":"0.1.0"}}"#,
        "a".repeat(MAX_INFO_BYTES)
    );
    let huge = parse_instance_info(huge.as_bytes(), &base());
    assert_eq!(huge.unwrap_err().code, ErrorCode::NotAnInstance);
}
