//! Reading notes on the Misskey API: the home timeline, one note, the notes it answers and the notes
//! answering it (docs/DESIGN-MISSKEY-NOTES.md).
//!
//! These are Misskey's own entities (`Note`, `UserLite`, `DriveFile`), plain JSON, not ActivityStreams
//! and not Mastodon's `Status`: nothing here is shared with the Mastodon reader. A note's files are
//! Drive files as the note carries them; their Drive fields (folder, hash, size) are kept for the Drive
//! screens, which read the same shape.

use std::collections::BTreeMap;

use serde::{Deserialize, Serialize};
use serde_json::{json, Value};

use crate::Error;
use crate::misskey::Client;

/// The Misskey web client's first page of a timeline (`FIRST_FETCH_LIMIT` in `utility/paginator.ts`).
pub const FIRST_PAGE: u32 = 15;
/// Its later pages (`SECOND_FETCH_LIMIT`).
pub const NEXT_PAGE: u32 = 30;
/// Replies to a note in detail, as `MkNoteDetailed`'s `loadReplies` asks.
pub const REPLIES: u32 = 30;
/// Replies to a reply, as `MkNoteSub` asks for each level below the note in detail.
pub const SUB_REPLIES: u32 = 5;
/// Renotes and quotes of a note, per page (Misskey web: 10, then 30).
pub const RENOTES: u32 = 30;

/// A picture an account wears over its avatar (`avatarDecorations`). The server leaves out what is zero or false.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct AvatarDecoration {
    pub id: String,
    pub url: String,
    /// In turns: 0.25 is a quarter turn.
    pub angle: Option<f64>,
    pub flip_h: Option<bool>,
    /// As shares of the decoration's own size.
    pub offset_x: Option<f64>,
    pub offset_y: Option<f64>,
}

/// Who wrote or renoted a note (`UserLite`).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct User {
    pub id: String,
    /// The display name; null when unset, when Misskey web shows the username.
    pub name: Option<String>,
    pub username: String,
    /// Null for an account on this server.
    pub host: Option<String>,
    pub avatar_url: Option<String>,
    pub avatar_blurhash: Option<String>,
    pub avatar_decorations: Vec<AvatarDecoration>,
    /// `online`, `active`, `offline` or `unknown`, from the last activity when the note was read. `unknown` when the
    /// account hides it or the server has none (an account of another server).
    pub online_status: Option<String>,
    pub is_bot: bool,
    pub is_cat: bool,
    /// Custom emoji used in the name, shortcode to image URL (for remote accounts).
    pub emojis: BTreeMap<String, String>,
}

/// What a Drive file says about its picture.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct FileProperties {
    pub width: Option<u32>,
    pub height: Option<u32>,
    pub orientation: Option<u32>,
    pub avg_color: Option<String>,
}

/// A Drive file as a note carries it (`DriveFile`).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct DriveFile {
    pub id: String,
    pub created_at: String,
    pub name: String,
    /// The MIME type, as Misskey's media list sorts images, videos and audio by it.
    #[serde(rename = "type")]
    pub mime: String,
    pub md5: String,
    pub size: u64,
    /// The sensitive flag on the file itself: Misskey hides the file, not the note.
    pub is_sensitive: bool,
    pub blurhash: Option<String>,
    pub properties: FileProperties,
    pub url: String,
    pub thumbnail_url: Option<String>,
    /// The description (alt text).
    pub comment: Option<String>,
    pub folder_id: Option<String>,
    pub user_id: Option<String>,
}

/// One choice of a poll.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct PollChoice {
    pub text: String,
    pub votes: u64,
    pub is_voted: bool,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct Poll {
    pub multiple: bool,
    pub expires_at: Option<String>,
    pub choices: Vec<PollChoice>,
}

