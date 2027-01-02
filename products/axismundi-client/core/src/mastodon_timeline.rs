//! Reading on the Mastodon API: the home timeline, one status and its thread, and the account's
//! reading preferences (docs/DESIGN-MASTODON-CONNECTION.md).
//!
//! These are Mastodon REST entities (`Status`, `MediaAttachment`), plain JSON, not ActivityStreams:
//! nothing here goes through the ActivityPub reader, and the hiding rules are Mastodon's own
//! (`spoiler_text` folds the text, `sensitive` hides the media, the account's
//! `reading:expand:*` preferences decide the starting state).

use serde::Serialize;
use serde_json::Value;

use crate::Error;
use crate::mastodon::Client;
use crate::mastodon_admin::{Page, count, flag, id, plain_text, some, text};

/// Mastodon's default page size for timelines (it allows up to 40).
const PAGE: &str = "20";

/// Who wrote or boosted a status.
#[derive(Clone, Debug, Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Author {
    pub id: String,
    /// `user` for a local account, `user@domain` for a remote one.
    pub acct: String,
    /// The local name, what Mastodon web shows when `display_name` is empty.
    pub username: String,
    pub display_name: String,
    pub avatar: Option<String>,
    pub url: Option<String>,
    pub bot: bool,
    /// What Mastodon web's account row shows under the name (a follow notification, a list of accounts).
    pub followers_count: u64,
    /// What Mastodon web's follow button reads off the account: a locked account is asked ("Request to follow"),
    /// a suspended one cannot be followed, a moved one is followed no more.
    pub locked: bool,
    pub suspended: bool,
    pub moved: bool,
    /// The custom emoji in `display_name`.
    pub emojis: Vec<Emoji>,
}

/// A custom emoji as the entity that carries it declares it: `:shortcode:` in that entity's text is this image.
/// Each entity brings its own, since the same shortcode can be another picture on another server.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Emoji {
    pub shortcode: String,
    pub url: String,
    /// The first frame of an animated emoji; what the app shows.
    pub static_url: String,
}

fn emojis(value: &Value) -> Vec<Emoji> {
    value.get("emojis").and_then(Value::as_array).map(|list| list.iter().filter_map(|emoji| {
        let shortcode = text(emoji, "shortcode");
        let url = text(emoji, "url");
        if shortcode.is_empty() || url.is_empty() { return None; }
        let static_url = some(emoji, "static_url").unwrap_or_else(|| url.clone());
        Some(Emoji { shortcode, url, static_url })
    }).collect()).unwrap_or_default()
}

/// One attachment. `preview_url` and `url` are copies on the connected server (or its media
/// proxy); `remote_url` is the origin's address, kept for "open original" and never loaded by default.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Media {
    pub id: String,
    /// image, gifv, video, audio or unknown.
    pub kind: String,
    pub url: Option<String>,
    pub preview_url: Option<String>,
    pub remote_url: Option<String>,
    pub description: Option<String>,
    /// From `meta.small` (else `meta.original`), for reserving space before the image arrives.
    pub width: Option<u64>,
    pub height: Option<u64>,
    /// A blurred stand-in drawn before the image arrives and while sensitive media stay hidden.
    pub blurhash: Option<String>,
    /// The point to keep in view when the image is cropped (`meta.focus`, -1..1 each way, y up).
    pub focus: Option<Focus>,
    /// Seconds, for audio and video (`meta.original.duration`): the player's length before the file is asked for.
    pub duration: Option<f64>,
    /// An audio player's colours as the server picked them from its cover (`meta.colors`).
    pub colors: Option<MediaColors>,
}

#[derive(Clone, Debug, Serialize)]
pub struct MediaColors {
    pub background: Option<String>,
    pub foreground: Option<String>,
    pub accent: Option<String>,
}

