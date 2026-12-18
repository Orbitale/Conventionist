//! Stockage des jetons : rien de sérialisable, rien d'affichable, purge effective.

use static_assertions::{assert_impl_all, assert_not_impl_any};

use crate::tests::TempDir;
use crate::token_store::{
    FileTokenStore, MemoryTokenStore, PendingRevocation, Secret, StorageKind, TokenStore,
    TokenVault, MAX_PENDING_REVOCATIONS,
};

// Un jeton ne peut pas partir vers la vue : il n'est ni sérialisable ni affichable, pas plus que
// ce qui le contient.
assert_not_impl_any!(Secret: serde::Serialize, std::fmt::Display);
assert_not_impl_any!(PendingRevocation: serde::Serialize, std::fmt::Display);
assert_not_impl_any!(TokenVault: serde::Serialize);
assert_not_impl_any!(crate::auth_contract::Credentials: serde::Serialize, std::fmt::Display);
// Tout ce que rendent les commandes est sérialisable — donc ne contient pas de `Secret`.
assert_impl_all!(crate::shell::InstancesState: serde::Serialize);
assert_impl_all!(crate::shell::InstanceView: serde::Serialize);
assert_impl_all!(crate::shell::InstanceProbe: serde::Serialize);
assert_impl_all!(crate::shell::SessionState: serde::Serialize);
assert_impl_all!(crate::shell::LoginResponse: serde::Serialize);
assert_impl_all!(crate::shell::LogoutOutcome: serde::Serialize);
assert_impl_all!(crate::shell::RevocationReport: serde::Serialize);
assert_impl_all!(crate::http::ApiResponse: serde::Serialize);
assert_impl_all!(crate::save::SaveFileOutcome: serde::Serialize);
assert_impl_all!(crate::error::ShellError: serde::Serialize);

fn secret(value: &str) -> Secret {
    Secret::new(value).unwrap()
}

#[test]
fn a_secret_never_prints_its_value() {
    let token = secret("tok_3f9a8b7c6d5e4f");
    assert_eq!(format!("{token:?}"), "Secret(***)");
    assert_eq!(format!("{:?}", Some(&token)), "Some(Secret(***))");
    let revocation = PendingRevocation {
        base_url: "https://a.example:443".to_string(),
        token,
        queued_at: 0,
    };
    assert!(!format!("{revocation:?}").contains("tok_3f9a"));
    let credentials: crate::auth_contract::Credentials =
        serde_json::from_str(r#"{"email":"a@b.example","password":"hunter2","totpCode":"123456"}"#)
            .unwrap();
    let printed = format!("{credentials:?}");
    assert!(!printed.contains("hunter2") && !printed.contains("123456"));
}

#[test]
fn a_secret_must_fit_in_a_header() {
    assert!(Secret::new("").is_none());
    assert!(Secret::new("   ").is_none());
    assert!(Secret::new("abc def").is_none());
    assert!(Secret::new("abc\r\nX-Injected: 1").is_none());
    assert!(Secret::new("jeton-é").is_none());
    assert!(Secret::new(&"a".repeat(5000)).is_none());
    assert_eq!(secret(" abc.DEF_123-~ ").expose(), "abc.DEF_123-~");
}

#[test]
fn the_private_file_store_round_trips_and_cleans_up() {
    let dir = TempDir::new();
    let store = FileTokenStore::new(dir.path().join("no_backup"));
    assert_eq!(store.kind(), StorageKind::PrivateFile);
    assert_eq!(store.get("k").unwrap(), None);
    store.delete("k").unwrap();
    store.set("k", "v1").unwrap();
    store.set("other", "v2").unwrap();
    store.set("k", "v3").unwrap();
    let path = dir.path().join("no_backup").join(FileTokenStore::FILE_NAME);
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        assert_eq!(
            std::fs::metadata(&path).unwrap().permissions().mode() & 0o777,
            0o600
        );
    }
    // Un autre accès au même fichier (redémarrage) relit les mêmes valeurs.
    let reopened = FileTokenStore::new(dir.path().join("no_backup"));
    assert_eq!(reopened.get("k").unwrap().as_deref(), Some("v3"));
    reopened.delete("k").unwrap();
    assert_eq!(store.get("k").unwrap(), None);
    assert!(!std::fs::read_to_string(&path).unwrap().contains("v3"));
    // Plus aucune entrée : plus de fichier.
    store.delete("other").unwrap();
    assert!(!path.exists());
    // Un fichier corrompu vaut « aucune session ».
    std::fs::write(&path, b"\x00garbage").unwrap();
    assert_eq!(store.get("k").unwrap(), None);
}

#[test]
fn the_vault_partitions_sessions_by_origin() {
    let dir = TempDir::new();
    let vault = TokenVault::new(Box::new(FileTokenStore::new(dir.path())));
    let (a, b) = ("https://a.example:443", "https://a.example:8443");
    assert!(vault.session(a).is_none());
    vault.set_session(a, &secret("token-a")).unwrap();
    assert_eq!(vault.session(a).unwrap().expose(), "token-a");
    assert!(vault.session(b).is_none());
    assert!(vault.session("https://a.example").is_none());
    vault.set_session(b, &secret("token-b")).unwrap();

    // Un autre coffre sur le même stockage (redémarrage) retrouve les sessions.
    let restarted = TokenVault::new(Box::new(FileTokenStore::new(dir.path())));
    assert_eq!(restarted.session(b).unwrap().expose(), "token-b");

    let (taken, result) = vault.take_session(a);
    result.unwrap();
    assert_eq!(taken.unwrap().expose(), "token-a");
    assert!(vault.session(a).is_none());
    assert!(!dir.all_content().contains("token-a"));
    assert!(dir.all_content().contains("token-b"));
    let (again, _) = vault.take_session(a);
    assert!(again.is_none());
}

#[test]
fn a_stale_401_does_not_erase_a_newer_session() {
    let vault = TokenVault::new(Box::<MemoryTokenStore>::default());
    let origin = "https://a.example:443";
    vault.set_session(origin, &secret("old")).unwrap();
    vault.set_session(origin, &secret("new")).unwrap();
    assert!(!vault.forget_session_if(origin, &secret("old")));
    assert_eq!(vault.session(origin).unwrap().expose(), "new");
    assert!(vault.forget_session_if(origin, &secret("new")));
    assert!(vault.session(origin).is_none());
}

#[test]
fn the_revocation_queue_is_bounded_and_persistent() {
    let dir = TempDir::new();
    let vault = TokenVault::new(Box::new(FileTokenStore::new(dir.path())));
    assert!(vault.pending_revocations().is_empty());
    for n in 0..MAX_PENDING_REVOCATIONS + 3 {
        vault
            .queue_revocation(PendingRevocation {
                base_url: "https://a.example:443".to_string(),
                token: secret(&format!("token-{n}")),
                queued_at: n as u64,
            })
            .unwrap();
    }
    let pending = vault.pending_revocations();
    assert_eq!(pending.len(), MAX_PENDING_REVOCATIONS);
    assert_eq!(pending[0].token.expose(), "token-3");

    let restarted = TokenVault::new(Box::new(FileTokenStore::new(dir.path())));
    assert_eq!(restarted.pending_revocations(), pending);
    restarted.retain_revocations(|_| false).unwrap();
    assert!(restarted.pending_revocations().is_empty());
    assert!(!dir.path().join(FileTokenStore::FILE_NAME).exists());
}
