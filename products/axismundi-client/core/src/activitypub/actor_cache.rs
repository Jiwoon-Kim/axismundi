//! Remote Actor documents kept on disk, so an author line or a Following row does not read the same Actor through
//! the proxy every time it is drawn.
//!
//! - Only Actor documents. Collections are never kept (their members change), and which collection an Actor is in
//!   is never answered from here: a Following list is read from the server each time it is opened.
//! - The Actor ledger: one record per Actor IRI, whoever signed in and whichever Actor read it, the acting Actor
//!   included (owner, 2026-11-30). An Actor document is public by its federation role; a refusal to one viewer is
//!   handled by dropping the record (`remove`) when that viewer's read is refused.
//! - The whole document is kept, not the name picked from it, so the language can be chosen again without a request.
//! - A copy is current until the next 04:00 device-local time after it was read. After that the next read asks the
//!   server again; a copy is never refreshed in bulk.
use std::{path::Path, time::Duration};

use chrono::{DateTime, Days, TimeZone};
use rusqlite::{Connection, OptionalExtension, params};
use serde_json::Value;

/// The device-local hour at which every copy read before it stops being current.
const REFRESH_HOUR: u32 = 4;

pub struct CachedActor {
    pub raw: String,
    pub document: Value,
    /// Unix seconds of the successful read this copy came from.
    pub fetched_at: i64,
}

pub struct ActorCache(Connection);

impl ActorCache {
    pub fn open(path: &Path) -> Result<Self, String> {
        let db = Connection::open(path).map_err(storage_error)?;
        Self::with(db)
    }

    fn with(db: Connection) -> Result<Self, String> {
        db.busy_timeout(Duration::from_secs(3)).map_err(storage_error)?;
        // The first table was keyed per login and viewer; its rows are only a cache and are read again.
        db.execute_batch(
            "DROP TABLE IF EXISTS ap_actor_cache;
             CREATE TABLE IF NOT EXISTS ap_actors (
                actor TEXT PRIMARY KEY NOT NULL,
                document_json TEXT NOT NULL,
                fetched_at INTEGER NOT NULL
            )",
        )
        .map_err(storage_error)?;
        Ok(Self(db))
    }

    pub fn get(&self, actor: &str) -> Result<Option<CachedActor>, String> {
        let row: Option<(String, i64)> = self
            .0
            .query_row(
                "SELECT document_json, fetched_at FROM ap_actors WHERE actor = ?1",
                params![actor],
                |row| Ok((row.get(0)?, row.get(1)?)),
            )
            .optional()
            .map_err(storage_error)?;
        // A row that no longer parses is treated as absent; the next read replaces it.
        Ok(row.and_then(|(raw, fetched_at)| {
            let document = serde_json::from_str(&raw).ok()?;
            Some(CachedActor { raw, document, fetched_at })
        }))
    }

    pub fn put(&self, actor: &str, raw: &str, fetched_at: i64) -> Result<(), String> {
        self.0
            .execute(
                "INSERT INTO ap_actors (actor, document_json, fetched_at) VALUES (?1, ?2, ?3)
                 ON CONFLICT (actor) DO UPDATE SET document_json = excluded.document_json, fetched_at = excluded.fetched_at",
                params![actor, raw, fetched_at],
            )
            .map(|_| ())
            .map_err(storage_error)
    }

    /// For an explicit refusal or deletion: the old copy must not be shown in its place.
    pub fn remove(&self, actor: &str) -> Result<(), String> {
        self.0
            .execute("DELETE FROM ap_actors WHERE actor = ?1", params![actor])
            .map(|_| ())
            .map_err(storage_error)
    }
}

/// The most recent 04:00 in `now`'s time zone at or before `now`, as Unix seconds. On a day where 04:00 does not exist
/// (a DST gap) the first valid instant after it counts.
pub fn refresh_boundary<Tz: TimeZone>(now: &DateTime<Tz>) -> i64 {
    let zone = now.timezone();
    let at = |date: chrono::NaiveDate| {
        let local = date.and_hms_opt(REFRESH_HOUR, 0, 0).expect("valid hour");
        zone.from_local_datetime(&local)
            .earliest()
            .or_else(|| zone.from_local_datetime(&(local + chrono::Duration::hours(1))).earliest())
            .map(|instant| instant.timestamp())
    };
    let today = now.date_naive();
    match at(today) {
        Some(boundary) if boundary <= now.timestamp() => boundary,
        _ => today.checked_sub_days(Days::new(1)).and_then(at).unwrap_or(i64::MIN),
    }
}

/// Whether a copy read at `fetched_at` is still current now, by the device's own clock and time zone.
pub fn is_current_now(fetched_at: i64) -> bool {
    is_current(fetched_at, &chrono::Local::now())
}

/// Now, as the Unix seconds a successful read is stored with.
pub fn now_seconds() -> i64 {
    chrono::Utc::now().timestamp()
}

/// Whether a copy read at `fetched_at` is still current at `now`.
pub fn is_current<Tz: TimeZone>(fetched_at: i64, now: &DateTime<Tz>) -> bool {
    fetched_at >= refresh_boundary(now)
}

fn storage_error(_: rusqlite::Error) -> String {
    "Local Actor cache is unavailable.".into()
}

#[cfg(test)]
mod tests {
    use super::*;
    use chrono::FixedOffset;

    fn seoul(text: &str) -> DateTime<FixedOffset> {
        DateTime::parse_from_rfc3339(text).unwrap()
    }

    #[test]
    fn a_copy_is_current_until_the_next_four_in_the_morning() {
        let read_at_night = seoul("2026-12-07T23:30:00+09:00").timestamp();
        // Same night, and the small hours before 04:00: still current.
        assert!(is_current(read_at_night, &seoul("2026-12-08T03:59:59+09:00")));
        // From 04:00 on, the next read asks again — even though it is only four and a half hours old.
        assert!(!is_current(read_at_night, &seoul("2026-12-08T04:00:00+09:00")));
        // Read after 04:00: current all day, until the next 04:00.
        let read_in_the_morning = seoul("2026-12-08T04:10:00+09:00").timestamp();
        assert!(is_current(read_in_the_morning, &seoul("2026-12-08T23:59:00+09:00")));
        assert!(!is_current(read_in_the_morning, &seoul("2026-12-09T04:00:00+09:00")));
    }

    #[test]
    fn one_record_per_actor_iri() {
        let cache = ActorCache::with(Connection::open_in_memory().unwrap()).unwrap();
        cache.put("https://b.test/u/bob", r#"{"name":"Bob"}"#, 10).unwrap();
        assert_eq!(cache.get("https://b.test/u/bob").unwrap().unwrap().document["name"], "Bob");
        cache.put("https://b.test/u/bob", r#"{"name":"Robert"}"#, 20).unwrap();
        let updated = cache.get("https://b.test/u/bob").unwrap().unwrap();
        assert_eq!((updated.document["name"].as_str(), updated.fetched_at), (Some("Robert"), 20));
        cache.remove("https://b.test/u/bob").unwrap();
        assert!(cache.get("https://b.test/u/bob").unwrap().is_none());
    }
}
