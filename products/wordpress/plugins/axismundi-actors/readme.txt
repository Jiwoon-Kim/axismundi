=== Axismundi Actors ===
Contributors: kimjiwoon
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.3.1
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Tags: activitypub, identity, actor, federation

Identity registry for Axismundi: an immutable Actor URI and an optional profile address.

== Description ==

Axismundi Actors gives every identity this site knows about **one stable identity
record** and an optional **human profile hub** (`/@handle/`), without collapsing that identity
into the WordPress user account and without owning the content it points at.

Each domain plugin keeps its own storage and screens; Actors holds identity and wires
each archive in as a **projection** (for example, Posts and Media) under one actor. The
identity URI (`/actors/{uuid}`, with `/?ax_actor={uuid}` as the plain fallback) is
derived from an immutable UUID. New users get a public Person Actor at signup, without
needing a handle. A handle adds a profile address and WebFinger discovery; it can be
changed, but not cleared once set. Changing it does not change the Actor URI, and the
old handle becomes available for reuse.

= What this version does =

* A public identity record for each **new local person**, independent of their
  WordPress user account. Registering a handle is optional.
* **Managed actors** -- a Group, Organization or Service that belongs to no single user
  and is administered by the people listed as its managers.
* An **acting Actor** switch in the admin bar, so somebody who manages more than one
  identity can choose which one they are working as. It is not an account switch: no
  password is shared and the WordPress user does not change.
* **WebFinger** and **NodeInfo** endpoints, so other servers can find the identities
  this site publishes.
* A **cache of remote actors** this site has been asked about, with cached copies of
  their avatar and header images, and their follower/following counts where they
  publish them.
* Profile links with **`rel="me"` verification**, checked against the page the person
  entered.
* A **JSContact Card** at `/@handle.jscontact` for a local public Actor.

= Person featured =

Person Actors can curate up to five publicly readable Objects of their own in a
`featured` OrderedCollection. Membership belongs to this plugin; Activities owns
authenticated Add/Remove submission and immutable history, and Object Projections
owns the public representation. Remote Person featured lists are observations,
reconciled from complete bounded snapshots rather than guessed from delivery order.
Group featured, featured tags and moderator collections are not implemented here.

= What this version does not do =

This plugin maintains Actor identities and their signing keys, not the activity
ledger, inbox and outbox processing, or federation delivery. Those belong to other
plugins in the Axismundi suite. A local Actor with an Actors-owned signing key can
advertise its public key without the S2S Bridge.

= Data, and what happens when a user is deleted =

Deleting a WordPress user does not delete the identity it belonged to. The identity is
**tombstoned** instead: the record stays, marked as gone, and its URI keeps answering as
gone rather than as never having existed. That is deliberate. An address that has been
published to other servers should be able to say "this person is no longer here"; an
address that simply disappears tells a reader nothing, and the same UUID could later be
handed to somebody else.

== Installation ==

ActivityPub federation requires pretty permalinks. Inbox signature verification does not support plain `?rest_route=` URLs.

1. Upload the plugin folder to `/wp-content/plugins/`, or install it through
   **Plugins > Add New**.
2. Activate it through the **Plugins** screen.
3. Go to **Actors > Actor Profile** to edit your Actor and optionally register a handle.
4. Optionally, go to **Actors > Managed actors** to create a Group, Organization or
   Service that is not tied to one account.

Activation creates this plugin's own database tables. Nothing is contacted on the
internet during installation.

== External services ==

This plugin contacts other websites, and only ever reads from them -- every request is a
`GET`, and nothing about your site's content or your users is sent as data. As with any
outgoing HTTP request, the server being contacted receives **your site's IP address**,
and a `User-Agent` header naming this plugin, its version, and **your site's home URL**,
which is how that server can tell who asked. The address of the site being contacted is
always one that somebody at your site entered or that a request to your site named.

* **Discovering somebody at another site.** When a remote address (`@name@example.com`)
  or a remote profile is looked up, this plugin reads that server's WebFinger document
  (`/.well-known/webfinger`), its actor document, and its NodeInfo document. What is
  stored locally is a copy of that public actor document: handle, display name, summary,
  profile URL, and the addresses on it.
* **Signed lookups.** If a transport plugin is active, such as Axismundi S2S Bridge for
  ActivityPub, the actor document request may be signed with an Actor's key when an
  administrator looks a remote Actor up or an authenticated client requests a Follow or
  Block of an unknown remote Actor URI through Axismundi Activities. The remote server
  then learns which local Actor made the request. WebFinger, NodeInfo and scheduled
  refreshes are never signed.
* **Avatar and header images.** Images named by a cached remote actor are downloaded and
  stored in this site's uploads directory, so that showing them does not send your
  visitors' browsers to another server. This happens in the background, on a scheduled
  task, after the actor has been cached.
* **Follower and following counts.** Where a cached remote actor publishes its follower
  or following collection, the collection is read for its `totalItems` number, hourly on
  a scheduled task. Nothing but the number is kept.
* **Verifying a profile link.** When somebody adds a link to their own profile and asks
  for it to be verified, the page at that address is fetched once and checked for a
  `rel="me"` link back to their profile. Only that page is read, and only when asked.