#[derive(Clone, Copy, Debug, Serialize)]
pub struct Focus {
    pub x: f64,
    pub y: f64,
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Mention {
    pub id: String,
    pub acct: String,
    pub url: String,
}

/// A hashtag the server found in a status: its own name for it, as `GET /api/v1/timelines/tag/:name` takes it.
#[derive(Clone, Debug, Serialize)]
pub struct Tag {
    pub name: String,
    pub url: String,
}

/// The link preview Mastodon made for the first link.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Card {
    pub url: String,
    pub title: String,
    pub description: String,
    pub provider_name: String,
    pub image: Option<String>,
    pub blurhash: Option<String>,
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct PollOption {
    pub title: String,
    pub votes_count: Option<u64>,
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Poll {
    pub options: Vec<PollOption>,
    pub expired: bool,
    pub expires_at: Option<String>,
    pub votes_count: u64,
    pub multiple: bool,
    /// The custom emoji in the option titles.
    pub emojis: Vec<Emoji>,
}

/// A status's quote (`Status.quote`).
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Quote {
    /// The server's finding, as it says it: `accepted`, `pending`, `rejected`, `revoked`, `deleted`, `unauthorized`,
    /// `blocked_account`, `blocked_domain`, `muted_account`, or one this app does not know.
    pub state: String,
    /// The quoted status, when the server gives it: for `accepted`, and for the blocked and muted states too.
    pub status: Option<Box<Status>>,
}

/// A status as `GET /api/v1/timelines/home` and `/api/v1/statuses/:id` give it.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Status {
    pub id: String,
    pub created_at: String,
    pub edited_at: Option<String>,
    /// The web page of the status (on its origin server for a remote one).
    pub url: Option<String>,
    pub uri: String,
    pub account: Author,
    /// HTML as the server sanitized it; the GUI sanitizes again before showing it.
    pub content: String,
    /// The content warning; non-empty folds the content.
    pub spoiler_text: String,
    /// Hides the media (the server already folds in an account marked sensitive).
    pub sensitive: bool,
    /// public, unlisted, private or direct.
    pub visibility: String,
    pub language: Option<String>,
    pub in_reply_to_id: Option<String>,
    pub in_reply_to_account_id: Option<String>,
    pub replies_count: u64,
    pub reblogs_count: u64,
    pub favourites_count: u64,
    /// How many posts quote this one (Mastodon 4.4+; 0 on older servers).
    pub quotes_count: u64,
    pub favourited: bool,
    pub reblogged: bool,
    pub bookmarked: bool,
    pub media: Vec<Media>,
    /// Accounts the content mentions: their `url` is the href of the mention link in `content`.
    pub mentions: Vec<Mention>,
    /// The hashtags the server recorded for the status. A body link reads its tag from its own text, as Mastodon
    /// web does; this list gives the server's spelling of it.
    pub tags: Vec<Tag>,
    /// The custom emoji in `content` and `spoiler_text`.
    pub emojis: Vec<Emoji>,
    pub card: Option<Card>,
    pub poll: Option<Poll>,
    /// The quote this status makes (Mastodon 4.4+), shown or not.
    pub quote: Option<Quote>,
    /// Set when this row is a boost: `account` boosted it, and this is what was boosted.
    pub reblog: Option<Box<Status>>,
    /// The signed-in account's filters this status matches. The server only reports them: it does not drop the
    /// status, so hiding, warning and blurring are the reader's to do (Mastodon web's selectors/filters.ts).
    pub filtered: Vec<FilterResult>,
}

/// One matched filter (`FilterResult`): the filter as it stands, and what of the status matched it.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct FilterResult {
    pub filter: Filter,
    pub keyword_matches: Vec<String>,
    pub status_matches: Vec<String>,
}

/// A filter as a `FilterResult` carries it, without its keywords.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Filter {
    pub id: String,
    pub title: String,
    /// Where it applies: home, notifications, public, thread, account.
    pub context: Vec<String>,
    pub expires_at: Option<String>,
    /// hide, warn or blur.
    pub filter_action: String,
}

/// The thread around a status (`GET /api/v1/statuses/:id/context`).
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Context {
    pub ancestors: Vec<Status>,
    pub descendants: Vec<Status>,
}

/// The account's reading preferences (`GET /api/v1/preferences`).
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Reading {
    /// `reading:expand:media`: default (hide sensitive), show_all or hide_all.
    pub expand_media: String,
    /// `reading:expand:spoilers`: open content warnings from the start.
    pub expand_spoilers: bool,
}

/// A profile as `GET /api/v1/accounts/:id` gives it: the same screen for the signed-in account and any other.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Profile {
    pub id: String,
    pub acct: String,
    pub username: String,
    pub display_name: String,
    /// The bio as the server's HTML; the GUI sanitizes it again.
    pub note: String,
    pub url: Option<String>,
    pub avatar: Option<String>,
    /// None when the account has no header image (the server's placeholder).
    pub header: Option<String>,
    pub locked: bool,
    pub bot: bool,
    pub group: bool,
    pub created_at: Option<String>,
    pub statuses_count: u64,
    pub followers_count: u64,
    pub following_count: u64,
    pub fields: Vec<ProfileField>,
    /// The custom emoji in the display name, the bio and the fields.
    pub emojis: Vec<Emoji>,
    /// The account it moved to, if it did.
    pub moved: Option<Author>,
    /// Suspended by its server: Mastodon web shows "Account suspended" in place of its lists.
    pub suspended: bool,
    /// Limited by this server's moderators: Mastodon web hides its lists until "Show profile anyway".
    pub limited: bool,
    /// The account chose not to show whom it follows and who follows it.
    pub hide_collections: bool,
    /// The day of its last post (`YYYY-MM-DD`), what an account list's "Last active" reads.
    pub last_status_at: Option<String>,
}

