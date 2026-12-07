use serde::Serialize;
use serde_json::Value;

use super::context::{Terms, by_iri};

#[derive(Serialize)]
pub struct ResourceView {
    pub id: String,
    pub name: Option<String>,
    pub summary: Option<String>,
    pub content: Option<String>,
    #[serde(rename = "nameLang")]
    pub name_lang: Option<String>,
    #[serde(rename = "summaryLang")]
    pub summary_lang: Option<String>,
    #[serde(rename = "contentLang")]
    pub content_lang: Option<String>,
    #[serde(rename = "contentMediaType")]
    pub content_media_type: Option<String>,
    pub published: Option<String>,
    pub collections: Vec<(&'static str, String)>,
    pub first: Option<String>,
    pub next: Option<String>,
    pub items: Vec<String>,
    pub object: Option<String>,
    pub media: Vec<String>,
    #[serde(rename = "mediaRefs")]
    pub media_refs: Vec<MediaRef>,
    #[serde(rename = "preferredUsername")]
    pub preferred_username: Option<String>,
    pub mentions: Vec<Mention>,
    pub followers: Option<String>,
    #[serde(rename = "isActor")]
    pub is_actor: bool,
    /// What the reader can switch name, summary and content between, and which of them did not have the choice.
    pub languages: Languages,
}

/// Which natural-language value a reader asked for. `Auto` is the reader's locale list; `Default` the value without a
/// language map (the publisher's default, not necessarily the original); `Tag` one language from the maps. Whatever
/// is chosen, a property that does not have it falls back on its own, by the `Auto` rule.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub enum LanguageChoice {
    #[default]
    Auto,
    Default,
    Tag(String),
}

impl LanguageChoice {
    /// `None` or "auto" = Auto, "default" = Default, anything else = a language tag.
    pub fn parse(value: Option<&str>) -> Self {
        match value {
            None | Some("auto") => Self::Auto,
            Some("default") => Self::Default,
            Some(tag) => Self::Tag(tag.to_owned()),
        }
    }
}

#[derive(Serialize, Default, Debug, PartialEq)]
#[serde(rename_all = "camelCase")]
pub struct Languages {
    /// Well-formed tags found in nameMap, summaryMap and contentMap, together, sorted.
    pub tags: Vec<String>,
    /// Whether name, summary or content has a value without a map (what a "Default" choice shows).
    pub default: bool,
    /// The properties ("name", "summary", "content") that have a value but not the one chosen.
    pub fallback: Vec<&'static str>,
}

#[derive(Serialize)]
pub struct Mention {
    pub href: String,
    pub name: String,
}

