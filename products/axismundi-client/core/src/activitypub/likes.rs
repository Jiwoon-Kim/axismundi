//! What this client knows about its own Actors' plain Likes, for the Like button.
//!
//! - One row per (acting Actor, liked Object). The Like Activity's IRI comes from the `Location` of the outbox's
//!   `201 Created` (ActivityPub §6) and is what an `Undo` names; a Like made elsewhere (the web block, another
//!   device) is not known here, and its absence is "not known", never "not liked".
//! - A submission whose result is not known (no response, a 5xx) keeps its Idempotency-Key, so pressing again
//!   repeats the same request and the server answers with the Activity it already recorded instead of a second one.
//! - The server stays the authority: the Object's `likes` and the Actor's `liked` say what took effect.
use std::{path::Path, time::Duration};

use ring::rand::{SecureRandom, SystemRandom};
use rusqlite::{Connection, OptionalExtension, params};
use serde::Serialize;

use super::submission::Submission;

/// The Like button's state for one Actor and Object.
#[derive(Debug, Clone, PartialEq, Serialize)]
#[serde(tag = "state", rename_all = "camelCase")]
pub enum LikeState {
    /// This client has no record: liked elsewhere, or never.
    Unknown,
    /// A Like was sent and its result is not known yet (in flight, or interrupted).
    Liking,
    /// The outbox accepted the Like. `like` is its IRI when the server gave one.
    Liked { like: Option<String> },
    /// An Undo of `like` was sent and its result is not known yet.
    Unliking { like: String },
    /// The outbox accepted the Undo.
    Unliked,
}

pub struct LikeStore(Connection);

/// What to send next, and under which Idempotency-Key.
pub struct LikeStep {
    pub key: String,
    /// For an Undo: the Like being undone.
    pub like: Option<String>,
}

impl LikeStore {
    pub fn open(path: &Path) -> Result<Self, String> {
        Self::with(Connection::open(path).map_err(storage_error)?)
    }