/// A profile field: its value is HTML (a link, usually).
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ProfileField {
    pub name: String,
    pub value: String,
    pub verified_at: Option<String>,
}

pub fn profile(value: &Value) -> Profile {
    let image = |key: &str| some(value, key).filter(|url| !url.ends_with("/missing.png"));
    Profile {
        id: text(value, "id"),
        acct: text(value, "acct"),
        username: text(value, "username"),
        display_name: text(value, "display_name"),
        note: text(value, "note"),
        url: some(value, "url"),
        avatar: some(value, "avatar"),
        header: image("header"),
        locked: flag(value, "locked"),
        bot: flag(value, "bot"),
        group: flag(value, "group"),
        created_at: some(value, "created_at"),
        statuses_count: count(value, "statuses_count"),
        followers_count: count(value, "followers_count"),
        following_count: count(value, "following_count"),
        fields: value.get("fields").and_then(Value::as_array).map(|list| list.iter().map(|field| ProfileField {
            name: text(field, "name"),
            value: text(field, "value"),
            verified_at: some(field, "verified_at"),
        }).collect()).unwrap_or_default(),
        emojis: emojis(value),
        moved: present(value, "moved").as_ref().map(author),
        suspended: flag(value, "suspended"),
        limited: flag(value, "limited"),
        hide_collections: flag(value, "hide_collections"),
        last_status_at: some(value, "last_status_at"),
    }
}

/// Which of a profile's lists, as Mastodon web: Activity, read through its two switches, or Media.
#[derive(Clone, Copy, Debug, PartialEq, Eq, serde::Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum ProfileTab {
    Activity,
    Media,
}

/// What Activity shows besides the account's own top-level posts. The server does the filtering: these only become
/// `exclude_replies` and `exclude_reblogs`, as Mastodon web's `expandTimelineByParams` sends them.
#[derive(Clone, Copy, Debug, PartialEq, Eq, serde::Deserialize)]
pub struct ProfileFilter {
    pub replies: bool,
    pub boosts: bool,
}

/// `GET /api/v1/accounts/:id`.
pub fn account(client: &Client, account_id: &str) -> Result<Profile, Error> {
    Ok(profile(&client.get(&format!("/api/v1/accounts/{}", id(account_id)?))?))
}

/// `GET /api/v1/accounts/:id/statuses` for a tab, newest first; `max_id` continues below the last page.
pub fn account_statuses(client: &Client, account_id: &str, tab: ProfileTab, filter: ProfileFilter, max_id: Option<&str>) -> Result<Page<Status>, Error> {
    let (value, next) = client.get_list(&format!("/api/v1/accounts/{}/statuses", id(account_id)?), &statuses_query(tab, filter, max_id)?)?;
    Ok(Page { items: statuses(&value)?, next })
}

/// The query for one page of a profile list. Media ignores the switches: Mastodon web reads it with no exclusions.
fn statuses_query(tab: ProfileTab, filter: ProfileFilter, max_id: Option<&str>) -> Result<Vec<(&'static str, String)>, Error> {
    let mut pairs = vec![("limit", PAGE.to_owned())];
    match tab {
        ProfileTab::Activity => {
            if !filter.replies { pairs.push(("exclude_replies", "true".to_owned())); }
            if !filter.boosts { pairs.push(("exclude_reblogs", "true".to_owned())); }
            pairs.push(("exclude_direct", "true".to_owned()));
        }
        ProfileTab::Media => pairs.push(("only_media", "true".to_owned())),
    }
    if let Some(max_id) = max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    Ok(pairs)
}

/// The account's pinned posts (`pinned=true`), shown above Posts.
pub fn pinned(client: &Client, account_id: &str) -> Result<Vec<Status>, Error> {
    let (value, _) = client.get_list(&format!("/api/v1/accounts/{}/statuses", id(account_id)?), &[("pinned", "true".to_owned())])?;
    statuses(&value)
}