Every one of these requests goes through `wp_safe_remote_get()`, is limited in size, and
is refused for any address inside your own network. Which sites are contacted therefore
depends entirely on which remote identities are looked up at your site; this plugin has
no service of its own, and sends nothing to its author. Each server contacted is somebody
else's, run under its own terms of service and privacy policy.

Outbound Activity delivery is handled by the federation transport and disclosed by
that plugin. This section covers only the remote reads made by Actors.

== Changelog ==

= 0.3.1 =
* New WordPress users get a public Person Actor at signup. Handles are optional for managing an Actor and acting as it.
* Handles can be changed without changing the Actor URI. WebFinger follows the current handle, and upgrades repair missing or outdated local account addresses. Deleted Actors no longer retain handles.
* The handle editor shows the domain and WebFinger URL, and recognizes the Actor's current handle during availability checks.
* The admin menu is now Actors. Administrators can edit Actor author attribution without changing who may act as the Actor, and manage supported collection attachments.
* Actor documents advertise Actors-owned public keys without the S2S Bridge and omit unavailable profile links and usernames.

= 0.3.0 =
* Requires Object Projections 0.3.0 for Featured Object resolution; with an older version the feature pauses and an admin notice says why.
* A local Actor may act before it registers a handle; the handle stays what makes it discoverable through WebFinger. Remote Actors no longer need a handle to be stored.
* The Actor ledger answers on the same Actor paths with ?context=edit, and imports a remote Actor there.
* List the members of an Actor's Following collection (collection=<uuid>) with search, type and status filters, sorted by type, then name. Requires Axismundi Activities.
* A transport plugin may sign the remote Actor document request when an administrator looks an Actor up while acting as one of their Actors. Scheduled refreshes are never signed.
* Stop redirecting author archives to an Actor profile, and skip malformed primary acct candidates.

= 0.2.0 =
* Incompatible upgrade: local ids move to axismundi/activitypub/{actors,activities,objects,collections}/{uuid}. Remote servers see the new ids as new Actors; earlier follows and federated copies do not carry over.
* Local Actor documents advertise new ids, publicKey ids and collection URLs; a collection is advertised only where the Actor supports it.
* Register featured and moderators as collection providers for the Activities collection registry.
* Requires pretty permalinks: under plain permalinks inbox signatures cannot be verified.

= 0.1.10 =
* Retire the legacy actor_scope column once Account access relations are installed; access to an Actor is answered by those relations.
* Allow a local Actor to be published before it registers a handle.
* Refuse WordPress user Account roles on the system Actor.
* Search the local Actors a user may be assigned as a publishing Actor.
* Link Group profiles to the /group/@handle route that serves them.
* Fix a fatal error when remote Actor images were cached outside wp-admin, such as during cron.
* Drop JMAP names from the wp-admin Account switcher: its screen is now axismundi-switch-account and the earlier axismundi-jmap-accounts URL is gone.
* Remove the All Accounts screen, which listed another plugin's JMAP Account table; administrators land on Local Actors.

= 0.1.9 =
* Advertise ActivityPub collections under the protocol-named REST namespace without changing Actor identities.
* Serve NodeInfo 2.1 under axismundi/nodeinfo and advertise it through the well-known discovery document.
* Redirect the previous NodeInfo document route to its new address.

= 0.1.8 =
* Separate Actor-owned identifiers and profile evidence from Object identifiers, preserving existing Actor IDs and URIs during migration.
* Support multiple Accounts per WordPress User, explicit operating permissions and a separate system Application Actor.
* Add Community federation profiles, ordered moderator collections, featured collections and explicit legacy Community migration.
* Add administrator-only storage diagnostics and keep WordPress User avatars independent from Actor profile images.
* Sanitize the Account selection nonce before verification.

= 0.1.3 =
* Extend the shared identity namespace for Object projections while keeping identity
  records independent from expiring remote observations.
* Resolve collection-backed delivery recipients with bounded traversal and explicit
  completion, without treating cached remote actors as automatically addressable.
* Keep local Actor advertisement separate from ActivityPub transport ownership and
  let the integration application declare its NodeInfo software version.

Earlier releases are recorded in changelog.txt.

= 0.1.1 =
* Sanitize filtered Actor display names and biographies immediately before rendering.
* Harden route parsing and align Group Directory render-template variable prefixes.

= 0.1.0 =
* First release.
* Identity records and profile hubs (`/@handle/`) for local people, built from the
  WordPress user account without becoming it, plus an immutable identity URI at
  `/actors/{uuid}` that survives a username change.
* Managed actors -- a Group, Organization or Service belonging to no single user and
  administered by the people listed as its managers.
* An acting Actor switch in the admin bar, checked again on every read so that a
  revoked manager stops publishing as that identity immediately.
* WebFinger and NodeInfo endpoints, and a JSContact Card at `/@handle.jscontact` for a
  local public Actor.
* Bounded discovery and caching of remote actors, with local copies of their avatar and
  header images and their published follower and following counts.
* Profile fields with `rel="me"` link verification.
* Deleting a WordPress user tombstones its identity rather than removing it, so an
  address that has been published answers as gone instead of as never having existed.