    fn with(db: Connection) -> Result<Self, String> {
        db.busy_timeout(Duration::from_secs(3)).map_err(storage_error)?;
        db.execute_batch(
            "CREATE TABLE IF NOT EXISTS ap_my_likes (
                actor TEXT NOT NULL,
                object TEXT NOT NULL,
                state TEXT NOT NULL,
                like_iri TEXT,
                request_key TEXT,
                PRIMARY KEY (actor, object)
            )",
        )
        .map_err(storage_error)?;
        Ok(Self(db))
    }

    pub fn state(&self, actor: &str, object: &str) -> Result<LikeState, String> {
        let row: Option<(String, Option<String>)> = self
            .0
            .query_row(
                "SELECT state, like_iri FROM ap_my_likes WHERE actor = ?1 AND object = ?2",
                params![actor, object],
                |row| Ok((row.get(0)?, row.get(1)?)),
            )
            .optional()
            .map_err(storage_error)?;
        Ok(match row {
            None => LikeState::Unknown,
            Some((state, like)) => match (state.as_str(), like) {
                ("liking", _) => LikeState::Liking,
                ("liked", like) => LikeState::Liked { like },
                ("unliking", Some(like)) => LikeState::Unliking { like },
                ("unliked", _) => LikeState::Unliked,
                _ => LikeState::Unknown,
            },
        })
    }

    /// Before sending a Like. A Like whose result is not known is sent again under its own key.
    pub fn begin_like(&self, actor: &str, object: &str) -> Result<LikeStep, String> {
        match self.state(actor, object)? {
            LikeState::Liked { .. } => return Err("This Actor already liked it.".into()),
            LikeState::Unliking { .. } => return Err("An Unlike is still waiting for its result.".into()),
            LikeState::Liking => return Ok(LikeStep { key: self.key(actor, object)?, like: None }),
            LikeState::Unknown | LikeState::Unliked => {}
        }
        let key = new_key()?;
        self.0
            .execute(
                "INSERT INTO ap_my_likes (actor, object, state, like_iri, request_key) VALUES (?1, ?2, 'liking', NULL, ?3)
                 ON CONFLICT (actor, object) DO UPDATE SET state = 'liking', like_iri = NULL, request_key = excluded.request_key",
                params![actor, object, key],
            )
            .map_err(storage_error)?;
        Ok(LikeStep { key, like: None })
    }

    pub fn finish_like(&self, actor: &str, object: &str, result: &Submission) -> Result<LikeState, String> {
        match result {
            Submission::Accepted { location } => self.set(actor, object, "liked", location.as_deref())?,
            // Refused: nothing took effect, so the button goes back to what it was before (not known).
            Submission::Failed { .. } => self.forget(actor, object)?,
            _ => {}
        }
        self.state(actor, object)
    }

    /// Before sending an Undo: only a Like whose IRI this client was given can be named.
    pub fn begin_unlike(&self, actor: &str, object: &str) -> Result<LikeStep, String> {
        let like = match self.state(actor, object)? {
            LikeState::Unliking { like } => return Ok(LikeStep { key: self.key(actor, object)?, like: Some(like) }),
            LikeState::Liked { like: Some(like) } => like,
            LikeState::Liked { like: None } => return Err("The server did not say which Activity this Like is.".into()),
            _ => return Err("This client does not know a Like to undo.".into()),
        };
        let key = new_key()?;
        self.0
            .execute(
                "UPDATE ap_my_likes SET state = 'unliking', request_key = ?3 WHERE actor = ?1 AND object = ?2",
                params![actor, object, key],
            )
            .map_err(storage_error)?;
        Ok(LikeStep { key, like: Some(like) })
    }

    pub fn finish_unlike(&self, actor: &str, object: &str, like: &str, result: &Submission) -> Result<LikeState, String> {
        match result {
            Submission::Accepted { .. } => self.set(actor, object, "unliked", None)?,
            Submission::Failed { .. } => self.set(actor, object, "liked", Some(like))?,
            _ => {}
        }
        self.state(actor, object)
    }

    /// Take the server's answer (the Actor's effective Like IRI, or none) as the state, wherever the Like was made.
    /// A Like still waiting for its result keeps its key when the server has none yet, so pressing again resends
    /// the same request; a `200 + Location` replay names the Activity first answered, which may since be undone,
    /// so this answer, not the submission's, decides "Liked".
    pub fn settle(&self, actor: &str, object: &str, effective: Option<&str>) -> Result<LikeState, String> {
        let state = match (self.state(actor, object)?, effective) {
            (_, Some(_)) => "liked",
            (LikeState::Liking, None) => return Ok(LikeState::Liking),
            (_, None) => "unliked",
        };
        self.0
            .execute(
                "INSERT INTO ap_my_likes (actor, object, state, like_iri, request_key) VALUES (?1, ?2, ?3, ?4, NULL)
                 ON CONFLICT (actor, object) DO UPDATE SET state = excluded.state, like_iri = excluded.like_iri, request_key = NULL",
                params![actor, object, state, effective],
            )
            .map_err(storage_error)?;
        self.state(actor, object)
    }

    fn key(&self, actor: &str, object: &str) -> Result<String, String> {
        self.0
            .query_row(
                "SELECT request_key FROM ap_my_likes WHERE actor = ?1 AND object = ?2",
                params![actor, object],
                |row| row.get::<_, Option<String>>(0),
            )
            .map_err(storage_error)?
            .ok_or_else(|| "Local Like record is incomplete.".into())
    }

    fn set(&self, actor: &str, object: &str, state: &str, like: Option<&str>) -> Result<(), String> {
        self.0
            .execute(
                "UPDATE ap_my_likes SET state = ?3, like_iri = ?4, request_key = NULL WHERE actor = ?1 AND object = ?2",
                params![actor, object, state, like],
            )
            .map(|_| ())
            .map_err(storage_error)
    }

    fn forget(&self, actor: &str, object: &str) -> Result<(), String> {
        self.0
            .execute("DELETE FROM ap_my_likes WHERE actor = ?1 AND object = ?2", params![actor, object])
            .map(|_| ())
            .map_err(storage_error)
    }
}

fn new_key() -> Result<String, String> {
    let mut bytes = [0u8; 16];
    SystemRandom::new().fill(&mut bytes).map_err(|_| "Could not allocate a request key.")?;
    Ok(bytes.iter().map(|byte| format!("{byte:02x}")).collect())
}

fn storage_error(_: rusqlite::Error) -> String {
    "Local Like records are unavailable.".into()
}

#[cfg(test)]
mod tests {
    use super::*;

