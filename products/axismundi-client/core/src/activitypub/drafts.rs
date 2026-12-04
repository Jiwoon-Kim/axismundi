//! Local editable AS2 drafts. These are not observed server resources.
use std::{path::Path, time::Duration};

use ring::rand::{SecureRandom, SystemRandom};
use rusqlite::{Connection, OptionalExtension, params};
use serde::Serialize;
use serde_json::Value;

const AS2_MEDIA_TYPE: &str = "application/activity+json";

#[derive(Serialize)]
pub struct DraftRow {
    pub key: String,
    pub id: String,
    #[serde(rename = "mediaType")]
    pub media_type: String,
}

pub struct Draft {
    pub media_type: String,
    pub raw: String,
    pub document: Value,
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
            resource_uri TEXT NOT NULL UNIQUE,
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
        schema.commit().map_err(storage_error)?;
        Ok(Self(db))
    }

    pub fn list(&self) -> Result<Vec<DraftRow>, String> {
        let mut statement = self
            .0
            .prepare(
                "SELECT local_id, resource_uri, media_type FROM ap_drafts ORDER BY local_id DESC",
            )
            .map_err(storage_error)?;
        let rows = statement
            .query_map([], |row| {
                Ok(DraftRow {
                    key: row.get::<_, i64>(0)?.to_string(),
                    id: row.get(1)?,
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
        let document = parse(&raw)?;
        Ok(Draft {
            media_type,
            raw,
            document,
        })
    }

    pub fn save(&self, key: Option<i64>, raw: String) -> Result<DraftRow, String> {
        parse(&raw)?;
        if let Some(key) = key {
            let (id, media_type): (String, String) = self
                .0
                .query_row(
                    "SELECT resource_uri, media_type FROM ap_drafts WHERE local_id=?1",
                    [key],
                    |row| Ok((row.get(0)?, row.get(1)?)),
                )
                .optional()
                .map_err(storage_error)?
                .ok_or("Draft no longer exists.")?;
            self.0
                .execute(
                    "UPDATE ap_drafts SET document_json=?1 WHERE local_id=?2",
                    params![raw, key],
                )
                .map_err(storage_error)?;
            return Ok(DraftRow {
                key: key.to_string(),
                id,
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
                "INSERT INTO ap_drafts(resource_uri, document_json, media_type) VALUES (?1, ?2, ?3)",
                params![id, raw, AS2_MEDIA_TYPE],
            )
            .map_err(storage_error)?;
        Ok(DraftRow {
            key: self.0.last_insert_rowid().to_string(),
            id,
            media_type: AS2_MEDIA_TYPE.into(),
        })
    }
}

fn parse(raw: &str) -> Result<Value, String> {
    if raw.len() > 1024 * 1024 {
        return Err("Draft exceeds 1 MiB.".into());
    }
    let value: Value = serde_json::from_str(raw).map_err(|err| format!("Invalid JSON: {err}"))?;
    if !value.is_object() || value.get("type").is_none() || value.get("@id").is_some() {
        return Err("Use a JSON object with a type and a compact id, if present.".into());
    }
    Ok(value)
}

fn storage_error(_: rusqlite::Error) -> String {
    "Local draft storage is unavailable.".into()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn persists_source_and_keeps_key_and_uri_stable() {
        let dir = std::env::temp_dir().join(format!("ax-ap-draft-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let path = dir.join("test.sqlite");
        let first = DraftStore::open(&path)
            .unwrap()
            .save(None, "{ \"type\": [\"Create\", \"Example\"] }".into())
            .unwrap();
        assert!(first.id.starts_with("urn:uuid:"));
        assert_ne!(first.key, first.id);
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
        assert_ne!(imported.id, "https://example.test/imported");
        assert_eq!(store.read(imported.key.parse().unwrap()).unwrap().raw, raw);
        let edited = store.save(Some(key), raw.clone()).unwrap();
        assert_eq!(edited.key, first.key);
        assert_eq!(edited.id, first.id);
        assert!(store.list().unwrap().iter().any(|row| row.id == first.id));
        assert_eq!(store.read(key).unwrap().raw, raw);
        drop(store);
        std::fs::remove_file(path).unwrap();
        std::fs::remove_dir(dir).unwrap();
    }
}
