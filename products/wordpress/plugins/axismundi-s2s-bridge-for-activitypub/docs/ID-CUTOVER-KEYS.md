# Actor ID cutover: signing-key rehearsal

0.2.0 retains AES-256-GCM. Provision an independent random 32-byte key,
base64-encoded as `AXISMUNDI_ACTORS_KEY_ENCRYPTION_KEY`, without logging
the value. Back it up separately from the DB. HKDF, a keyring, rewrapping,
and Ed25519 are outside this cutover.

1. Back up the database and preserve the old configuration. In the rehearsal,
   start with a system Actor whose existing private key opens using WP salts.
2. Install 0.2.0 and set `axismundi_activitypub_bridge_delivery_paused` to
   `1` with `wp option update` in the same SSH maintenance step. Do not set
   the new encryption constant before pausing and draining. New jobs still enqueue, and due jobs
   defer the same attempt. Manual retry is blocked. Quiesce any external
   delivery runners and wait for work already claimed (non-null lock tokens)
   to drain before changing configuration; the option does not interrupt a
   request already signing. Investigate stale claims instead of clearing them.
3. During the maintenance window define the constant, then validate that it
   strictly base64-decodes to exactly 32 bytes before any cutover write.
   Issue new keys for non-disabled, non-tombstone local Actors, including the
   system Actor. Retire old key rows. Do not change upstream keys. Upload the
   excluded `ap-cutover.php` and `inspect-ap-cutover.php` together to a
   non-public directory. Run `wp eval-file /path/ap-cutover.php live` for
   inventory, then `wp eval-file /path/ap-cutover.php live apply confirm`.
4. While paused, verify the stored keys decrypt and produce signatures verified
   by the public key advertised under each new Actor ID. Verify pending jobs
   were retained; old-ID jobs must not be replayed under new identities.
   Check surviving queued/retrying rows have a scheduled event: a failed cron
   write leaves the database row intact but may require rearming the event.
5. Delete the pause option only on success. On failure leave it set. If the DB
   transaction did not commit, restore the previous configuration and verify
   old signatures. If it committed, restore the pre-cutover DB and config
   together before resuming; removing the constant alone cannot reopen new keys.