pub fn author(value: &Value) -> Author {
    Author {
        id: text(value, "id"),
        acct: text(value, "acct"),
        username: text(value, "username"),
        display_name: text(value, "display_name"),
        avatar: some(value, "avatar"),
        url: some(value, "url"),
        bot: flag(value, "bot"),
        followers_count: count(value, "followers_count"),
        locked: flag(value, "locked"),
        suspended: flag(value, "suspended"),
        moved: value.get("moved").is_some_and(Value::is_object),
        emojis: emojis(value),
    }
}

fn media(value: &Value) -> Media {
    let meta = value.get("meta").cloned().unwrap_or(Value::Null);
    let size = meta.get("small").filter(|small| small.get("width").is_some()).or_else(|| meta.get("original")).cloned().unwrap_or(Value::Null);
    Media {
        id: text(value, "id"),
        kind: text(value, "type"),
        url: some(value, "url"),
        preview_url: some(value, "preview_url"),
        remote_url: some(value, "remote_url"),
        description: some(value, "description"),
        width: size.get("width").and_then(Value::as_u64),
        height: size.get("height").and_then(Value::as_u64),
        blurhash: some(value, "blurhash"),
        focus: meta.get("focus").and_then(|focus| Some(Focus {
            x: focus.get("x")?.as_f64()?.clamp(-1.0, 1.0),
            y: focus.get("y")?.as_f64()?.clamp(-1.0, 1.0),
        })),
        duration: meta.get("original").and_then(|original| original.get("duration")).and_then(Value::as_f64)
            .filter(|seconds| seconds.is_finite() && *seconds > 0.0),
        colors: meta.get("colors").filter(|colors| colors.is_object()).map(|colors| MediaColors {
            background: some(colors, "background"),
            foreground: some(colors, "foreground"),
            accent: some(colors, "accent"),
        }),
    }
}

fn card(value: &Value) -> Option<Card> {
    let url = some(value, "url")?;
    Some(Card {
        url,
        title: text(value, "title"),
        description: text(value, "description"),
        provider_name: text(value, "provider_name"),
        image: some(value, "image"),
        blurhash: some(value, "blurhash"),
    })
}

fn poll(value: &Value) -> Option<Poll> {
    let options = value.get("options")?.as_array()?;
    Some(Poll {
        options: options.iter().map(|option| PollOption {
            title: text(option, "title"),
            votes_count: option.get("votes_count").and_then(Value::as_u64),
        }).collect(),
        expired: flag(value, "expired"),
        expires_at: some(value, "expires_at"),
        votes_count: count(value, "votes_count"),
        multiple: flag(value, "multiple"),
        emojis: emojis(value),
    })
}

/// A quoted status carries its own quote as an id alone (`ShallowQuoteSerializer`): there is nothing to show of it
/// and no telling why, so it reads as none.
fn quote(value: &Value) -> Option<Quote> {
    value.get("quoted_status")?;
    Some(Quote { state: text(value, "state"), status: present(value, "quoted_status").map(|quoted| Box::new(status(&quoted))) })
}

fn present(value: &Value, key: &str) -> Option<Value> {
    value.get(key).filter(|value| !value.is_null()).cloned()
}

pub fn status(value: &Value) -> Status {
    Status {
        id: text(value, "id"),
        created_at: text(value, "created_at"),
        edited_at: some(value, "edited_at"),
        url: some(value, "url"),
        uri: text(value, "uri"),
        account: author(value.get("account").unwrap_or(&Value::Null)),
        content: text(value, "content"),
        spoiler_text: text(value, "spoiler_text"),
        sensitive: flag(value, "sensitive"),
        visibility: text(value, "visibility"),
        language: some(value, "language"),
        in_reply_to_id: some(value, "in_reply_to_id"),
        in_reply_to_account_id: some(value, "in_reply_to_account_id"),
        replies_count: count(value, "replies_count"),
        reblogs_count: count(value, "reblogs_count"),
        favourites_count: count(value, "favourites_count"),
        quotes_count: count(value, "quotes_count"),
        favourited: flag(value, "favourited"),
        reblogged: flag(value, "reblogged"),
        bookmarked: flag(value, "bookmarked"),
        media: value.get("media_attachments").and_then(Value::as_array).map(|list| list.iter().map(media).collect()).unwrap_or_default(),
        mentions: value.get("mentions").and_then(Value::as_array).map(|list| list.iter().map(|mention| Mention {
            id: text(mention, "id"), acct: text(mention, "acct"), url: text(mention, "url"),
        }).collect()).unwrap_or_default(),
        tags: value.get("tags").and_then(Value::as_array).map(|list| list.iter().map(|tag| Tag {
            name: text(tag, "name"), url: text(tag, "url"),
        }).collect()).unwrap_or_default(),
        emojis: emojis(value),
        card: present(value, "card").as_ref().and_then(card),
        poll: present(value, "poll").as_ref().and_then(poll),
        quote: present(value, "quote").as_ref().and_then(quote),
        reblog: present(value, "reblog").map(|reblog| Box::new(status(&reblog))),
        filtered: value.get("filtered").and_then(Value::as_array).map(|list| list.iter().filter_map(filter_result).collect())
            .unwrap_or_default(),
    }
}

