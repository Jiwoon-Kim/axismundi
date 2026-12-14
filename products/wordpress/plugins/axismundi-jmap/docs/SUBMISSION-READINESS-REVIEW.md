# JMAP submission readiness review

This inventory proposes no changes to identifiers, routes, settings, or
capability URIs. The protocol does not make WordPress table names public.

| Contract | Current implementation | Recommendation |
| --- | --- | --- |
| Distribution identity | Plugin slug and text domain `axismundi-jmap`; Actors dependency declared in the main header. | Keep. |
| Discovery and REST | `/.well-known/jmap` redirects to `axismundi/jmap/v1/session`. Namespace root is the API POST; `upload/{accountId}`, `download/{accountId}/{blobId}/{name}?type={type}`, `eventsource?types={types}&closeafter={closeafter}&ping={ping}` are Session templates. | Keep; exercise canonical URLs with plain and pretty permalinks before release. |
| Todo management | `/todo/context`, `/todo/enable`, and the compatible `/todo` POST under the same namespace (`todo-admin.php`). | Document as WordPress/PoC routes, not portable JMAP endpoints. |
| Capabilities | Core, Blob, Blob2, Principals and principals:owner under `urn:ietf:params:jmap:`; Todo is `urn:com.example:jmap:todo`. Blob and Blob2 cannot be used together. FileNode is registered by its own plugin. | Keep current URIs and document the Todo example status. Verify final FileNode draft conformance separately. |
| Session identity | Credential `username` is the WordPress login; Account `name` prefers verified primary acct address, otherwise Actor display name (`accounts.php`). | Keep; neither is a durable Account key. |
| Account ID | `a` plus Actor identity row ID (`accounts.php`, Blob route patterns). The ID survives a DB-preserving move, but not a remapping import. Gaps and IDs of other identities prevent treating it as an exact Account count. | Decide before submission. An Actor UUID or independent assigned UUID avoids row-number coupling. A transition must include old binding lookup, policy/delegate refs, Blob authorizations, Todo account/Principal maps, FileNode tables, saved primaries and client state/cache keys. Don't change only the Session projection. |
| Blob ID | `b` plus SHA-256 (`blob-store.php`); per-Account access remains required. | Keep. A digest is not a capability or a secret. |
| Todo/Principal IDs | Todo `T` and TodoList `L` plus compact UUID; Principal `P` plus UUID (`modules/todo-poc`). | Keep and document as opaque. |
| State | Session state represents the Session projection. Todo/TodoList include revision, ACL revision and scoped MAC. Principal state hashes the visible Principal projection. FileNode has its own state implementation. | Treat every token as opaque; keep change semantics, not string layouts. |
| PHP extension surface | FileNode uses `axismundi_jmap_register`, registry capability/type/method/account-provider registration, Account access and Blob binding APIs; Blob reference-read and lookup-type filters provide its integration. | Document the consumed APIs with versioning. Treat `core_configuration`, policy projection, migration/report hooks and Todo commit signal as internal until explicitly supported. |
| Storage | `ax_jmap_accounts`, `ax_jmap_account_capabilities`, `ax_jmap_account_delegates`, blob and Todo tables, and `ax_jmap_*` options/usermeta retain persistent state. | Internal schema with migrations; no plugin or client should read these tables directly. |

## EventSource phase

The first in-process implementation uses existing Todo, TodoList and Principal
`/get` state readers. Blob methods do not expose a comparable type state; this
does not manufacture one. FileNode does not yet provide state to this stream.
There is no dependency on ActivityPub, Heartbeat or Notifications.

The endpoint is an authenticated REST GET. Rebuild the Account projection at
each sample, emit only requested, visible account/type states, and never send
stale entries after a grant disappears. Session changes still require refreshing
Session. The first event, or recovery after a mismatched Last-Event-ID, sends the
current filtered state rather than guessing missed deltas from a global journal.
Event IDs are signed hashes scoped to the user, not serialized permission data.

Use one nonblocking DB lease per site, one-second samples, a twelve-second stream
limit and a three-second retry hint. A competing connection gets 503/Retry-After.
Ping is independent of event IDs and zero disables it. The next request
reauthenticates; long connections are not a deployment requirement.

Before release, measure first-event latency, idle/existing-state reconnect,
proxy buffering (especially `closeafter=state`), simultaneous connections and
unrelated WordPress request latency on the target hosting stack. Use only an
approved staging run. If buffering or worker pressure makes streaming
unsuitable, prefer adaptive client polling over claiming real-time support.
`eventSourceUrl` is a Session member in RFC 8620, not an optional vendor
capability flag; dropping it would be a deliberate compatibility deviation.

PushSubscription is not enabled. It needs its own review of verification,
outbound URL validation, rate limits, encryption and expiry. The Notifications
plugin has application Web Push transport, but its subscription and notification
model is not JMAP state and must not become a JMAP dependency. Add an external
services disclosure if JMAP begins sending verification and state POSTs.

## Static-check exceptions

Todo patch paths are JSON members, not HTML (two findings on one line); the
translated copy error is a protocol type. Capability-conflict detail is JSON
problem text. Preserve those values on the wire. Private staging mkdir must
start at 0700, local Blob publication must rename atomically, and HTTP download
must stream without loading the whole file. No suppression is added.

## Fixture audit inventory

`rg -l 'wp_insert_user\(|wp_create_user\(' products/wordpress/plugins -g 'audit-*.php'`
found other-plugin audits that warrant fixture review, not confirmed failures:
Activities (20), Actors (32), Calendar (33), Contacts (7), FileNode (2),
Media Library (7), Notifications (7), Object Projections (11), PWA (3), and
S2S Bridge (10). Check for extra Accounts or cleanup that assumes signup has
no Actor. Do not delete actors by a user-owned scope.

The S3 settings-race failure is not a missing credential: the audit confirmed
signed write/read and mixed-backend downloads before the failing assertion. It
forces a direct option change during PUT, after the production code reserves a
pending row and checks the configuration under the store lock. The admin settings
flow separately refuses bucket changes while rows are present. Decide whether
arbitrary out-of-band option writes are supported before changing confirmation
semantics; this work leaves the store and the assertion unchanged.
