//! Port of `src/lib/backend/slug.ts` (Gedmo `Slug(fields: [name])`, BR-005).

use unicode_normalization::UnicodeNormalization;

/// Lowercase ASCII, accents removed, every run of other characters → `-`, trimmed of dashes; an
/// empty result becomes `n-a` (Gedmo's default); at most 240 characters.
pub fn slugify(text: &str) -> String {
    let decomposed: String = text
        .nfkd()
        .filter(|c| !('\u{0300}'..='\u{036f}').contains(c))
        .collect();
    let replaced = decomposed
        .replace(['æ', 'Æ'], "ae")
        .replace(['œ', 'Œ'], "oe")
        .replace('ß', "ss")
        .to_lowercase();
    let mut slug = String::new();
    let mut dash = false;
    for c in replaced.chars() {
        if c.is_ascii_lowercase() || c.is_ascii_digit() {
            if dash && !slug.is_empty() {
                slug.push('-');
            }
            dash = false;
            slug.push(c);
        } else {
            dash = true;
        }
    }
    if slug.is_empty() {
        return "n-a".to_string();
    }
    let truncated: String = slug.chars().take(240).collect();
    truncated.trim_end_matches('-').to_string()
}

/// First of `base`, `base-1`, `base-2`... for which `exists` is false (Gedmo unique slugs).
pub fn unique_slug<E>(
    base: &str,
    mut exists: impl FnMut(&str) -> Result<bool, E>,
) -> Result<String, E> {
    let mut candidate = base.to_string();
    let mut i = 1;
    while exists(&candidate)? {
        candidate = format!("{base}-{i}");
        i += 1;
    }
    Ok(candidate)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn slugify_like_the_ts_backend() {
        for (name, slug) in [
            ("TDC 2025", "tdc-2025"),
            ("Custom event", "custom-event"),
            ("  Évènement à Noël !  ", "evenement-a-noel"),
            ("Cœur & Æther", "coeur-aether"),
            ("***", "n-a"),
        ] {
            assert_eq!(slugify(name), slug, "{name}");
        }
    }

    #[test]
    fn unique_slugs() {
        let taken = ["tdc", "tdc-1"];
        assert_eq!(
            unique_slug::<()>("tdc", |s| Ok(taken.contains(&s))).unwrap(),
            "tdc-2"
        );
        assert_eq!(
            unique_slug::<()>("other", |s| Ok(taken.contains(&s))).unwrap(),
            "other"
        );
    }
}
