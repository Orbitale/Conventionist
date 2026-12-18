use url::Url;

use crate::navigation::{destination, Destination};

fn of(url: &str) -> Destination {
    destination(&Url::parse(url).unwrap())
}

#[test]
fn the_view_only_shows_the_embedded_files() {
    for url in [
        "tauri://localhost/fr/account",
        "http://tauri.localhost/",
        "https://tauri.localhost/fr?day=2027-03-20#x",
        "about:blank",
    ] {
        assert_eq!(of(url), Destination::Internal, "{url}");
    }
}

#[test]
fn third_party_links_go_to_the_system() {
    for url in [
        "https://billetterie.example/salon",
        "https://tauri.localhost.evil.example/",
        "mailto:contact@asso.example",
        "tel:+33123456789",
    ] {
        assert_eq!(of(url), Destination::External, "{url}");
    }
}

#[test]
fn anything_else_is_refused() {
    for url in [
        "http://example.org/",
        "https://user:secret@example.org/",
        "file:///data/data/com.orbitale.conventionist/no_backup/session-tokens.json",
        "intent://scan/#Intent;scheme=zxing;end",
        "content://com.android.contacts/contacts",
        "tauri://evil.example/",
        "javascript:alert(1)",
        "data:text/html,<script>alert(1)</script>",
    ] {
        assert_eq!(of(url), Destination::Refused, "{url}");
    }
}
