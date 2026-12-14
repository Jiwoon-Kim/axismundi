=== Axismundi S2S Bridge for ActivityPub ===
Contributors: kimjiwoon
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.1
Requires Plugins: activitypub, axismundi-actors, axismundi-object-projections, axismundi-activities
Stable tag: 0.3.1
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Tags: activitypub, federation, compatibility, adapter

Connects Axismundi's actors, objects, and activities to the ActivityPub plugin for server-to-server federation.

== Description ==

This plugin provides server-to-server inbox POSTs and outbound delivery by using
the **official ActivityPub plugin** for signature verification and signing.
Axismundi Actors, Object Projections and Activities work without this Bridge and
retain ownership of Actor documents, local collections and the Activity ledger.

The division is worth stating precisely, because "which plugin sends it" and "which plugin
signs it" have different answers.

= Receiving =

Each local Actor advertises its own UUID-addressed Inbox route. POST uses the installed
official plugin's request schema and HTTP Signature verifier on the original request;
it does not redirect a signed request. The verifier's configured deferral policy still applies.
Existing official per-user and shared routes remain compatibility receivers and hand their
verified deliveries to the same Axismundi ledger. Official domain handlers remain dormant.

Actor Inbox GET requires the authenticated local user's Account access relationship.
It returns private, non-cacheable receipt pages and removes blind recipient metadata.
Remote-principal authorization and mailbox read-state are not implemented.

An Activity that arrives twice is acknowledged twice and recorded once. The ledger is keyed by
the Activity's own URI. Per-Actor receipt membership is stored separately and atomically.
Historical backfill is explicit and bounded, and cannot reconstruct recipients that were
never recorded in addressing or route metadata.

= Sending =

Here it is the other way round. **This plugin opens the connection.** When Axismundi
Activities commits an outbound Activity, one row is written to a transport queue owned by this
plugin, and a background worker POSTs the JSON-LD to each recipient inbox. **The official
plugin signs it**: the signing key reference and the key itself go out with the request, and
that plugin's request-signing filter turns them into an HTTP Signature header.

Axismundi Actors owns its local Actors' signing keys. Legacy identities bound to the
official plugin still use that plugin's keys. The Bridge reads private key material
into memory when it signs a request and never stores it in the delivery queue.

Recipients come from the Activity itself: the actors it is addressed to, the actor a Follow or
Block is about, and -- only when it addresses the public collection or the sender's own
followers -- that sender's accepted followers. Each address is resolved to the inbox of an
Actor this site has already cached, and duplicates collapse, so one Activity reaches one inbox
once.

= What is not guaranteed =

Sending a `Delete` or an `Undo` tells other servers what happened. It cannot make them act on
it. A server holding your post may keep it, may have passed it on already, and may be
unreachable when the Delete goes out. Delivery is attempted on a bounded retry schedule and
then given up on. Federation is a request made to other people's computers, not control over
them.

= What this is not =

This plugin does not provide a client, an Inbox read collection, or its own signature
implementation. Object Projections serves Inbox reads; the official plugin provides signature
verification and signing. Axismundi Activities owns the ledger, so delivery success or
failure changes the queue row, not the record of what happened.

== Installation ==

ActivityPub federation requires pretty permalinks. Inbox signature verification does not support plain `?rest_route=` URLs.

1. Install and activate the **ActivityPub** plugin, then **Axismundi Actors**, **Axismundi
   Object Projections** and **Axismundi Activities**, each at version 0.3.1 or newer.
2. Upload this plugin folder to `/wp-content/plugins/`, or install it through
   **Plugins > Add New**, then activate it.
3. Use a public Actor to federate. Actor addresses and keys come from the core
   plugins. The Bridge adds shared Inbox discovery and requires usable signing
   keys for delivery.
4. The transport queue is readable, read-only, from this plugin's administration screen.

Activation creates this plugin's own delivery table. Nothing is contacted on the internet
during installation.

If you installed a prerelease under the previous folder name, deactivate that copy before
activating this one. The new folder is a separate plugin entry in WordPress; it uses the
same settings and delivery table. Do not activate both copies together.

== External services ==

This plugin sends your site's public content to other servers on the Fediverse. That is what it
is for, so it is worth being exact about what leaves and when.