fn strings(value: &Value, key: &str) -> Vec<String> {
    value.get(key).and_then(Value::as_array)
        .map(|list| list.iter().filter_map(Value::as_str).map(str::to_owned).collect()).unwrap_or_default()
}

/// A result without a filter id is dropped: nothing could say which filter it was.
fn filter_result(value: &Value) -> Option<FilterResult> {
    let filter = value.get("filter")?;
    let id = text(filter, "id");
    if id.is_empty() { return None; }
    let action = text(filter, "filter_action");
    Some(FilterResult {
        filter: Filter {
            id,
            title: text(filter, "title"),
            context: strings(filter, "context"),
            expires_at: some(filter, "expires_at"),
            // Mastodon has sent filter_action since 4.0; before it, a v2 filter that was not irreversible warned.
            filter_action: if action.is_empty() { "warn".into() } else { action },
        },
        keyword_matches: strings(value, "keyword_matches"),
        status_matches: strings(value, "status_matches"),
    })
}

fn statuses(value: &Value) -> Result<Vec<Status>, Error> {
    value.as_array().map(|list| list.iter().map(status).collect()).ok_or_else(|| Error::Shape("expected a list".into()))
}

/// A page of the home timeline.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct HomePage {
    pub items: Vec<Status>,
    /// `max_id` for the next page.
    pub next: Option<String>,
    /// The server answered 206 Partial Content: it is still building this account's home feed (after a long
    /// absence, or right after the first follows). Mastodon web shows "Preparing your home feed…" and asks again.
    pub partial: bool,
}

/// `GET /api/v1/timelines/home`, newest first; `max_id` continues below the last page.
pub fn home(client: &Client, max_id: Option<&str>) -> Result<HomePage, Error> {
    let mut pairs = vec![("limit", PAGE.to_owned())];
    if let Some(max_id) = max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    let (value, next, status) = client.get_list_status("/api/v1/timelines/home", &pairs)?;
    Ok(HomePage { items: statuses(&value)?, next, partial: status == 206 })
}

/// The signed-in account's own lists of posts, as Mastodon web's Saved Posts (`/bookmarks`) and Liked Posts
/// (`/favourites`).
#[derive(Clone, Copy, Debug, PartialEq, Eq, serde::Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Saved {
    Bookmarks,
    Favourites,
}

/// `GET /api/v1/bookmarks` or `GET /api/v1/favourites`, the most recently saved or liked first. The cursor the Link
/// header gives is the bookmark's or favourite's own id, not a status id: `max_id` passes it back as it came.
pub fn saved(client: &Client, which: Saved, max_id: Option<&str>) -> Result<crate::mastodon_admin::Page<Status>, Error> {
    let path = match which { Saved::Bookmarks => "/api/v1/bookmarks", Saved::Favourites => "/api/v1/favourites" };
    let mut pairs = vec![("limit", PAGE.to_owned())];
    if let Some(max_id) = max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    let (value, next) = client.get_list(path, &pairs)?;
    Ok(crate::mastodon_admin::Page { items: statuses(&value)?, next })
}

/// `GET /api/v1/timelines/tag/:name`, newest first, as Mastodon web's hashtag column reads it (`any`, `all`, `none`
/// and `local` are column settings, not asked for here). The name sits in the path percent-encoded, so a name with
/// `/`, `?` or `#` cannot reach another endpoint.
pub fn hashtag(client: &Client, name: &str, max_id: Option<&str>) -> Result<crate::mastodon_admin::Page<Status>, Error> {
    let mut pairs = vec![("limit", PAGE.to_owned())];
    if let Some(max_id) = max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    let (value, next) = client.get_list(&format!("/api/v1/timelines/tag/{}", tag_segment(name)?), &pairs)?;
    Ok(crate::mastodon_admin::Page { items: statuses(&value)?, next })
}

