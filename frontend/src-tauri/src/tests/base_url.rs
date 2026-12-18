//! Normalisation de l'URL de base (SEC-20 f) et construction des URL de requête (SEC-20 b).

use crate::base_url::{BaseUrl, SchemePolicy};
use crate::error::ErrorCode;
use crate::version::{compatibility_of, parse_version, Compatibility};

fn https(raw: &str) -> Result<BaseUrl, ErrorCode> {
    BaseUrl::parse(raw, SchemePolicy::HttpsOnly).map_err(|e| e.code)
}

#[test]
fn normalises_scheme_host_and_explicit_port() {
    let base = https("  HTTPS://Example.ORG/  ").unwrap();
    assert_eq!(base.as_str(), "https://example.org:443");
    assert_eq!(base.origin(), "https://example.org:443");
    assert_eq!(base.host(), "example.org");
}

#[test]
fn assumes_https_when_the_scheme_is_missing() {
    assert_eq!(
        https("example.org").unwrap().as_str(),
        "https://example.org:443"
    );
    let with_port = https("example.org:8443/conv").unwrap();
    assert_eq!(with_port.as_str(), "https://example.org:8443/conv");
    assert_eq!(with_port.host(), "example.org:8443");
}

#[test]
fn converts_an_internationalised_host_to_punycode() {
    let base = https("https://Café.example/").unwrap();
    assert_eq!(base.as_str(), "https://xn--caf-dma.example:443");
    assert_eq!(base.host(), "xn--caf-dma.example");
    // Homographe (« а » cyrillique) : une autre origine, visible comme telle.
    let spoof = https("https://exаmple.org").unwrap();
    assert!(spoof.host().starts_with("xn--"));
    assert_ne!(
        spoof.origin(),
        https("https://example.org").unwrap().origin()
    );
}

#[test]
fn the_default_port_and_its_absence_are_the_same_origin() {
    let implicit = https("https://example.org").unwrap();
    let explicit = https("https://example.org:443/").unwrap();
    assert_eq!(implicit, explicit);
    let other = https("https://example.org:8443").unwrap();
    assert_ne!(implicit.origin(), other.origin());
    assert_eq!(other.origin(), "https://example.org:8443");
}

#[test]
fn keeps_the_base_path_without_trailing_slash() {
    assert_eq!(
        https("https://example.org/asso//conv"),
        Err(ErrorCode::InvalidUrl)
    );
    let base = https("https://example.org/asso/conv/").unwrap();
    assert_eq!(base.as_str(), "https://example.org:443/asso/conv");
    assert_eq!(base.origin(), "https://example.org:443");
    let url = base.endpoint("/api/instance", &[]).unwrap();
    assert_eq!(url.as_str(), "https://example.org/asso/conv/api/instance");
    // Les segments « .. » de l'URL saisie sont résolus avant d'être conservés.
    assert_eq!(
        https("https://example.org/a/../b").unwrap().as_str(),
        "https://example.org:443/b"
    );
}

#[test]
fn refuses_hostile_base_urls() {
    for raw in [
        "",
        "   ",
        "https://user:secret@example.org",
        "https://user@example.org",
        "https://example.org@evil.example",
        "https://example.org:443@evil.example/",
        "//evil.example",
        "/\\evil.example",
        "/api/instance",
        "https://example.org\\@evil.example",
        "https://evil.example\\.example.org",
        "https://example.org/#fragment",
        "https://example.org/#",
        "https://example.org/?next=//evil.example",
        "https://example.org?",
        "javascript:alert(1)",
        "javascript://example.org/%0Aalert(1)",
        "data:text/html,<script>alert(1)</script>",
        "file:///etc/passwd",
        "ftp://example.org",
        "ws://example.org",
        "tauri://localhost",
        "https://",
        "https:///path",
        "https://exa mple.org",
        "https://example.org/\nSet-Cookie: x",
        "https://example.org/\u{0000}",
        "https://example.org:99999",
        "https://example.org:port",
    ] {
        assert_eq!(https(raw), Err(ErrorCode::InvalidUrl), "{raw:?}");
    }
    let too_long = format!("https://example.org/{}", "a".repeat(3000));
    assert_eq!(https(&too_long), Err(ErrorCode::InvalidUrl));
}

#[test]
fn production_policy_refuses_plain_http_everywhere() {
    for raw in [
        "http://example.org",
        "http://localhost:8100",
        "http://127.0.0.1",
        "http://10.0.2.2:8100",
        "HTTP://192.168.1.10",
        "http://[::1]:8100",
    ] {
        assert_eq!(https(raw), Err(ErrorCode::InsecureUrl), "{raw:?}");
    }
}

