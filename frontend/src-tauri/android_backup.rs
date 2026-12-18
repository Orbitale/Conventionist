// Garde de publication Android (SEC-11, SEC-15), partagée par `build.rs` et les tests.
//
// `gen/android` n'est pas versionné : rien ne garantit que `scripts/android-post-init.mjs` a été
// lancé. Une application publiée sans ces réglages laisserait le système copier le cache hors ligne
// (données personnelles) dans une sauvegarde ou vers un autre appareil.

const DOMAINS: [&str; 5] = ["root", "file", "database", "sharedpref", "external"];

fn without_comments(xml: &str) -> String {
    let mut out = String::new();
    let mut rest = xml;
    while let Some(start) = rest.find("<!--") {
        out.push_str(&rest[..start]);
        rest = rest[start..]
            .find("-->")
            .map_or("", |end| &rest[start + end + 3..]);
    }
    out.push_str(rest);
    out
}

/// Contenu de la première balise ouvrante `name`, sans ses chevrons.
fn opening_tag<'a>(xml: &'a str, name: &str) -> Option<&'a str> {
    let marker = format!("<{name}");
    let start = xml
        .match_indices(&marker)
        .map(|(at, _)| at + marker.len())
        .find(|at| xml[*at..].starts_with(|c: char| c.is_whitespace() || c == '>'))?;
    let end = xml[start..].find('>')?;
    Some(&xml[start..start + end])
}

fn has_attribute(tag: &str, name: &str, value: &str) -> bool {
    tag.split_whitespace()
        .any(|part| part.trim_end_matches('/') == format!("{name}=\"{value}\""))
}

/// Ce qui manque pour que rien ne quitte l'appareil ; vide si la protection est complète.
pub fn backup_errors(manifest: &str, rules: &str) -> Vec<String> {
    let mut errors = Vec::new();
    let manifest = without_comments(manifest);
    let application = opening_tag(&manifest, "application").unwrap_or("");
    for (name, value) in [
        ("android:allowBackup", "false"),
        ("android:fullBackupContent", "false"),
        ("android:dataExtractionRules", "@xml/data_extraction_rules"),
    ] {
        if !has_attribute(application, name, value) {
            errors.push(format!("AndroidManifest.xml : {name}=\"{value}\" absent"));
        }
    }
    let rules = without_comments(rules);
    if rules.contains("<include") {
        errors.push("data_extraction_rules.xml : <include> interdit".to_string());
    }
    for section in ["cloud-backup", "device-transfer"] {
        let content = rules
            .split_once(&format!("<{section}>"))
            .and_then(|(_, rest)| rest.split_once(&format!("</{section}>")))
            .map_or("", |(content, _)| content);
        for domain in DOMAINS {
            let excluded = content.split("<exclude").skip(1).any(|tag| {
                let tag = tag.split('>').next().unwrap_or("");
                has_attribute(tag, "domain", domain) && has_attribute(tag, "path", ".")
            });
            if !excluded {
                errors.push(format!(
                    "data_extraction_rules.xml : {section} n'exclut pas « {domain} »"
                ));
            }
        }
    }
    errors
}