    const ME: &str = "https://a.test/actors/me";
    const NOTE: &str = "https://b.test/notes/1";

    fn store() -> LikeStore {
        LikeStore::with(Connection::open_in_memory().unwrap()).unwrap()
    }

    #[test]
    fn a_like_with_an_unknown_result_is_repeated_under_the_same_key() {
        let likes = store();
        assert_eq!(likes.state(ME, NOTE).unwrap(), LikeState::Unknown);
        let first = likes.begin_like(ME, NOTE).unwrap();
        assert_eq!(likes.finish_like(ME, NOTE, &Submission::Unknown).unwrap(), LikeState::Liking);
        // Pressing again sends the same request, so the server cannot record a second Like.
        assert_eq!(likes.begin_like(ME, NOTE).unwrap().key, first.key);
        let accepted = Submission::Accepted { location: Some("https://a.test/activities/9".into()) };
        assert_eq!(likes.finish_like(ME, NOTE, &accepted).unwrap(), LikeState::Liked { like: Some("https://a.test/activities/9".into()) });
        assert!(likes.begin_like(ME, NOTE).is_err());
        // Another Actor's button is its own.
        assert_eq!(likes.state("https://a.test/actors/other", NOTE).unwrap(), LikeState::Unknown);
    }

    #[test]
    fn an_undo_names_the_like_the_server_gave_and_a_refusal_restores_it() {
        let likes = store();
        likes.begin_like(ME, NOTE).unwrap();
        likes.finish_like(ME, NOTE, &Submission::Accepted { location: Some("https://a.test/activities/9".into()) }).unwrap();
        let undo = likes.begin_unlike(ME, NOTE).unwrap();
        assert_eq!(undo.like.as_deref(), Some("https://a.test/activities/9"));
        assert_eq!(likes.finish_unlike(ME, NOTE, "https://a.test/activities/9", &Submission::Unknown).unwrap(),
            LikeState::Unliking { like: "https://a.test/activities/9".into() });
        assert_eq!(likes.begin_unlike(ME, NOTE).unwrap().key, undo.key);
        assert_eq!(likes.finish_unlike(ME, NOTE, "https://a.test/activities/9", &Submission::Failed { status: 403 }).unwrap(),
            LikeState::Liked { like: Some("https://a.test/activities/9".into()) });
        let again = likes.begin_unlike(ME, NOTE).unwrap();
        assert_ne!(again.key, undo.key);
        assert_eq!(likes.finish_unlike(ME, NOTE, "https://a.test/activities/9", &Submission::Accepted { location: None }).unwrap(),
            LikeState::Unliked);
        // A refused Like leaves nothing behind; a Like without a Location cannot be undone from here.
        likes.begin_like(ME, "https://b.test/notes/2").unwrap();
        assert_eq!(likes.finish_like(ME, "https://b.test/notes/2", &Submission::Failed { status: 400 }).unwrap(), LikeState::Unknown);
        likes.begin_like(ME, "https://b.test/notes/3").unwrap();
        likes.finish_like(ME, "https://b.test/notes/3", &Submission::Accepted { location: None }).unwrap();
        assert!(likes.begin_unlike(ME, "https://b.test/notes/3").is_err());
    }

    #[test]
    fn the_servers_answer_settles_the_button_wherever_the_like_was_made() {
        let likes = store();
        // Liked on another device: the ledger names its IRI, so this device can undo it.
        assert_eq!(likes.settle(ME, NOTE, Some("https://a.test/activities/web")).unwrap(),
            LikeState::Liked { like: Some("https://a.test/activities/web".into()) });
        assert_eq!(likes.begin_unlike(ME, NOTE).unwrap().like.as_deref(), Some("https://a.test/activities/web"));
        // A replayed 200 named a Like that another device has since undone: the ledger says none, so not Liked.
        likes.finish_unlike(ME, NOTE, "https://a.test/activities/web", &Submission::Failed { status: 403 }).unwrap();
        assert_eq!(likes.settle(ME, NOTE, None).unwrap(), LikeState::Unliked);
        // A Like still waiting for its result keeps its key until the server records it.
        let pending = likes.begin_like(ME, NOTE).unwrap();
        assert_eq!(likes.settle(ME, NOTE, None).unwrap(), LikeState::Liking);
        assert_eq!(likes.begin_like(ME, NOTE).unwrap().key, pending.key);
    }
}
