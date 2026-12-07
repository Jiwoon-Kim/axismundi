//! Local editable AS2 drafts. These are not observed server resources.
use std::{path::Path, time::Duration};

use ring::rand::{SecureRandom, SystemRandom};
use rusqlite::{Connection, OptionalExtension, params};
use serde::Serialize;
use serde_json::Value;

use super::submission::{Submission, outbox_submission};

const AS2_MEDIA_TYPE: &str = "application/activity+json";

#[derive(Serialize)]
pub struct DraftRow {
    pub key: String,
    #[serde(rename = "draftId")]
    pub draft_id: String,
    #[serde(rename = "mediaType")]
    pub media_type: String,
}

pub struct Draft {
    pub media_type: String,
    pub raw: String,
    pub document: Value,
    pub submission: Submission,
    pub actor_id: Option<String>,
}

pub struct DraftStore(Connection);

impl DraftStore {
    pub fn open(path: &Path) -> Result<Self, String> {
        let mut db = Connection::open(path).map_err(storage_error)?;
        db.busy_timeout(Duration::from_secs(3))
            .map_err(storage_error)?;
        let schema = db
            .transaction_with_behavior(rusqlite::TransactionBehavior::Immediate)
            .map_err(storage_error)?;
        schema
            .execute_batch(
                "CREATE TABLE IF NOT EXISTS ap_drafts (
            local_id INTEGER PRIMARY KEY AUTOINCREMENT,
            draft_id TEXT NOT NULL UNIQUE,
            document_json TEXT NOT NULL,
            media_type TEXT NOT NULL DEFAULT 'application/activity+json'
        )",
            )
            .map_err(storage_error)?;
        let has_media_type: bool = schema.query_row(
            "SELECT EXISTS(SELECT 1 FROM pragma_table_info('ap_drafts') WHERE name='media_type')",
            [], |row| row.get(0),
        ).map_err(storage_error)?;
        if !has_media_type {
            schema.execute_batch("ALTER TABLE ap_drafts ADD COLUMN media_type TEXT NOT NULL DEFAULT 'application/activity+json'")
                .map_err(storage_error)?;
        }
        let legacy: bool = schema.query_row("SELECT EXISTS(SELECT 1 FROM pragma_table_info('ap_drafts') WHERE name='resource_uri')", [], |row| row.get(0)).map_err(storage_error)?;
        if legacy {
            schema
                .execute_batch("ALTER TABLE ap_drafts RENAME COLUMN resource_uri TO draft_id")
                .map_err(storage_error)?;
        }
        schema
            .execute_batch(
                "CREATE TABLE IF NOT EXISTS ap_draft_submissions (
            local_id INTEGER PRIMARY KEY, actor_id TEXT NOT NULL, outcome TEXT NOT NULL
        )",
            )
            .map_err(storage_error)?;
        schema.commit().map_err(storage_error)?;
        Ok(Self(db))
    }

    pub fn list(&self) -> Result<Vec<DraftRow>, String> {
        let mut statement = self
            .0
            .prepare("SELECT local_id, draft_id, media_type FROM ap_drafts ORDER BY local_id DESC")
            .map_err(storage_error)?;
        let rows = statement
            .query_map([], |row| {
                Ok(DraftRow {
                    key: row.get::<_, i64>(0)?.to_string(),
                    draft_id: row.get(1)?,
                    media_type: row.get(2)?,
                })
            })
            .map_err(storage_error)?;
        rows.collect::<Result<_, _>>().map_err(storage_error)
    }

    pub fn read(&self, key: i64) -> Result<Draft, String> {
        let (media_type, raw): (String, String) = self
            .0
            .query_row(
                "SELECT media_type, document_json FROM ap_drafts WHERE local_id=?1",
                [key],
                |row| Ok((row.get(0)?, row.get(1)?)),
            )
            .optional()
            .map_err(storage_error)?
            .ok_or("Draft no longer exists.")?;
        let document = serde_json::from_str(&raw).unwrap_or(Value::Null);
        let (actor_id, submission) = self.outcome(key)?;
        Ok(Draft {
            media_type,
            raw,
            document,
            actor_id,
            submission,
        })
    }

    pub fn save(&self, key: Option<i64>, raw: String) -> Result<DraftRow, String> {
        if raw.len() > 1024 * 1024 {
            return Err("Draft exceeds 1 MiB.".into());
        }
        if let Some(key) = key {
            let (id, media_type): (String, String) = self
                .0
                .query_row(
                    "SELECT draft_id, media_type FROM ap_drafts WHERE local_id=?1",
                    [key],
                    |row| Ok((row.get(0)?, row.get(1)?)),
                )
                .optional()
                .map_err(storage_error)?
                .ok_or("Draft no longer exists.")?;
            let changed = self.0
                .execute(
                    "UPDATE ap_drafts SET document_json=?1 WHERE local_id=?2 AND NOT EXISTS (
                       SELECT 1 FROM ap_draft_submissions WHERE local_id=?2 AND json_extract(outcome, '$.state') != 'failed'
                    )",
                    params![raw, key],
                )
                .map_err(storage_error)?;
            if changed != 1 {
                return Err("This submission is locked.".into());
            }
            return Ok(DraftRow {
                key: key.to_string(),
                draft_id: id,
                media_type,
            });
        }
        let mut bytes = [0u8; 16];
        SystemRandom::new()
            .fill(&mut bytes)
            .map_err(|_| "Could not allocate a draft ID.")?;
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        let hex: String = bytes.iter().map(|byte| format!("{byte:02x}")).collect();
        let id = format!(
            "urn:uuid:{}-{}-{}-{}-{}",
            &hex[..8],
            &hex[8..12],
            &hex[12..16],
            &hex[16..20],
            &hex[20..]
        );
        self.0
            .execute(
                "INSERT INTO ap_drafts(draft_id, document_json, media_type) VALUES (?1, ?2, ?3)",
                params![id, raw, AS2_MEDIA_TYPE],
            )
            .map_err(storage_error)?;
        Ok(DraftRow {
            key: self.0.last_insert_rowid().to_string(),
            draft_id: id,
            media_type: AS2_MEDIA_TYPE.into(),
        })
    }

    pub fn begin_submission(
        &mut self,
        key: i64,
        actor_id: &str,
    ) -> Result<(String, String), String> {
        let tx = self
            .0
            .transaction_with_behavior(rusqlite::TransactionBehavior::Immediate)
            .map_err(storage_error)?;
        let (id, raw): (String, String) = tx
            .query_row(
                "SELECT draft_id, document_json FROM ap_drafts WHERE local_id=?1",
                [key],
                |row| Ok((row.get(0)?, row.get(1)?)),
            )
            .optional()
            .map_err(storage_error)?
            .ok_or("Draft no longer exists.")?;
        if !outbox_submission(&raw) {
            return Err("This composer can submit Notes, Create(Note), plain Likes and Undo by URI only.".into());
        }
        let changed = tx
            .execute(
                "INSERT INTO ap_draft_submissions VALUES (?1, ?2, '{\"state\":\"submitting\"}')
             ON CONFLICT(local_id) DO UPDATE SET outcome=excluded.outcome
             WHERE actor_id=excluded.actor_id AND json_extract(outcome, '$.state')='failed'",
                params![key, actor_id],
            )
            .map_err(storage_error)?;
        if changed != 1 {
            return Err("The submission is locked or belongs to another Actor.".into());
        }
        tx.commit().map_err(storage_error)?;
        Ok((id, raw))
    }

    pub fn finish_submission(&self, key: i64, result: &Submission) -> Result<(), String> {
        let value = serde_json::to_string(result).map_err(|_| "Could not record submission.")?;
        self.0
            .execute(
                "UPDATE ap_draft_submissions SET outcome=?1 WHERE local_id=?2",
                params![value, key],
            )
            .map_err(storage_error)?;
        Ok(())
    }

    fn outcome(&self, key: i64) -> Result<(Option<String>, Submission), String> {
        let row: Option<(String, String)> = self
            .0
            .query_row(
                "SELECT actor_id, outcome FROM ap_draft_submissions WHERE local_id=?1",
                [key],
                |row| Ok((row.get(0)?, row.get(1)?)),
            )
            .optional()
            .map_err(storage_error)?;
        let Some((actor, value)) = row else {
            return Ok((None, Submission::Draft));
        };
        let result =
            serde_json::from_str(&value).map_err(|_| "Could not read submission state.")?;
        // A persisted in-flight marker is also the crash-recovery lock.
        Ok((
            Some(actor),
            if result == Submission::Submitting {
                Submission::Unknown
            } else {
                result
            },
        ))
    }
}