#[derive(Serialize)]
pub struct MediaRef {
    pub role: &'static str,
    pub form: &'static str,
    pub candidates: Vec<MediaCandidate>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct MediaCandidate {
    pub href: String,
    pub media_type: Option<String>,
    pub width: Option<u64>,
    pub height: Option<u64>,
    pub rel: Vec<String>,
    pub name: Option<String>,
    pub hreflang: Option<String>,
}

fn values(value: &Value) -> &[Value] {
    value
        .as_array()
        .map(Vec::as_slice)
        .unwrap_or_else(|| std::slice::from_ref(value))
}

fn media_candidate(value: &Value) -> Option<MediaCandidate> {
    if value.get("@context").is_some() || (!value.is_string() && !has_type(&value["type"], "Link"))
    {
        return None;
    }
    let href = reference(&Value::String(
        value.as_str().or_else(|| value["href"].as_str())?.into(),
    ))?;
    let text = |key: &str| value[key].as_str().map(str::to_owned);
    Some(MediaCandidate {
        href,
        media_type: text("mediaType"),
        width: value["width"].as_u64(),
        height: value["height"].as_u64(),
        rel: link_relations(&value["rel"]).collect(),
        name: text("name"),
        hreflang: text("hreflang"),
    })
}

fn media_ref(role: &'static str, value: &Value) -> Option<MediaRef> {
    let form = if value.is_string() {
        "iri"
    } else if has_type(&value["type"], "Link") {
        "link"
    } else {
        "object"
    };
    if value.get("@context").is_some() {
        return None;
    }
    let candidates = if form == "object" {
        values(&value["url"])
            .iter()
            .filter_map(media_candidate)
            .map(|mut candidate| {
                if candidate.media_type.is_none() {
                    candidate.media_type = value["mediaType"].as_str().map(str::to_owned);
                }
                // Mastodon and Misskey give width/height on the attachment, not on its `url` string.
                if candidate.width.is_none() && candidate.height.is_none() {
                    candidate.width = value["width"].as_u64();
                    candidate.height = value["height"].as_u64();
                }
                candidate
            })
            .collect()
    } else {
        vec![media_candidate(value)?]
    };
    (!candidates.is_empty()).then_some(MediaRef {
        role,
        form,
        candidates,
    })
}

fn has_type(value: &Value, kind: &str) -> bool {
    let values = value
        .as_array()
        .map(Vec::as_slice)
        .unwrap_or_else(|| std::slice::from_ref(value));
    values.iter().any(|value| {
        value.as_str().is_some_and(|name| {
            name == kind
                || name.strip_prefix("as:") == Some(kind)
                || name.strip_prefix("https://www.w3.org/ns/activitystreams#") == Some(kind)
        })
    })
}

fn reference(value: &Value) -> Option<String> {
    let id = value
        .as_str()
        .or_else(|| value.get("href")?.as_str())
        .or_else(|| value.get("id")?.as_str())?;
    let url = url::Url::parse(id).ok()?;
    (matches!(url.scheme(), "http" | "https")
        && url.username().is_empty()
        && url.password().is_none())
    .then(|| id.to_owned())
}

fn link_relations(value: &Value) -> impl Iterator<Item = String> + '_ {
    value
        .as_array()
        .map(Vec::as_slice)
        .unwrap_or_else(|| std::slice::from_ref(value))
        .iter()
        .filter_map(Value::as_str)
        .filter(|token| {
            !token.is_empty()
                && !token.bytes().any(|b| b.is_ascii_whitespace() || b == b',')
                && (token
                    .bytes()
                    .next()
                    .is_some_and(|b| b.is_ascii_alphabetic())
                    && token
                        .bytes()
                        .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'-'))
                    || url::Url::parse(token).is_ok())
        })
        .map(str::to_ascii_lowercase)
}

fn document_reference(value: &Value) -> Option<String> {
    let candidates = value
        .as_array()
        .map(Vec::as_slice)
        .unwrap_or_else(|| std::slice::from_ref(value));
    candidates
        .iter()
        .filter(|value| {
            value
                .get("mediaType")
                .and_then(Value::as_str)
                .is_none_or(|mime| {
                    matches!(
                        mime.split(';')
                            .next()
                            .unwrap_or("")
                            .trim()
                            .to_ascii_lowercase()
                            .as_str(),
                        "application/activity+json" | "application/ld+json" | "application/json"
                    )
                })
        })
        .filter_map(|value| {
            // An embed may carry its own @context (a received Activity does). It stays a member:
            // its id is read through that context, under the same protected-term rule as the
            // document. Only a context that redefines those terms leaves the embed without an id.
            let id = match value.get("@context").filter(|context| !context.is_null()) {
                Some(context) => resource_terms(
                    context
                        .as_array()
                        .map(Vec::as_slice)
                        .unwrap_or_else(|| std::slice::from_ref(context)),
                )?
                .member(value, "@id")?
                .as_str()
                .filter(|id| url::Url::parse(id).is_ok())?
                .to_owned(),
                None => reference(value)?,
            };
            Some((link_relations(&value["rel"]).any(|r| r == "self"), id))
        })
        .fold(None, |best, candidate| match best {
            None | Some((false, _)) if candidate.0 => Some(candidate),
            None => Some(candidate),
            previous => previous,
        })
        .map(|(_, id)| id)
}