/// A tag name as one path segment: a leading `#` dropped, the rest percent-encoded. A name of dots only is refused:
/// it would be a dot segment even encoded, and Url::parse folds it into the path above.
pub(crate) fn tag_segment(name: &str) -> Result<String, Error> {
    let name = name.trim_start_matches(['#', '\u{FF03}']);
    if name.is_empty() || name.chars().all(|c| c == '.') { return Err(Error::Shape("a hashtag has a name".into())); }
    Ok(path_segment(name))
}

/// Every byte but an ASCII letter, digit, `_`, `-` or `~` percent-encoded, for one path segment.
fn path_segment(raw: &str) -> String {
    raw.bytes().map(|byte| if byte.is_ascii_alphanumeric() || b"_-~".contains(&byte) { (byte as char).to_string() } else { format!("%{byte:02X}") }).collect()
}

/// `GET /api/v1/statuses/:id`.
pub fn one(client: &Client, status_id: &str) -> Result<Status, Error> {
    Ok(status(&client.get(&format!("/api/v1/statuses/{}", id(status_id)?))?))
}

/// `POST /api/v1/statuses/:id/favourite` or `unfavourite`: likes the status or takes the like back. The answer is the
/// status as the server now has it, the signed-in account's `favourited` and the count included.
pub fn favourite(client: &Client, status_id: &str, on: bool) -> Result<Status, Error> {
    let verb = if on { "favourite" } else { "unfavourite" };
    answered(client.send("POST", &format!("/api/v1/statuses/{}/{verb}", id(status_id)?), &serde_json::json!({}))?)
}

/// `POST /api/v1/statuses/:id/reblog` or `unreblog`: boosts the status or takes the boost back.
///
/// A boost is sent with the status's own visibility, as Mastodon web does (without one the server would use the
/// account's default, which may be narrower than the post). The server answers a boost with the new boost wrapped
/// around the status, and an unboost with the status itself; either way the status is what comes back here.
pub fn reblog(client: &Client, status_id: &str, on: bool, visibility: Option<&str>) -> Result<Status, Error> {
    let path = format!("/api/v1/statuses/{}/{}", id(status_id)?, if on { "reblog" } else { "unreblog" });
    let value = client.send("POST", &path, &reblog_body(on, visibility)?)?;
    reblog_answer(on, value)
}

fn reblog_body(on: bool, visibility: Option<&str>) -> Result<Value, Error> {
    match visibility {
        Some(visibility) if !on => Err(Error::Shape(format!("an unboost takes no visibility ({visibility})"))),
        Some(visibility @ ("public" | "unlisted" | "private")) => Ok(serde_json::json!({"visibility": visibility})),
        Some(other) => Err(Error::Shape(format!("{other} is not a visibility a boost can have"))),
        None => Ok(serde_json::json!({})),
    }
}

/// A boost's answer is the new boost, the status in its `reblog`; an unboost's is the status.
fn reblog_answer(on: bool, value: Value) -> Result<Status, Error> {
    answered(if on { value.get("reblog").cloned().unwrap_or(Value::Null) } else { value })
}

/// A write's answer is a status; anything else is not taken for one.
fn answered(value: Value) -> Result<Status, Error> {
    if value.get("id").and_then(Value::as_str).is_none_or(str::is_empty) {
        return Err(Error::Shape("expected a status".into()));
    }
    Ok(status(&value))
}

/// `GET /api/v1/statuses/:id/context`.
pub fn context(client: &Client, status_id: &str) -> Result<Context, Error> {
    let value = client.get(&format!("/api/v1/statuses/{}/context", id(status_id)?))?;
    let list = |key: &str| value.get(key).map(statuses).unwrap_or_else(|| Ok(Vec::new()));
    Ok(Context { ancestors: list("ancestors")?, descendants: list("descendants")? })
}

/// `GET /api/v1/preferences`, the reading part.
pub fn reading(client: &Client) -> Result<Reading, Error> {
    let value = client.get("/api/v1/preferences")?;
    Ok(Reading {
        expand_media: some(&value, "reading:expand:media").unwrap_or_else(|| "default".to_owned()),
        expand_spoilers: flag(&value, "reading:expand:spoilers"),
    })
}

/// A status's text without markup, for labels (a boost's "boosted" line, a reply's parent).
pub fn excerpt(status: &Status) -> String {
    plain_text(&status.content)
}

