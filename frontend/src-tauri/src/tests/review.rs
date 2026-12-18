//! Revue de sécurité indépendante (docs/reviews/security-client.md). Chaque test énonce le
//! comportement ATTENDU : il échoue tant que le défaut existe.

use crate::instance_info::inert_text;
use crate::save::safe_file_name;

/// CLI-09 : le nom vient de l'instance ; `rapport<RLO>fdp.exe` s'affiche « rapportexe.pdf ».
#[test]
fn a_file_name_cannot_disguise_its_extension() {
    for invisible in ['\u{202E}', '\u{2066}', '\u{200B}', '\u{200F}', '\u{061C}'] {
        let name = safe_file_name(&format!("rapport{invisible}fdp.exe"));
        assert!(!name.contains(invisible), "{name:?}");
    }
}

/// CLI-09 : même règle pour le nom de l'instance affiché avant l'enregistrement.
#[test]
fn an_instance_name_carries_no_bidi_mark() {
    let name = inert_text("Asso\u{061C}ciation", 80);
    assert!(!name.contains('\u{061C}'), "{name:?}");
}

#[path = "../../android_backup.rs"]
mod android_backup;

const MANIFEST: &str = r#"<manifest>
    <application
        android:allowBackup="false"
        android:fullBackupContent="false"
        android:dataExtractionRules="@xml/data_extraction_rules"
        android:label="@string/app_name">
    </application>
</manifest>"#;

fn rules() -> String {
    let excludes: String = ["root", "file", "database", "sharedpref", "external"]
        .iter()
        .map(|domain| format!("<exclude domain=\"{domain}\" path=\".\" />\n"))
        .collect();
    format!("<data-extraction-rules><cloud-backup>{excludes}</cloud-backup><device-transfer>{excludes}</device-transfer></data-extraction-rules>")
}

/// SEC-11, SEC-15 : `build.rs` refuse une application Android publiée que le système sauvegarderait.
#[test]
fn an_android_release_must_disable_every_backup() {
    let errors = |manifest: &str, rules: &str| android_backup::backup_errors(manifest, rules).len();
    assert_eq!(errors(MANIFEST, &rules()), 0);

    assert_eq!(errors("", ""), 13);
    assert_eq!(errors(&MANIFEST.replacen("false", "true", 1), &rules()), 1);
    let commented = MANIFEST.replace(
        "<application",
        "<!-- <application android:allowBackup=\"false\"> --><application",
    );
    let commented = commented.replacen("\n        android:allowBackup=\"false\"", "", 1);
    assert_eq!(errors(&commented, &rules()), 1);
    assert_eq!(
        errors(
            MANIFEST,
            &rules().replacen("domain=\"database\"", "domain=\"x\"", 1)
        ),
        1
    );
    assert_eq!(
        errors(
            MANIFEST,
            &rules().replace("</cloud-backup>", "<include /></cloud-backup>")
        ),
        1
    );
}
