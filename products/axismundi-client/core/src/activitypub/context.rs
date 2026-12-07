//! Pinned term tables for known contexts, not a general JSON-LD processor.
use std::{collections::BTreeMap, sync::LazyLock};

use serde::Deserialize;
use serde_json::Value;

const AS2: &str = include_str!("context/www.w3.org/ns/activitystreams.jsonld");
const MANIFEST: &str = include_str!("context/manifest.json");

#[derive(Deserialize)]
struct Entry {
    iri: String,
    aliases: Vec<String>,
    file: String,
}

static ENTRIES: LazyLock<Vec<Entry>> =
    LazyLock::new(|| serde_json::from_str(MANIFEST).expect("embedded context manifest"));

fn embedded(file: &str) -> Option<&'static str> {
    match file {
        "www.w3.org/ns/activitystreams.jsonld" => Some(AS2),
        "schemas/activitypub/session/1.jsonld" => Some(super::pre_fep::session::SESSION_CONTEXT),
        _ => None,
    }
}

pub(crate) fn by_iri(iri: &str) -> Option<&'static str> {
    ENTRIES
        .iter()
        .find(|entry| entry.iri == iri || entry.aliases.iter().any(|alias| alias == iri))
        .and_then(|entry| embedded(&entry.file))
}

#[derive(Default)]
pub(crate) struct Terms(BTreeMap<String, String>, std::collections::BTreeSet<String>);

impl Terms {
    pub(crate) fn from_context(
        context: &Value,
        lookup: impl Fn(&str) -> Option<&'static str>,
    ) -> Option<Self> {
        let values = context
            .as_array()
            .map(Vec::as_slice)
            .unwrap_or_else(|| std::slice::from_ref(context));
        if values.is_empty() {
            return None;
        }
        let mut terms = Self::default();
        for value in values {
            let source: Value = serde_json::from_str(lookup(value.as_str()?)?).ok()?;
            let definitions = source.get("@context")?.as_object()?;
            for (term, definition) in definitions {
                let Some(reference) = definition
                    .as_str()
                    .or_else(|| definition.get("@id").and_then(Value::as_str))
                else {
                    continue;
                };
                let iri = reference
                    .split_once(':')
                    .and_then(|(prefix, suffix)| {
                        let base = definitions.get(prefix)?.as_str()?;
                        Some(format!("{base}{suffix}"))
                    })
                    .unwrap_or_else(|| reference.to_owned());
                terms.0.insert(term.clone(), iri);
                if definition.get("@container").and_then(Value::as_str) == Some("@language") {
                    terms.1.insert(term.clone());
                } else {
                    terms.1.remove(term);
                }
            }
        }
        Some(terms)
    }

    /// Expand a term or compact IRI used as a value (`type`, an `@id`-typed value such as `as:Public`).
    pub(crate) fn expand(&self, value: &str) -> String {
        if let Some(iri) = self.0.get(value) {
            return iri.clone();
        }
        value
            .split_once(':')
            .and_then(|(prefix, suffix)| Some(format!("{}{suffix}", self.0.get(prefix)?)))
            .unwrap_or_else(|| value.to_owned())
    }

    /// What a document key means: its IRI through the pinned terms, a compact IRI with a known prefix, or an absolute
    /// IRI as written. `None` when none of those applies (a JSON-LD processor drops such a key).
    pub(crate) fn resolve(&self, key: &str) -> Option<String> {
        if let Some(iri) = self.0.get(key) {
            return Some(iri.clone());
        }
        let (prefix, suffix) = key.split_once(':')?;
        if let Some(base) = self.0.get(prefix) {
            return Some(format!("{base}{suffix}"));
        }
        // An absolute IRI names itself; a bare `word:thing` with an unknown prefix is not one.
        (suffix.starts_with("//") && url::Url::parse(key).is_ok()).then(|| key.to_owned())
    }

    pub(crate) fn is_language_map(&self, key: &str) -> bool {
        self.1.contains(key)
    }

    pub(crate) fn member<'a>(&self, doc: &'a Value, iri: &str) -> Option<&'a Value> {
        let mut values = doc.as_object()?.iter().filter_map(|(term, value)| {
            (self.0.get(term).map(String::as_str).unwrap_or(term) == iri).then_some(value)
        });
        let value = values.next()?;
        // A compact term and its expanded IRI cannot compete for one Session field.
        values.next().is_none().then_some(value)
    }

    pub(crate) fn language_members<'a>(
        &self,
        doc: &'a Value,
        iri: &str,
    ) -> (Option<&'a Value>, Option<&'a Value>) {
        let unique = |language_map| {
            let mut values = doc.as_object()?.iter().filter_map(|(term, value)| {
                (self.0.get(term).map(String::as_str).unwrap_or(term) == iri
                    && self.1.contains(term) == language_map)
                    .then_some(value)
            });
            let first = values.next()?;
            values.next().is_none().then_some(first)
        };
        (unique(false), unique(true))
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn bundled_context_bytes_match_the_manifest() {
        let manifest: Value = serde_json::from_str(MANIFEST).unwrap();
        for record in manifest.as_array().unwrap() {
            let bytes = embedded(record["file"].as_str().unwrap())
                .unwrap()
                .as_bytes();
            let digest = ring::digest::digest(&ring::digest::SHA256, bytes);
            let hex: String = digest
                .as_ref()
                .iter()
                .map(|byte| format!("{byte:02x}"))
                .collect();
            assert_eq!(record["sha256"], hex);
            assert_eq!(
                by_iri(record["iri"].as_str().unwrap()),
                std::str::from_utf8(bytes).ok()
            );
            for alias in record["aliases"].as_array().unwrap() {
                assert_eq!(
                    by_iri(alias.as_str().unwrap()),
                    std::str::from_utf8(bytes).ok()
                );
            }
        }
        assert!(by_iri("https://www.w3.org/ns/activitystreams/").is_none());
    }
}
