//! Local editable AS2 drafts. These are not observed server resources.
use std::{path::Path, time::Duration};

use ring::rand::{SecureRandom, SystemRandom};
use rusqlite::{Connection, OptionalExtension, params};
use serde::Serialize;
use serde_json::Value;

#[derive(Serialize)]
pub struct DraftRow {
    pub key: String,
    pub id: String,
}

pub struct Draft {
    pub id: String,
    pub raw: String,
    pub document: Value,
}

pub struct DraftStore(Connection);

impl DraftStore {
    pub fn open(path: &Path) -> Result<Self, String> {
        let db = Connection::open(path).map_err(storage_error)?;
        db.busy_timeout(Duration::from_secs(3))
            .map_err(storage_error)?;
        db.execute_batch(
            "CREATE TABLE IF NOT EXISTS ap_drafts (
            local_id INTEGER PRIMARY KEY AUTOINCREMENT,
            resource_uri TEXT NOT NULL UNIQUE,
            document_json TEXT NOT NULL
        )",
        )
        .map_err(storage_error)?;
        Ok(Self(db))
    }

    pub fn list(&self) -> Result<Vec<DraftRow>, String> {
        let mut statement = self
            .0
            .prepare("SELECT local_id, resource_uri FROM ap_drafts ORDER BY local_id DESC")
            .map_err(storage_error)?;
        let rows = statement
            .query_map([], |row| {
                Ok(DraftRow {
                    key: row.get::<_, i64>(0)?.to_string(),
                    id: row.get(1)?,
                })
            })
            .map_err(storage_error)?;
        rows.collect::<Result<_, _>>().map_err(storage_error)
    }

    pub fn read(&self, key: i64) -> Result<Draft, String> {
        let (id, raw): (String, String) = self
            .0
            .query_row(
                "SELECT resource_uri, document_json FROM ap_drafts WHERE local_id=?1",
                [key],
                |row| Ok((row.get(0)?, row.get(1)?)),
            )
            .optional()
            .map_err(storage_error)?
            .ok_or("Draft no longer exists.")?;
        let document = parse(&raw)?;
        Ok(Draft { id, raw, document })
    }

    pub fn save(&self, key: Option<i64>, raw: String) -> Result<DraftRow, String> {
        let document = parse(&raw)?;
        if let Some(key) = key {
            let current = self.read(key)?;
            if document["id"].as_str() != Some(current.id.as_str()) {
                return Err("The draft ID cannot be changed.".into());
            }
            self.0
                .execute(
                    "UPDATE ap_drafts SET document_json=?1 WHERE local_id=?2",
                    params![raw, key],
                )
                .map_err(storage_error)?;
            return Ok(DraftRow {
                key: key.to_string(),
                id: current.id,
            });
        }
        if document.get("id").is_some() {
            return Err("Omit the ID when creating a draft; a local ID will be assigned.".into());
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
        // Insert only the assigned member; preserve the rest of the editor's original bytes.
        let opening = raw.find('{').ok_or("Draft must be a JSON object.")?;
        let raw = format!(
            "{}\"id\":\"{id}\",{}",
            &raw[..=opening],
            &raw[opening + 1..]
        );
        if raw.len() > 1024 * 1024 {
            return Err("Draft exceeds 1 MiB.".into());
        }
        self.0
            .execute(
                "INSERT INTO ap_drafts(resource_uri, document_json) VALUES (?1, ?2)",
                params![id, raw],
            )
            .map_err(storage_error)?;
        Ok(DraftRow {
            key: self.0.last_insert_rowid().to_string(),
            id,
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
        let raw = format!(
            "{{\n  \"id\": \"{}\", \"type\": \"Collection\", \"extension\": true\n}}\n",
            first.id
        );
        assert!(
            store
                .save(Some(key), r#"{"id":"wrong","type":"Note"}"#.into())
                .is_err()
        );
        let edited = store.save(Some(key), raw.clone()).unwrap();
        assert_eq!(edited.key, first.key);
        assert_eq!(edited.id, first.id);
        assert_eq!(store.list().unwrap()[0].id, first.id);
        assert_eq!(store.read(key).unwrap().raw, raw);
        drop(store);
        std::fs::remove_file(path).unwrap();
        std::fs::remove_dir(dir).unwrap();
    }
}