fn storage_error(_: rusqlite::Error) -> String {
    "Local draft storage is unavailable.".into()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn interrupted_or_accepted_submission_cannot_be_sent_or_edited_again() {
        let store = &mut DraftStore(Connection::open_in_memory().unwrap());
        store.0.execute_batch("CREATE TABLE ap_drafts(local_id INTEGER PRIMARY KEY, draft_id TEXT, document_json TEXT, media_type TEXT);
            CREATE TABLE ap_draft_submissions(local_id INTEGER PRIMARY KEY, actor_id TEXT, outcome TEXT);").unwrap();
        let raw = r#"{"type":"Note","content":"Test"}"#;
        let key = store.save(None, raw.into()).unwrap().key.parse().unwrap();
        store
            .begin_submission(key, "https://example.test/actor")
            .unwrap();
        assert_eq!(store.read(key).unwrap().submission, Submission::Unknown);
        assert!(store.save(Some(key), raw.into()).is_err());
        assert!(
            store
                .begin_submission(key, "https://example.test/actor")
                .is_err()
        );
        let accepted = Submission::Accepted {
            location: Some("https://example.test/activity".into()),
        };
        store.finish_submission(key, &accepted).unwrap();
        assert_eq!(store.read(key).unwrap().submission, accepted);
        assert!(
            store
                .begin_submission(key, "https://example.test/actor")
                .is_err()
        );
        let invalid = store
            .save(None, r#"{"type":"#.into())
            .unwrap()
            .key
            .parse()
            .unwrap();
        assert_eq!(store.read(invalid).unwrap().raw, r#"{"type":"#);
        assert!(
            store
                .begin_submission(invalid, "https://example.test/actor")
                .is_err()
        );
    }

    #[test]
    fn persists_source_and_keeps_key_and_uri_stable() {
        let dir = std::env::temp_dir().join(format!("ax-ap-draft-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let path = dir.join("test.sqlite");
        let first = DraftStore::open(&path)
            .unwrap()
            .save(None, "{ \"type\": [\"Create\", \"Example\"] }".into())
            .unwrap();
        assert!(first.draft_id.starts_with("urn:uuid:"));
        assert_ne!(first.key, first.draft_id);
        let key = first.key.parse().unwrap();
        let store = DraftStore::open(&path).unwrap();
        let initial = store.read(key).unwrap();
        assert_eq!(initial.media_type, AS2_MEDIA_TYPE);
        assert_eq!(initial.raw, "{ \"type\": [\"Create\", \"Example\"] }");
        assert!(initial.document.get("id").is_none());
        let raw = format!(
            "{{\n  \"id\": \"{}\", \"type\": \"Collection\", \"extension\": true\n}}\n",
            "https://example.test/imported"
        );
        let imported = store.save(None, raw.clone()).unwrap();
        assert_ne!(imported.draft_id, "https://example.test/imported");
        assert_eq!(store.read(imported.key.parse().unwrap()).unwrap().raw, raw);
        let edited = store.save(Some(key), raw.clone()).unwrap();
        assert_eq!(edited.key, first.key);
        assert_eq!(edited.draft_id, first.draft_id);
        assert!(
            store
                .list()
                .unwrap()
                .iter()
                .any(|row| row.draft_id == first.draft_id)
        );
        assert_eq!(store.read(key).unwrap().raw, raw);
        drop(store);
        std::fs::remove_file(path).unwrap();
        std::fs::remove_dir(dir).unwrap();
    }
}