/// A note (`Note`). `reply` and `renote` are the notes it answers and renotes, one level deep, as the
/// server packs them.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct Note {
    pub id: String,
    pub created_at: String,
    pub user_id: String,
    pub user: User,
    /// MFM source text; null for a pure renote.
    pub text: Option<String>,
    /// The content warning: null when none, and it may be the empty string (a warning with no words).
    pub cw: Option<String>,
    /// `public`, `home`, `followers` or `specified`.
    pub visibility: String,
    pub local_only: bool,
    pub reaction_acceptance: Option<String>,
    pub replies_count: u64,
    pub renote_count: u64,
    pub reaction_count: u64,
    /// Reaction to count, as the server sends it (unicode emoji, or `:name@host:` for custom emoji).
    pub reactions: BTreeMap<String, u64>,
    pub reaction_emojis: BTreeMap<String, String>,
    /// Custom emoji in the text, shortcode to image URL (for remote notes).
    pub emojis: BTreeMap<String, String>,
    pub my_reaction: Option<String>,
    pub file_ids: Vec<String>,
    pub files: Vec<DriveFile>,
    pub reply_id: Option<String>,
    pub renote_id: Option<String>,
    pub reply: Option<Box<Note>>,
    pub renote: Option<Box<Note>>,
    pub poll: Option<Poll>,
    /// Hidden from this reader (a followers-only note it may not see); text and files are withheld.
    pub is_hidden: bool,
    /// For a remote note: its ActivityPub id and the page the origin shows it on.
    pub uri: Option<String>,
    pub url: Option<String>,
}

/// A custom emoji of this server, as `emojis` lists it (`EmojiSimple`). Local notes name these by
/// shortcode alone; remote notes carry their own in `emojis`.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", default)]
pub struct CustomEmoji {
    pub name: String,
    pub url: String,
    pub category: Option<String>,
    pub aliases: Vec<String>,
    /// Usable as a reaction only on this server's notes (`checkReactionPermissions`).
    pub local_only: bool,
    /// Not a reaction on a note that accepts only non-sensitive ones.
    pub is_sensitive: bool,
    /// When not empty, only accounts with one of these roles may react with it.
    pub role_ids_that_can_be_used_this_emoji_as_reaction: Vec<String>,
}

/// `emojis`: this server's custom emoji (public, no permission), as Misskey web loads them once.
pub fn emojis(client: &Client) -> Result<Vec<CustomEmoji>, Error> {
    emojis_from(client.call("emojis", &json!({}))?)
}

/// `notes/reactions/create`: reacts to a note with a Unicode emoji or `:name:` (one of this server's).
/// Misskey keeps one reaction per account and note, so changing it is delete then create.
pub fn react(client: &Client, note_id: &str, reaction: &str) -> Result<(), Error> {
    client.call("notes/reactions/create", &json!({"noteId": note_id, "reaction": reaction})).map(drop)
}

/// `notes/reactions/delete`: takes this account's reaction off a note.
pub fn unreact(client: &Client, note_id: &str) -> Result<(), Error> {
    client.call("notes/reactions/delete", &json!({"noteId": note_id})).map(drop)
}

fn emojis_from(value: Value) -> Result<Vec<CustomEmoji>, Error> {
    serde_json::from_value(value.get("emojis").cloned().unwrap_or(Value::Null))
        .map_err(|error| Error::Shape(format!("not a list of emoji: {error}")))
}

fn notes(value: Value) -> Result<Vec<Note>, Error> {
    serde_json::from_value(value).map_err(|error| Error::Shape(format!("not a list of notes: {error}")))
}

/// `notes/timeline` (`read:account`), newest first; `until_id` continues below the last note. Renotes
/// are included, as Misskey web's home timeline asks by default.
pub fn home(client: &Client, until_id: Option<&str>) -> Result<Vec<Note>, Error> {
    let mut body = json!({"limit": if until_id.is_some() { NEXT_PAGE } else { FIRST_PAGE }, "withRenotes": true});
    if let Some(until_id) = until_id { body["untilId"] = json!(until_id); }
    notes(client.call("notes/timeline", &body)?)
}

/// `notes/show`: one note.
pub fn show(client: &Client, note_id: &str) -> Result<Note, Error> {
    serde_json::from_value(client.call("notes/show", &json!({"noteId": note_id}))?)
        .map_err(|error| Error::Shape(format!("not a note: {error}")))
}

/// `notes/conversation` for `note_id`: the notes it answers, the nearest first as the server sends
/// them (Misskey web reverses them to read top down).
pub fn conversation(client: &Client, note_id: &str) -> Result<Vec<Note>, Error> {
    notes(client.call("notes/conversation", &json!({"noteId": note_id}))?)
}

/// One page of the notes answering or renoting a note.
#[derive(Clone, Debug, PartialEq, Serialize)]
pub struct NotePage {
    pub notes: Vec<Note>,
    /// The server has more below the last one.
    pub more: bool,
}