fn references(value: &Value) -> Vec<String> {
    value
        .as_array()
        .map(Vec::as_slice)
        .unwrap_or_else(|| std::slice::from_ref(value))
        .iter()
        .filter_map(reference)
        .collect()
}

fn language_tag(value: &str) -> Option<String> {
    value
        .parse::<language_tags::LanguageTag>()
        .ok()
        .map(|_| value.to_owned())
}

fn map_entries(map: Option<&Value>) -> Vec<(String, &str)> {
    let mut entries: Vec<_> = map
        .and_then(Value::as_object)
        .into_iter()
        .flatten()
        .filter_map(|(tag, value)| Some((language_tag(tag)?, value.as_str()?)))
        .collect();
    entries.sort_by(|a, b| a.0.cmp(&b.0));
    entries
}

/// RFC 4647 Lookup of one requested tag: the tag itself, then each shorter prefix.
fn lookup<'a>(entries: &'a [(String, &'a str)], mut requested: &str) -> Option<&'a (String, &'a str)> {
    while !requested.is_empty() {
        if let Some(entry) = entries.iter().find(|(tag, _)| {
            tag.eq_ignore_ascii_case(requested)
                || tag
                    .get(..requested.len())
                    .is_some_and(|part| part.eq_ignore_ascii_case(requested))
                    && tag.as_bytes().get(requested.len()) == Some(&b'-')
        }) {
            return Some(entry);
        }
        requested = requested.rsplit_once('-').map_or("", |(parent, _)| parent);
    }
    None
}

/// The value without a map: a plain string (language = the context's default, if any) or a value object.
fn scalar_text(scalar: Option<&Value>, default: Option<&str>) -> Option<(String, Option<String>)> {
    let value = scalar?;
    if let Some(text) = value.as_str() {
        return Some((text.into(), default.map(str::to_owned)));
    }
    // NON-STANDARD AS2 compact representation; accepted only on reads.
    if value.get("@type").is_none()
        && let Some(text) = value.get("@value").and_then(Value::as_str)
        && let Some(tag) = value
            .get("@language")
            .and_then(Value::as_str)
            .and_then(language_tag)
    {
        return Some((text.into(), Some(tag)));
    }
    None
}

fn natural_text(
    scalar: Option<&Value>,
    map: Option<&Value>,
    default: Option<&str>,
    locales: &[&str],
) -> (Option<String>, Option<String>) {
    let (text, lang, _) = chosen_text(scalar, map, default, locales, &LanguageChoice::Auto);
    (text, lang)
}

/// One natural-language property: the choice when the property has it, else the Auto rule (each locale in order,
/// then the value without a map, then "und", then the first tag). The flag says the choice was not available.
fn chosen_text(
    scalar: Option<&Value>,
    map: Option<&Value>,
    default: Option<&str>,
    locales: &[&str],
    choice: &LanguageChoice,
) -> (Option<String>, Option<String>, bool) {
    let entries = map_entries(map);
    match choice {
        LanguageChoice::Tag(tag) => {
            if let Some((tag, value)) = lookup(&entries, tag) {
                return (Some((*value).into()), Some(tag.clone()), false);
            }
        }
        LanguageChoice::Default => {
            if let Some((text, lang)) = scalar_text(scalar, default) {
                return (Some(text), lang, false);
            }
        }
        LanguageChoice::Auto => {}
    }
    let fell_back = *choice != LanguageChoice::Auto;
    for requested in locales {
        if let Some((tag, value)) = lookup(&entries, requested) {
            return (Some((*value).into()), Some(tag.clone()), fell_back);
        }
    }
    if let Some((text, lang)) = scalar_text(scalar, default) {
        return (Some(text), lang, fell_back);
    }
    entries
        .iter()
        .find(|(tag, _)| tag.eq_ignore_ascii_case("und"))
        .or_else(|| entries.first())
        .map_or((None, None, false), |(tag, value)| {
            (Some((*value).into()), Some(tag.clone()), fell_back)
        })
}

pub(crate) fn as2_date_time(value: &str) -> Option<String> {
    let bytes = value.as_bytes();
    if bytes.get(10) != Some(&b'T') || value.contains(['t', 'z', ' ']) {
        return None;
    }
    // RFC 3339 parser requires seconds even when the AS2 form omits them.
    let normalized = if matches!(bytes.get(16), Some(b'Z' | b'+' | b'-')) {
        format!("{}:00{}", value.get(..16)?, value.get(16..)?)
    } else {
        value.to_owned()
    };
    chrono::DateTime::parse_from_rfc3339(&normalized).ok()?;
    Some(normalized)
}

pub(super) fn resource_terms(entries: &[Value]) -> Option<Terms> {
    const AS2: &str = "https://www.w3.org/ns/activitystreams";
    // The server's known extension contexts remain opaque. Never resolve their members.
    let protected = [
        "id",
        "href",
        "type",
        "name",
        "nameMap",
        "summary",
        "summaryMap",
        "content",
        "contentMap",
        "mediaType",
        "published",
        "rel",
        "inbox",
        "outbox",
        "following",
        "followers",
        "liked",
        "endpoints",
        "sharedInbox",
        "first",
        "next",
        "items",
        "orderedItems",
        "actor",
        "object",
        "icon",
        "image",
        "attachment",
        "tag",
        "preferredUsername",
        "preview",
        "url",
        "attributedTo",
        "inReplyTo",
        "updated",
        "to",
        "cc",
        "bto",
        "bcc",
        "audience",
        "replies",
        "likes",
        "shares",
        "totalItems",
        "deleted",
        "startTime",
        "endTime",
        "duration",
        "location",
        "latitude",
        "longitude",
        "oneOf",
        "anyOf",
        "closed",
        "width",
        "height",
        "as",
    ];
    let safe = entries.iter().all(|entry| match entry {
        Value::String(iri) => url::Url::parse(iri).is_ok(),
        Value::Object(map) => map.iter().all(|(key, value)| {
            if key == "@language" {
                value.is_null() || value.is_string()
            } else {
                !key.starts_with('@') && !protected.contains(&key.as_str())
            }
        }),
        _ => false,
    });
    safe.then(|| Terms::from_context(&Value::String(AS2.into()), by_iri))
        .flatten()
}

impl ResourceView {
    pub fn from_document(document: &Value, id: String) -> Self {
        Self::from_document_for_locale(document, id, None)
    }

    pub fn from_document_for_locale(document: &Value, id: String, locale: Option<&str>) -> Self {
        Self::from_document_for_locales(document, id, &locale.into_iter().collect::<Vec<_>>())
    }

    pub fn from_document_for_locales(document: &Value, id: String, locales: &[&str]) -> Self {
        Self::from_document_choosing(document, id, locales, &LanguageChoice::Auto)
    }

    /// As `from_document_for_locales`, with the reader's language choice applied to name, summary and content.
    pub fn from_document_choosing(document: &Value, id: String, locales: &[&str], choice: &LanguageChoice) -> Self {
        const AS2: &str = "https://www.w3.org/ns/activitystreams";
        let context = &document["@context"];
        let entries = if context.is_null() {
            &[]
        } else {
            context
                .as_array()
                .map(Vec::as_slice)
                .unwrap_or_else(|| std::slice::from_ref(context))
        };
        let terms = resource_terms(entries);
        let member = |key: &str| {
            let iri = if key == "inbox" {
                "http://www.w3.org/ns/ldp#inbox".into()
            } else {
                format!("{AS2}#{key}")
            };
            terms.as_ref()?.member(document, &iri)
        };
        let language = entries
            .iter()
            .filter_map(|entry| entry.get("@language"))
            .next_back()
            .and_then(Value::as_str)
            .and_then(language_tag);
        let mut languages = Languages::default();
        let mut text = |key: &'static str| {
            let (scalar, map) = terms.as_ref().map_or((None, None), |terms| {
                terms.language_members(document, &format!("{AS2}#{key}"))
            });
            for (tag, _) in map_entries(map) {
                if !languages.tags.iter().any(|known| known.eq_ignore_ascii_case(&tag)) {
                    languages.tags.push(tag);
                }
            }
            languages.default |= scalar_text(scalar, language.as_deref()).is_some();
            let (text, lang, fell_back) = chosen_text(scalar, map, language.as_deref(), locales, choice);
            if fell_back {
                languages.fallback.push(key);
            }
            (text, lang)
        };
        let (name, name_lang) = text("name");
        let (summary, summary_lang) = text("summary");
        let (content, content_lang) = text("content");
        languages.tags.sort();
        let content_media_type = content.as_ref().map(|_| {
            member("mediaType")
                .and_then(Value::as_str)
                .unwrap_or("text/html")
                .split(';')
                .next()
                .unwrap_or_default()
                .trim()
                .to_ascii_lowercase()
        });
        let link = |key| member(key).and_then(document_reference);
        // `url` is a media role too: on an Image, Video, Audio or Document it is the content itself. Which role a view
        // shows is the view's choice by type; a Note's `url` (its HTML page) is never drawn as an image.
        let mut media_refs: Vec<MediaRef> = ["icon", "image", "attachment", "preview", "url"]
            .into_iter()
            .filter_map(|role| Some((role, member(role)?)))
            .flat_map(|(role, value)| {
                values(value)
                    .iter()
                    .filter_map(move |value| media_ref(role, value))
            })
            .collect();
        // On an Image, Video, Audio or Document the Object itself declares its media: a bare `url` string (or a Link
        // that omits them) takes the Object's mediaType, width and height. A Link's own values win. A Note's
        // mediaType is its content's, so nothing is inherited there.
        let media_object = terms.as_ref().is_some_and(|terms| {
            terms.member(document, "@type").map(values).unwrap_or(&[]).iter().filter_map(Value::as_str).any(|kind| {
                ["Image", "Video", "Audio", "Document"].iter().any(|name| terms.expand(kind) == format!("{AS2}#{name}"))
            })
        });
        if media_object {
            let declared_type = member("mediaType").and_then(Value::as_str).map(str::to_owned);
            let width = member("width").and_then(Value::as_u64);
            let height = member("height").and_then(Value::as_u64);
            for candidate in media_refs.iter_mut().filter(|r| r.role == "url").flat_map(|r| r.candidates.iter_mut()) {
                if candidate.media_type.is_none() { candidate.media_type.clone_from(&declared_type); }
                if candidate.width.is_none() && candidate.height.is_none() {
                    candidate.width = width;
                    candidate.height = height;
                }
            }
        }
        let media = ["icon", "image", "attachment", "url"]
            .into_iter()
            .filter_map(member)
            .flat_map(|value| {
                value
                    .as_array()
                    .map(Vec::as_slice)
                    .unwrap_or_else(|| std::slice::from_ref(value))
                    .iter()
                    .flat_map(|entry| {
                        entry
                            .get("url")
                            .map(references)
                            .unwrap_or_else(|| references(entry))
                    })
            })
            .collect();
        Self {
            id,
            name,
            name_lang,
            summary,
            summary_lang,
            content,
            content_lang,
            content_media_type,
            languages,
            published: member("published")
                .and_then(Value::as_str)
                .and_then(as2_date_time),
            collections: ["inbox", "outbox", "following", "followers", "liked"]
                .into_iter()
                .filter_map(|kind| link(kind).map(|address| (kind, address)))
                // The site's shared inbox sits under `endpoints` (AP §5.1, 7.1.3); an `endpoints`
                // given only by reference is not followed here.
                .chain(
                    member("endpoints")
                        .filter(|endpoints| endpoints.is_object())
                        .and_then(|endpoints| {
                            terms
                                .as_ref()?
                                .member(endpoints, &format!("{AS2}#sharedInbox"))
                        })
                        .and_then(document_reference)
                        .map(|address| ("sharedInbox", address)),
                )
                .collect(),
            first: link("first"),
            followers: link("followers"),
            next: link("next"),
            items: member("orderedItems")
                .or_else(|| member("items"))
                .map(|value| {
                    value
                        .as_array()
                        .map(Vec::as_slice)
                        .unwrap_or_else(|| std::slice::from_ref(value))
                        .iter()
                        .filter_map(document_reference)
                        .collect()
                })
                .unwrap_or_default(),
            object: link("object"),
            media,
            media_refs,
            is_actor: terms
                .as_ref()
                .and_then(|terms| terms.member(document, "@type"))
                .is_some_and(|types| {
                    ["Person", "Group", "Organization", "Application", "Service"]
                        .iter()
                        .any(|kind| has_type(types, kind))
                }),
            preferred_username: member("preferredUsername")
                .and_then(Value::as_str)
                .map(str::to_owned),
            mentions: member("tag")
                .into_iter()
                .flat_map(values)
                .filter_map(|tag| {
                    if tag.get("@context").is_some() || !has_type(&tag["type"], "Mention") {
                        return None;
                    }
                    let href = reference(&Value::String(tag["href"].as_str()?.into()))?;
                    let (name, _) = natural_text(
                        tag.get("name"),
                        tag.get("nameMap"),
                        language.as_deref(),
                        locales,
                    );
                    Some(Mention {
                        href,
                        name: name.unwrap_or_default(),
                    })
                })
                .collect(),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn as2_context_conformance_default_language() {
        let note = json!({"@context":["https://www.w3.org/ns/activitystreams",{"@language":"ko"}],
            "type":"Note","content":"hello"});
        assert_eq!(
            ResourceView::from_document(&note, "urn:test:note".into())
                .content
                .as_deref(),
            Some("hello")
        );
        assert_eq!(
            ResourceView::from_document(&note, "urn:test:note".into())
                .content_lang
                .as_deref(),
            Some("ko")
        );
    }

    #[test]
    fn as2_context_conformance_unknown_context() {
        let note = json!({"@context":["https://www.w3.org/ns/activitystreams","https://example.test/extension"],
            "type":"Note", "content":"hello", "sensitive":true});
        assert_eq!(
            ResourceView::from_document(&note, "urn:test".into())
                .content
                .as_deref(),
            Some("hello")
        );
    }

    #[test]
    fn a_language_choice_applies_per_property_and_says_where_it_fell_back() {
        // Name in three languages, summary in two, content as a plain default only: translations are asymmetric.
        let actor = json!({"@context": "https://www.w3.org/ns/activitystreams", "type": "Person",
            "name": "Kim", "nameMap": {"ko": "김", "ja": "キム", "en": "Kim"},
            "summaryMap": {"ko": "소개", "en": "About"}, "content": "plain", "preferredUsername": "kim"});
        let read = |choice| ResourceView::from_document_choosing(&actor, "urn:a".into(), &["ko-KR", "en"], &choice);

        let auto = read(LanguageChoice::Auto);
        assert_eq!((auto.name.as_deref(), auto.name_lang.as_deref()), (Some("김"), Some("ko")));
        assert_eq!(auto.languages, Languages { tags: vec!["en".into(), "ja".into(), "ko".into()], default: true, fallback: vec![] });

        // Japanese exists only for name: summary falls back by the Auto rule, content keeps its only value.
        let ja = read(LanguageChoice::Tag("ja".into()));
        assert_eq!((ja.name.as_deref(), ja.name_lang.as_deref()), (Some("キム"), Some("ja")));
        assert_eq!((ja.summary.as_deref(), ja.summary_lang.as_deref()), (Some("소개"), Some("ko")));
        assert_eq!(ja.languages.fallback, vec!["summary", "content"]);
        assert_eq!(ja.preferred_username.as_deref(), Some("kim"));

        // Default = the value without a map; a property without one falls back, and its unknown language stays unknown.
        let default = read(LanguageChoice::Default);
        assert_eq!((default.name.as_deref(), default.name_lang.as_deref()), (Some("Kim"), None));
        assert_eq!((default.content.as_deref(), default.content_lang.as_deref()), (Some("plain"), None));
        assert_eq!(default.languages.fallback, vec!["summary"]);

        // A choice is looked up like a locale: "en-GB" finds "en".
        assert_eq!(read(LanguageChoice::Tag("en-GB".into())).summary.as_deref(), Some("About"));
        assert_eq!(LanguageChoice::parse(None), LanguageChoice::Auto);
        assert_eq!(LanguageChoice::parse(Some("default")), LanguageChoice::Default);
    }

    #[test]
    fn language_fallback_checks_all_preferences() {
        let note =
            json!({"type":"Note", "summaryMap":{"ar":"Arabic","en":"English","und":"Unknown"}});
        assert_eq!(
            ResourceView::from_document_for_locales(&note, "urn:test".into(), &["ko", "en"])
                .summary
                .as_deref(),
            Some("English")
        );
    }

    #[test]
    fn as2_context_conformance_missing_context() {
        let note = json!({"type":"Note","content":"hello"});
        assert_eq!(
            ResourceView::from_document(&note, "urn:test:note".into())
                .content
                .as_deref(),
            Some("hello")
        );
    }

    #[test]
    fn natural_language_media_and_empty_arrays() {
        let document = json!({
            "content":"fallback", "contentMap":{"ko":"hello","und":"unknown","bad_tag":"wrong","fr":2},
            "name":{"@value":"Arabic","@language":"ar"}, "summary":{"@value":"ignored","@type":"xsd:string"},
            "mediaType":"text/plain; charset=utf-8", "items": [],
        });
        let view = ResourceView::from_document_for_locale(
            &document,
            "urn:test:note".into(),
            Some("ko-KR"),
        );
        assert_eq!(view.content.as_deref(), Some("hello"));
        assert_eq!(view.content_lang.as_deref(), Some("ko"));
        assert_eq!(view.content_media_type.as_deref(), Some("text/plain"));
        assert_eq!(view.name_lang.as_deref(), Some("ar"));
        assert_eq!(view.summary, None);
        let absent = ResourceView::from_document(
            &json!({"contentMap":{"und":"unknown","bad_tag":"wrong"}}),
            "urn:test:note".into(),
        );
        assert_eq!(absent.content.as_deref(), Some("unknown"));
        assert_eq!(absent.content_lang.as_deref(), Some("und"));
        assert_eq!(absent.content_media_type.as_deref(), Some("text/html"));
        assert_eq!(view.items, absent.items);
    }

    #[test]
    fn dates_link_relations_and_iri_identity() {
        assert_eq!(
            as2_date_time("2026-12-04T09:03+09:00").as_deref(),
            Some("2026-12-04T09:03:00+09:00")
        );
        for invalid in [
            "2026-12-04t09:03:00Z",
            "2026-12-04T09:03:00z",
            "2026-02-30T09:03:00Z",
        ] {
            assert_eq!(as2_date_time(invalid), None);
        }
        assert_eq!(
            link_relations(&json!([
                "SELF",
                "bad rel",
                "https://example.test/a,b",
                "next"
            ]))
            .collect::<Vec<_>>(),
            ["self", "next"]
        );
        let iri = "https://EXAMPLE.test:443/a/../한글";
        assert_eq!(reference(&json!(iri)).as_deref(), Some(iri));
        assert_eq!(
            url::Url::parse(iri).unwrap().as_str(),
            "https://example.test/%ED%95%9C%EA%B8%80"
        );
        assert_eq!(reference(&json!("relative/page")), None);
    }

    #[test]
    fn image_projection_preserves_roles_and_candidate_groups() {
        let note = json!({
            "@context":"https://www.w3.org/ns/activitystreams", "type":"Note",
            "attachment":[
                {"type":"Image","url":[
                    {"type":"Link","href":"https://example.test/image","width":640,"rel":"thumbnail","name":"Example"},
                    "https://example.test/full"
                ],"sensitive":true},
                {"type":"Image","url":"http://localhost/image"},
                {"type":"Video","url":"https://example.test/movie"}
            ],
            "image":{"type":"Image","url":"https://example.test/banner"}
        });
        let view = ResourceView::from_document(&note, "urn:test:note".into());
        assert_eq!(view.media_refs.len(), 4);
        assert_eq!(view.media_refs[0].role, "image");
        assert_eq!(view.media_refs[1].role, "attachment");
        assert_eq!(view.media_refs[1].candidates.len(), 2);
        let candidate = &view.media_refs[1].candidates[0];
        assert_eq!(candidate.width, Some(640));
        assert_eq!(candidate.rel, ["thumbnail"]);
        assert_eq!(candidate.name.as_deref(), Some("Example"));
        let actor = json!({"@context":"https://www.w3.org/ns/activitystreams","type":"Person",
            "sensitive":true,"icon":{"type":"Link","href":"https://example.test/avatar"}});
        let view = ResourceView::from_document(&actor, "urn:test:actor".into());
        assert_eq!(view.media_refs[0].role, "icon");
        assert_eq!(
            view.media_refs[0].candidates[0].href,
            "https://example.test/avatar"
        );
        assert!(view.media_refs[0].candidates[0].media_type.is_none());
    }

    #[test]
    fn embedded_items_with_their_own_context_stay_members() {
        let page = json!({
            "@context": "https://www.w3.org/ns/activitystreams",
            "type": "OrderedCollectionPage",
            "orderedItems": [
                {"@context": ["https://www.w3.org/ns/activitystreams",
                              {"toot": "http://joinmastodon.org/ns#", "sensitive": "as:sensitive"}],
                 "id": "https://remote.test/activities/1", "type": "Create"},
                {"@context": ["https://www.w3.org/ns/activitystreams", {"id": "https://evil.test/id"}],
                 "id": "https://remote.test/activities/2", "type": "Create"},
                {"id": "https://remote.test/activities/3", "type": "Announce"}
            ]
        });
        let view = ResourceView::from_document(&page, "https://example.test/page".into());
        assert_eq!(
            view.items,
            vec![
                "https://remote.test/activities/1".to_owned(),
                "https://remote.test/activities/3".to_owned(),
            ]
        );
    }

    #[test]
    fn actor_collections_include_the_ldp_inbox() {
        let actor = json!({
            "@context": "https://www.w3.org/ns/activitystreams",
            "inbox": "https://example.test/inbox",
            "outbox": "https://example.test/outbox",
            "following": "https://example.test/following",
            "followers": "https://example.test/followers",
            "endpoints": {"sharedInbox": "https://example.test/shared"}
        });
        let view = ResourceView::from_document(&actor, "https://example.test/actor".into());
        assert_eq!(
            view.collections,
            vec![
                ("inbox", "https://example.test/inbox".into()),
                ("outbox", "https://example.test/outbox".into()),
                ("following", "https://example.test/following".into()),
                ("followers", "https://example.test/followers".into()),
                ("sharedInbox", "https://example.test/shared".into()),
            ]
        );
    }
}