* **What is sent.** The ActivityStreams JSON-LD of an Activity your site produced -- publishing,
  editing, deleting, following, liking, announcing, replying -- as an HTTP `POST` to each
  recipient's inbox, signed with your Actor's key so the receiving server can tell it really
  came from you. As with any HTTP request, the receiving server also learns your site's IP
  address.
* **Who receives it.** The servers of the actors the Activity is addressed to, and, for a public
  post or a followers-addressed Activity, the servers of your accepted followers.
  An Activity need not be public to be delivered to its intended recipients.
* **When.** On a background task shortly after the Activity is recorded, never while somebody is
  waiting for a page. Failures are retried on a bounded, widening schedule and then left in a
  dead-letter state an administrator can inspect and retry once.
* **Signed reads.** When an application signed in to your site reads a remote ActivityStreams
  address through Object Projections' proxyUrl, or an administrator acting as one of their Actors
  looks up a remote Actor, or an authenticated client follows or blocks an unknown
  remote Actor URI, this plugin may sign that `GET` with the Actor's key. The remote server
  learns which of your Actors read it. Scheduled refreshes, WebFinger and NodeInfo are not signed.
* **What is stored here.** The queue row keeps the payload that was sent, the inboxes still to
  try, the attempt count, and a short sanitized description of the last failure. It never keeps
  key material.

**There is no Axismundi service.** Nothing is sent to this plugin's author and no central server
is involved. Every server your site talks to is somebody else's, reached because somebody there
follows you or because you addressed them, and each is run under its own terms of service and
privacy policy. What they do with what you send -- how long they keep it, who they show it to,
whether they honour a later Delete -- is theirs to decide, not yours and not this plugin's.

The Bridge handles S2S Inbox POSTs using the official plugin's verifier. Verified
deliveries go to the Axismundi ledger.

== Changelog ==

= 0.3.1 =
* Use the Actor Inbox URL and public key supplied by the core plugins, preserving the existing Inbox URL and signing key ID.
* Advertise the shared Inbox and continue to handle S2S Inbox POSTs and remote delivery.
* Requires Axismundi Actors, Object Projections and Activities 0.3.1 or newer.

= 0.3.0 =
* Requires Axismundi Actors, Object Projections and Activities 0.3.0. With an older version this plugin pauses, the rest of the site keeps running, and an admin notice says why. It resumes by itself once they are updated.
* Sign proxied reads and an administrator's remote Actor lookups with the reading Actor's key.
* Accept the shared inbox at its collection address, and acknowledge an inbound Activity whose id is already recorded with 202.

= 0.2.0 =
* Verify signed POSTs to the new collection inboxes with the original request.
* Add a delivery pause for key and id changes; paused jobs keep their attempt number and manual retry is refused.
* Requires pretty permalinks.
* Retire the one-time official ActivityPub importer; old relationships and Inbox records are not replayed under new Actor IDs.

= 0.1.6 =
* Use the plugin prefix for every option, setting, custom table and nonce name.
* Remove a migration that only read data from unreleased development builds.

= 0.1.5 =
* Rename the plugin and distribution slug to clarify that this is a third-party server-to-server integration.

= 0.1.4 =
* First public release.
* Own the advertised Actor and shared Inbox POST endpoints under axismundi/activitypub, retaining previous POST receivers without redirects.
* Delegate Inbox collection GET representations to Object Projections.
* Inspect paginated per-Inbox outcomes and cancel unclaimed deliveries when no recipient could have accepted them. Cancellation leaves the Activity ledger unchanged.
* Add a shared Inbox collection disclosure setting, enabled by default, without backfilling historical receipt provenance.

* Delegate HTTP Signature verification to the official ActivityPub plugin and record verified Activities in the Axismundi ledger.
* A transport queue of its own for outbound delivery, with an atomic single-worker claim, a
  bounded widening retry schedule, a dead-letter state, and a one-shot administrator retry.
* Outbound requests are signed by the official plugin's filter using keys read from its key
  store in memory; the queue stores payloads and recipients and never key material.
* Recipients are resolved from the Activity's own audience, expanding the public and followers
  collections to accepted follower inboxes only at the transport boundary, deduplicated so one
  Activity reaches one inbox once.
* An Actor whose public key cannot yet be projected advertises no inbox, endpoints, publicKey or
  WebFinger self link, and sends nothing, so that no remote server caches a keyless document.
* Migration of provisional and legacy outbox jobs into the transport queue without deleting
  their source rows.
