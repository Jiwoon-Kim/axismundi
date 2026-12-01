-- Run on the pre-cutover database with wp db query < ap-cutover-staging-counts.sql.
-- Replace wp_ if the site has a different prefix. No data or schema changes.
-- Calendar and Contacts are absent on staging; use the PHP audit on the rehearsal
-- DB for optional plugin columns and exact JSON member counts.
START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY;

SELECT 'local_outbound_activity' AS candidate, COUNT(*) AS rows_count
FROM wp_ax_activities WHERE direction = 'outbound' AND local_uuid IS NOT NULL
UNION ALL
SELECT 'local_objects', COUNT(*) FROM wp_ax_local_objects
UNION ALL
SELECT 'local_object_projections', COUNT(*) FROM wp_ax_objects
WHERE origin = 'local' AND source_owner = 'axismundi-object-projections' AND source_kind = 'local-object'
UNION ALL
SELECT 'actor_uri_rekey', COUNT(*) FROM wp_ax_actors WHERE origin = 'local'
UNION ALL
SELECT 'actor_endpoints_rekey', COUNT(*) FROM wp_ax_actor_endpoints e
JOIN wp_ax_actors a ON a.identity_id = e.identity_id WHERE a.origin = 'local';

SELECT COALESCE(s.origin, 'unresolved') AS subject_origin,
       COALESCE(o.origin, 'unresolved') AS object_origin, COUNT(*) AS rows_count
FROM wp_ax_activity_relations r
LEFT JOIN wp_ax_actors s ON s.canonical_uri_hash = r.subject_actor_uri_hash
  AND BINARY s.canonical_uri = BINARY r.subject_actor_uri
LEFT JOIN wp_ax_actors o ON o.canonical_uri_hash = r.object_actor_uri_hash
  AND BINARY o.canonical_uri = BINARY r.object_actor_uri
WHERE r.relation_type = 'follow'
GROUP BY s.origin, o.origin ORDER BY s.origin, o.origin;

SELECT CASE WHEN k.id IS NULL THEN 'first_issue' ELSE 'reissue' END AS operation,
       COUNT(*) AS rows_count
FROM wp_ax_actors a LEFT JOIN wp_ax_actor_signing_keys k
  ON k.id = a.local_signing_key_id AND k.identity_id = a.identity_id AND k.retired_at IS NULL
WHERE a.origin = 'local' AND a.status NOT IN ('tombstone','disabled')
GROUP BY operation ORDER BY operation;

SELECT d.status, CASE WHEN d.status = 'failed' THEN 'preserve_no_retry' ELSE 'close' END AS disposition,
       COUNT(*) AS rows_count, COUNT(d.lock_token) AS claimed
FROM wp_axismundi_activitypub_bridge_deliveries d
JOIN wp_ax_actors a ON a.canonical_uri_hash = d.actor_uri_hash
  AND BINARY a.canonical_uri = BINARY d.actor_uri
WHERE a.origin = 'local' AND d.status IN ('queued','retrying','failed') AND d.undo_status <> 'canceled'
GROUP BY d.status ORDER BY d.status;

ROLLBACK;