#[cfg(debug_assertions)]
#[test]
fn debug_policy_accepts_plain_http_for_local_hosts_only() {
    let local = |raw: &str| BaseUrl::parse(raw, SchemePolicy::AllowLocalHttp).map_err(|e| e.code);
    for (raw, normalised) in [
        ("http://localhost:8100", "http://localhost:8100"),
        ("http://LOCALHOST", "http://localhost:80"),
        ("http://127.0.0.1:8104/", "http://127.0.0.1:8104"),
        ("http://10.0.2.2:8100", "http://10.0.2.2:8100"),
        ("http://192.168.1.10", "http://192.168.1.10:80"),
        ("http://172.16.0.1", "http://172.16.0.1:80"),
        ("http://[::1]:8100", "http://[::1]:8100"),
        ("http://[fd00::1]", "http://[fd00::1]:80"),
        // Écritures détournées d'adresses de bouclage : normalisées par l'analyse WHATWG.
        ("http://2130706433", "http://127.0.0.1:80"),
        ("http://0x7f.1", "http://127.0.0.1:80"),
    ] {
        assert_eq!(local(raw).unwrap().as_str(), normalised, "{raw:?}");
    }
    for raw in [
        "http://example.org",
        "http://8.8.8.8",
        "http://172.32.0.1",
        "http://169.254.169.254",
        "http://localhost.evil.example",
        "http://evil.localhost",
        "http://127.0.0.1.evil.example",
        "http://[2001:db8::1]",
    ] {
        assert_eq!(local(raw), Err(ErrorCode::InsecureUrl), "{raw:?}");
    }
    // `https` reste accepté, et les autres refus valent aussi en débogage.
    assert!(local("https://example.org").is_ok());
    assert_eq!(local("http://user@localhost"), Err(ErrorCode::InvalidUrl));
    assert_eq!(SchemePolicy::of_build(), SchemePolicy::AllowLocalHttp);
}

#[cfg(not(debug_assertions))]
#[test]
fn release_builds_only_know_https() {
    assert_eq!(SchemePolicy::of_build(), SchemePolicy::HttpsOnly);
}

#[test]
fn builds_request_urls_inside_the_instance_only() {
    let base = https("https://example.org/conv").unwrap();
    let url = base
        .endpoint(
            "/api/events/0197/sessions",
            &[
                ("page".to_string(), "2".to_string()),
                ("order[startsAt]".to_string(), "asc".to_string()),
                ("q".to_string(), "a b&c=d#e".to_string()),
            ],
        )
        .unwrap();
    assert_eq!(
        url.as_str(),
        "https://example.org/conv/api/events/0197/sessions?page=2&order%5BstartsAt%5D=asc&q=a+b%26c%3Dd%23e"
    );
    // Un « @ » dans le chemin reste un chemin.
    let url = base.endpoint("/api/users/@evil.example", &[]).unwrap();
    assert_eq!(url.host_str(), Some("example.org"));
}

#[test]
fn refuses_request_paths_that_leave_the_instance() {
    let base = https("https://example.org/conv").unwrap();
    for path in [
        "",
        "api/instance",
        "/",
        "/apix",
        "/admin",
        "//evil.example/api/instance",
        "/\\evil.example/api/instance",
        "https://evil.example/api/instance",
        "@evil.example/api/instance",
        "/api/../admin",
        "/api/./instance",
        "/api/x/..",
        "/api/%2e%2e/admin",
        "/api/%2E%2e/admin",
        "/api/.%2e/admin",
        "/api/x%2f..%2fadmin",
        "/api/x%5cy",
        "/api//evil.example",
        "/api/instance?x=1",
        "/api/instance#x",
        "/api/inst ance",
        "/api/instance\r\nHost: evil.example",
        "/api/\\evil.example",
    ] {
        let error = base.endpoint(path, &[]).unwrap_err();
        assert_eq!(error.code, ErrorCode::ForeignOrigin, "{path:?}");
    }
}

#[test]
fn resolves_instance_resources_to_api_paths_only() {
    let base = https("https://example.org/conv").unwrap();
    assert_eq!(
        base.api_path_of("/api/instance/logo").as_deref(),
        Some("/api/instance/logo")
    );
    assert_eq!(
        base.api_path_of("/conv/api/instance/logo").as_deref(),
        Some("/api/instance/logo")
    );
    assert_eq!(
        base.api_path_of("https://example.org/conv/api/instance/logo")
            .as_deref(),
        Some("/api/instance/logo")
    );
    for foreign in [
        "https://evil.example/conv/api/instance/logo",
        "http://example.org/conv/api/instance/logo",
        "https://example.org:8443/conv/api/instance/logo",
        "https://example.org/api/instance/logo",
        "//evil.example/api/logo",
        "/uploads/logo.png",
        "javascript:alert(1)",
        "data:image/svg+xml,<svg onload=alert(1)>",
        "/api/../logo",
        "",
    ] {
        assert_eq!(base.api_path_of(foreign), None, "{foreign:?}");
    }
}

#[test]
fn parses_versions() {
    assert_eq!(parse_version("1.2.3"), Some((1, 2, 3)));
    assert_eq!(parse_version("v2"), Some((2, 0, 0)));
    assert_eq!(parse_version(" 1.4 "), Some((1, 4, 0)));
    assert_eq!(parse_version("1.2.3-rc.1+build5"), Some((1, 2, 3)));
    for invalid in [
        "",
        "x",
        "1.x",
        "1..2",
        "1.2.3.4",
        "-1",
        "1.2.",
        "99999999999999999999",
    ] {
        assert_eq!(parse_version(invalid), None, "{invalid:?}");
    }
}

#[test]
fn checks_compatibility_both_ways() {
    use Compatibility::*;
    assert_eq!(
        compatibility_of("1.2.0", "1.0.0", "1.5.0", "1.2.0"),
        Compatible
    );
    assert_eq!(
        compatibility_of("1.2.0", "1.0.0", "1.5.0", "1.10.0"),
        ClientTooOld
    );
    assert_eq!(
        compatibility_of("1.2.0", "1.0.0", "0.9.9", "0.1.0"),
        InstanceTooOld
    );
    // Versions illisibles : refus par défaut.
    assert_eq!(
        compatibility_of("1.2.0", "1.0.0", "1.5.0", "latest"),
        ClientTooOld
    );
    assert_eq!(
        compatibility_of("1.2.0", "1.0.0", "", "1.0.0"),
        InstanceTooOld
    );
}
