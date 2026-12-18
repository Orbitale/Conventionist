//! Partie pure de `save_file` : le nom proposé vient de l'instance (`Content-Disposition`).

use crate::error::ErrorCode;
use crate::save::{
    decode_content, extension_of, safe_file_name, safe_mime_type, DEFAULT_FILE_NAME,
};

#[test]
fn a_file_name_cannot_aim_at_a_location() {
    for (raw, safe) in [
        ("badges.pdf", "badges.pdf"),
        ("../../.bashrc", "bashrc"),
        ("/etc/passwd", "passwd"),
        ("C:\\Windows\\system32\\evil.exe", "evil.exe"),
        ("..", DEFAULT_FILE_NAME),
        ("", DEFAULT_FILE_NAME),
        ("  .hidden  ", "hidden"),
        ("plan\u{0000}\r\n.png", "plan.png"),
        ("a<b>:c\"d|e?f*.csv", "abcdef.csv"),
        ("programme été 2027.csv", "programme été 2027.csv"),
        ("trailing. . .", "trailing"),
    ] {
        assert_eq!(safe_file_name(raw), safe, "{raw:?}");
    }
    assert_eq!(safe_file_name(&"é".repeat(500)).chars().count(), 120);
}

#[test]
fn extension_and_mime_type_are_simple_tokens() {
    assert_eq!(extension_of("badges.PDF").as_deref(), Some("pdf"));
    assert_eq!(extension_of("archive.tar.gz").as_deref(), Some("gz"));
    assert_eq!(extension_of("no-extension"), None);
    assert_eq!(extension_of(".pdf"), None);
    assert_eq!(extension_of("x.p df"), None);
    assert_eq!(
        safe_mime_type(Some("Application/PDF; charset=binary")).as_deref(),
        Some("application/pdf")
    );
    assert_eq!(
        safe_mime_type(Some("image/svg+xml")).as_deref(),
        Some("image/svg+xml")
    );
    assert_eq!(safe_mime_type(Some("text/html\r\nX: y")), None);
    assert_eq!(safe_mime_type(Some("*/*")), None);
    assert_eq!(safe_mime_type(Some("pdf")), None);
    assert_eq!(safe_mime_type(None), None);
}

#[test]
fn decodes_base64_content_within_the_size_limit() {
    assert_eq!(
        decode_content("iVBORw0KGgo=").unwrap(),
        [0x89, b'P', b'N', b'G', 0x0D, 0x0A, 0x1A, 0x0A]
    );
    assert_eq!(decode_content("").unwrap(), b"");
    assert_eq!(
        decode_content("pas du base64").unwrap_err().code,
        ErrorCode::InvalidParams
    );
    let too_large = "A".repeat(40 * 1024 * 1024);
    assert_eq!(
        decode_content(&too_large).unwrap_err().code,
        ErrorCode::TooLarge
    );
}