/// `notes/children`: the notes answering `note_id` (and quoting it), newest first; `until_id` continues
/// below the last one.
///
/// One more than `limit` is asked for, and its presence is `more`. The endpoint applies visibility and
/// mutes in its query, before the limit, so a full page is never thinned out afterwards. The note's
/// `repliesCount` cannot tell: it leaves out quotes and counts notes this account cannot see.
pub fn children(client: &Client, note_id: &str, limit: u32, until_id: Option<&str>) -> Result<NotePage, Error> {
    note_page(client, "notes/children", note_id, limit, until_id)
}

/// `notes/renotes`: the notes whose `renoteId` is `note_id`, newest first. Pure renotes and quotes come
/// mixed, as the server does not tell them apart here, so `more` is about the page as it came: a page of
/// quotes only does not mean there are no more renotes. Paged as `children` is, for the same reasons.
pub fn renotes(client: &Client, note_id: &str, limit: u32, until_id: Option<&str>) -> Result<NotePage, Error> {
    note_page(client, "notes/renotes", note_id, limit, until_id)
}

fn note_page(client: &Client, endpoint: &str, note_id: &str, limit: u32, until_id: Option<&str>) -> Result<NotePage, Error> {
    Ok(page_of(notes(client.call(endpoint, &page_body(note_id, limit, until_id))?)?, limit))
}

fn page_body(note_id: &str, limit: u32, until_id: Option<&str>) -> Value {
    let mut body = json!({"noteId": note_id, "limit": limit + 1});
    if let Some(until_id) = until_id { body["untilId"] = json!(until_id); }
    body
}

#[doc(hidden)]
pub fn page_of(mut notes: Vec<Note>, limit: u32) -> NotePage {
    let more = notes.len() > limit as usize;
    notes.truncate(limit as usize);
    NotePage { notes, more }
}

#[doc(hidden)]
pub mod tests_support {
    use serde_json::{json, Value};