#[cfg(test)]
mod tests {
    #[test]
    fn profile_switches_become_mastodon_web_exclusions() {
        let names = |tab, replies, boosts| statuses_query(tab, ProfileFilter { replies, boosts }, None).unwrap()
            .into_iter().map(|(name, _)| name).collect::<Vec<_>>();
        assert_eq!(names(ProfileTab::Activity, true, true), ["limit", "exclude_direct"], "all activity");
        assert_eq!(names(ProfileTab::Activity, false, true), ["limit", "exclude_replies", "exclude_direct"]);
        assert_eq!(names(ProfileTab::Activity, true, false), ["limit", "exclude_reblogs", "exclude_direct"]);
        assert_eq!(names(ProfileTab::Activity, false, false), ["limit", "exclude_replies", "exclude_reblogs", "exclude_direct"]);
        assert_eq!(names(ProfileTab::Media, false, false), ["limit", "only_media"], "media ignores the switches");
        let more = statuses_query(ProfileTab::Activity, ProfileFilter { replies: true, boosts: true }, Some("109")).unwrap();
        assert_eq!(more.last().unwrap(), &("max_id", "109".to_owned()));
    }

    use super::*;
    use serde_json::json;

    /// A boost of a remote status with a content warning, sensitive media and a card, in the shape
    /// Mastodon 5.0.4 answers (made up; the Tauri fixture test reads the same file).
    fn boost() -> Value {
        serde_json::from_str(include_str!("../data/samples/mastodon-home-boost.json")).unwrap()
    }

    #[test]
    fn a_boost_keeps_who_boosted_and_what_with_the_hiding_fields() {
        let row = status(&boost());
        assert_eq!(row.account.acct, "a");
        let shown = row.reblog.as_deref().expect("the boosted status");
        assert_eq!(shown.account.acct, "b@example.org");
        assert!(shown.account.bot);
        assert_eq!(shown.spoiler_text, "Food");
        assert!(shown.sensitive);
        assert_eq!(excerpt(shown), "Hello @c #x :blobcat:");
        assert_eq!(shown.mentions[0].url, "https://example.net/@c");
        assert_eq!((shown.tags[0].name.as_str(), shown.tags[0].url.as_str()), ("x", "https://example.org/tags/x"));
        assert_eq!(shown.emojis[0].shortcode, "blobcat");
        let media = &shown.media[0];
        assert_eq!(media.blurhash.as_deref(), Some("LEHV6nWB2yk8pyo0adR*.7kCMdnj"));
        let focus = media.focus.expect("meta.focus");
        assert_eq!((focus.x, focus.y), (-0.5, 1.0), "a focus out of range is clamped");
        assert_eq!(shown.emojis[0].static_url, "https://files.example.org/blobcat-static.png");
        assert_eq!(shown.account.emojis[0].shortcode, "verified");
        let image = &shown.media[0];
        assert_eq!(image.preview_url.as_deref(), Some("https://files.mastodon.social/s.jpg"), "the server's copy is what shows");
        assert_eq!(image.remote_url.as_deref(), Some("https://example.org/o.jpg"));
        assert_eq!((image.width, image.height), (Some(640), Some(480)), "the preview's size");
        assert_eq!(shown.card.as_ref().map(|card| card.title.as_str()), Some("Recipe"));
        assert!(shown.quote.as_ref().is_some_and(|quote| quote.state == "pending" && quote.status.is_none()),
            "a quote waiting for approval is still a quote");
        assert!(row.reblog.as_ref().unwrap().reblog.is_none());
    }

    #[test]
    fn a_quote_keeps_its_state_and_only_a_full_one_is_a_quote() {
        let with = |quote: Value| { let mut post = boost()["reblog"].clone(); post["quote"] = quote; status(&post).quote };
        let quoted = json!({"id": "7", "content": "<p>Hi</p>", "quote": {"state": "accepted", "quoted_status_id": "8"}});
        // Muted and blocked authors' posts do come with the state: hiding them is the reader's to do.
        let muted = with(json!({"state": "muted_account", "quoted_status": quoted})).unwrap();
        let inner = muted.status.as_deref().unwrap();
        assert_eq!((muted.state.as_str(), inner.id.as_str()), ("muted_account", "7"));
        assert!(inner.quote.is_none(), "the quoted status names its own quote by id only");
        assert!(with(json!({"state": "revoked", "quoted_status": null})).unwrap().status.is_none());
        assert!(with(Value::Null).is_none());
    }