    /// A reply with its parent packed in, a renote, and a note with a sensitive image, a video and a
    /// content warning, shaped as Misskey 2026.12.1 sends them (ids and URLs made up).
    pub fn timeline_sample() -> Value {
        // bob wears a decoration, turned and moved, and was active lately; alice's server says nothing of either.
        let decorations = |name: &str| if name == "bob" { json!([{"id": "d1", "angle": 0.25, "flipH": true, "offsetY": -0.25,
            "url": "https://m.test/files/hat.png"}]) } else { json!([]) };
        let user = |id: &str, name: &str| json!({"id": id, "name": null, "username": name, "host": null,
            "avatarUrl": format!("https://m.test/identicon/{name}@m.test"), "avatarBlurhash": null, "avatarDecorations": decorations(name),
            "isBot": false, "isCat": false, "emojis": {}, "onlineStatus": if name == "bob" { "active" } else { "unknown" }, "badgeRoles": []});
        let note = |id: &str, who: &str, text: Option<&str>| json!({"id": id, "createdAt": "2027-01-01T09:55:35.651Z",
            "userId": format!("u-{who}"), "user": user(&format!("u-{who}"), who), "text": text, "cw": null, "visibility": "public",
            "localOnly": false, "reactionAcceptance": null, "renoteCount": 0, "repliesCount": 0, "reactionCount": 0,
            "reactions": {}, "reactionEmojis": {}, "fileIds": [], "files": [], "replyId": null, "renoteId": null,
            "mentions": [], "clippedCount": 0});
        let mut reply = note("n3", "bob", Some("And bob answers in the thread."));
        let mut parent = note("n2", "alice", Some("Reply from alice."));
        parent["replyId"] = json!("n1");
        parent["repliesCount"] = json!(1);
        reply["replyId"] = json!("n2");
        reply["reply"] = parent;
        let mut renote = note("n4", "alice", None);
        renote["renoteId"] = json!("n1");
        renote["renote"] = note("n1", "bob", Some("Hello from bob."));
        let mut media = note("n5", "bob", Some("Two files."));
        media["cw"] = json!("Spoilers");
        media["reactions"] = json!({"👍": 2, ":blobcat@.:": 1});
        media["reactionCount"] = json!(3);
        media["fileIds"] = json!(["f1", "f2"]);
        media["files"] = json!([
            {"id": "f1", "createdAt": "2027-01-01T09:00:00.000Z", "name": "sea.png", "type": "image/png", "md5": "0f", "size": 1234,
             "isSensitive": true, "blurhash": "LEHV6nWB2yk8pyo0adR*.7kCMdnj", "properties": {"width": 640, "height": 480},
             "url": "https://m.test/files/f1", "thumbnailUrl": "https://m.test/files/thumbnail-f1", "comment": "The sea",
             "folderId": null, "folder": null, "userId": "u-bob", "user": null},
            {"id": "f2", "createdAt": "2027-01-01T09:00:00.000Z", "name": "clip.mp4", "type": "video/mp4", "md5": "1e", "size": 99,
             "isSensitive": false, "blurhash": null, "properties": {}, "url": "https://m.test/files/f2", "thumbnailUrl": null,
             "comment": null, "folderId": "d1", "folder": null, "userId": "u-bob", "user": null}]);
        json!([reply, renote, media])
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn notes_read_with_their_parent_renote_and_drive_files() {
        let notes = notes(tests_support::timeline_sample()).unwrap();
        assert_eq!(notes.len(), 3);
        let parent = notes[0].reply.as_deref().unwrap();
        assert_eq!((parent.id.as_str(), parent.reply_id.as_deref(), parent.reply.is_none()), ("n2", Some("n1"), true),
            "the packed parent is one level deep: its own parent is only an id");
        let (bob, alice) = (&notes[0].user, &notes[1].user);
        assert_eq!((bob.avatar_decorations[0].angle, bob.avatar_decorations[0].offset_x, bob.online_status.as_deref()), (Some(0.25), None, Some("active")));
        assert!(alice.avatar_decorations.is_empty());
        assert_eq!(notes[1].text, None);
        assert_eq!(notes[1].renote.as_deref().unwrap().text.as_deref(), Some("Hello from bob."));
        let files = &notes[2].files;
        assert_eq!((files[0].mime.as_str(), files[0].is_sensitive, files[0].properties.width), ("image/png", true, Some(640)));
        assert_eq!((files[1].folder_id.as_deref(), files[1].properties.width), (Some("d1"), None));
        assert_eq!(notes[2].cw.as_deref(), Some("Spoilers"));
        let json = serde_json::to_value(&notes[2]).unwrap();
        assert_eq!(json["files"][0]["type"], "image/png", "the MIME type keeps Misskey's field name");
        assert_eq!(json["reactions"]["👍"], 2);
    }

    #[test]
    fn the_server_emoji_list_reads_by_name() {
        let list = emojis_from(json!({"emojis": [{"aliases": ["cat"], "name": "blobcat", "category": null,
            "url": "https://m.test/files/blobcat"}, {"aliases": [], "name": "secret", "category": null, "url": "https://m.test/files/s",
            "localOnly": true, "isSensitive": true, "roleIdsThatCanBeUsedThisEmojiAsReaction": ["r1"]}]})).unwrap();
        assert_eq!((list[0].name.as_str(), list[0].aliases.as_slice()), ("blobcat", &["cat".to_owned()][..]));
        assert!(!list[0].local_only && !list[0].is_sensitive && list[0].role_ids_that_can_be_used_this_emoji_as_reaction.is_empty(),
            "the restrictions are left out when they do not apply");
        assert!(list[1].local_only && list[1].is_sensitive);
        assert_eq!(list[1].role_ids_that_can_be_used_this_emoji_as_reaction, vec!["r1"]);
        assert!(matches!(emojis_from(json!([])), Err(Error::Shape(_))), "an answer without the list is not read as empty");
    }

    #[test]
    fn a_page_says_whether_the_server_has_more() {
        let page = |limit| page_of(notes(tests_support::timeline_sample()).unwrap(), limit);
        let ids = |page: &NotePage| page.notes.iter().map(|note| note.id.clone()).collect::<Vec<_>>();
        assert_eq!((ids(&page(2)), page(2).more), (vec!["n3".to_owned(), "n4".to_owned()], true), "the extra one is not shown");
        assert_eq!((page(3).notes.len(), page(3).more), (3, false), "exactly a page is the end");
        assert!(!page(5).more);
        assert_eq!(page_body("n1", 30, None), json!({"noteId": "n1", "limit": 31}));
        assert_eq!(page_body("n1", 5, Some("n9")), json!({"noteId": "n1", "limit": 6, "untilId": "n9"}));
    }

    #[test]
    fn a_note_that_is_not_one_is_a_shape_error() {
        assert!(matches!(notes(json!({"error": {}})), Err(Error::Shape(_))));
    }
}