    #[test]
    fn filter_results_keep_the_filter_and_what_matched() {
        let shown = status(&boost()).reblog.unwrap();
        let [food, pictures] = &shown.filtered[..] else { panic!("two results: {:?}", shown.filtered) };
        assert_eq!((food.filter.id.as_str(), food.filter.title.as_str(), food.filter.filter_action.as_str()), ("12", "Food", "warn"));
        assert_eq!(food.filter.context, ["home", "public"]);
        assert_eq!(food.keyword_matches, ["recipe"]);
        assert_eq!(pictures.filter.expires_at.as_deref(), Some("2026-01-01T00:00:00.000Z"));
        assert_eq!(pictures.status_matches, ["9"]);
        let old = status(&serde_json::json!({"filtered": [
            {"filter": {"id": "1", "title": "Old", "context": ["home"]}},
            {"filter": {"title": "No id"}},
        ]}));
        assert_eq!(old.filtered.len(), 1, "a result with no filter id is dropped");
        assert_eq!(old.filtered[0].filter.filter_action, "warn", "a filter from before filter_action warns");
        assert!(status(&serde_json::json!({})).filtered.is_empty(), "signed out, the server sends none");
    }

    #[test]
    fn a_boost_answers_the_status_inside_it_and_an_unboost_the_status() {
        let original = serde_json::json!({"id": "9", "reblogged": true, "reblogs_count": 3});
        let boosted = reblog_answer(true, serde_json::json!({"id": "20", "reblog": original.clone()})).unwrap();
        assert_eq!((boosted.id.as_str(), boosted.reblogged, boosted.reblogs_count), ("9", true, 3));
        let undone = reblog_answer(false, serde_json::json!({"id": "9", "reblogged": false, "reblogs_count": 2})).unwrap();
        assert_eq!((undone.id.as_str(), undone.reblogged), ("9", false));
        assert!(reblog_answer(true, original).is_err(), "a boost without the status inside is not taken");
        assert!(answered(serde_json::json!({"error": "Record not found"})).is_err());
    }

    #[test]
    fn a_boost_keeps_the_status_visibility_and_refuses_others() {
        assert_eq!(reblog_body(true, Some("unlisted")).unwrap(), serde_json::json!({"visibility": "unlisted"}));
        assert_eq!(reblog_body(true, None).unwrap(), serde_json::json!({}));
        assert!(reblog_body(true, Some("direct")).is_err());
        assert!(reblog_body(false, Some("public")).is_err());
    }

    #[test]
    fn audio_reads_its_length_and_colours() {
        let audio = media(&serde_json::json!({
            "id": "9", "type": "audio", "url": "https://files.example.org/a.mp3", "preview_url": "https://files.example.org/a.png",
            "meta": {"original": {"duration": 182.5, "bitrate": 128000}, "colors": {"background": "#0a0a0a", "foreground": "#ffffff", "accent": "#ff8800"}},
        }));
        assert_eq!(audio.duration, Some(182.5));
        let colors = audio.colors.expect("meta.colors");
        assert_eq!((colors.background.as_deref(), colors.foreground.as_deref(), colors.accent.as_deref()),
            (Some("#0a0a0a"), Some("#ffffff"), Some("#ff8800")));
        let bare = media(&serde_json::json!({"id": "1", "type": "image", "meta": {"original": {"duration": "x"}, "colors": null}}));
        assert!(bare.duration.is_none() && bare.colors.is_none());
    }

    #[test]
    fn a_hashtag_stays_one_path_segment() {
        assert_eq!(path_segment("WordPress"), "WordPress");
        assert_eq!(path_segment("a/b?c#d"), "a%2Fb%3Fc%23d", "it cannot reach another endpoint or a query");
        assert_eq!(path_segment("한글"), "%ED%95%9C%EA%B8%80", "a name in any script is its UTF-8 bytes");
        assert_eq!(path_segment("a.b"), "a%2Eb");
        assert!(tag_segment("..").is_err() && tag_segment("#").is_err() && tag_segment("%2E%2E").is_ok());
        assert_eq!(tag_segment("#WordPress").unwrap(), "WordPress");
    }

    #[test]
    fn a_profile_reads_its_fields_and_drops_the_placeholder_header() {
        let value: Value = serde_json::from_str(include_str!("../data/samples/mastodon-account.json")).unwrap();
        let shown = profile(&value);
        assert_eq!(shown.acct, "b@example.org");
        assert!(shown.header.is_none(), "missing.png is no header");
        assert_eq!(shown.fields[0].name, "Site");
        assert!(shown.fields[0].verified_at.is_some());
        assert_eq!(shown.moved.as_ref().map(|moved| moved.acct.as_str()), Some("b@new.example"));
        assert_eq!(shown.emojis.len(), 1, "an entry without a url is dropped");
    }

    #[test]
    fn ids_in_paths_are_digits() {
        assert!(id("123").is_ok());
        assert!(id("../admin").is_err());
    }
}
