=== Axismundi Activities ===
Contributors: kimjiwoon
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.3.1
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Tags: activitypub, activitystreams, federation, social

Records ActivityStreams activities and derives social relationship state, without owning network transport or delivery.

== Description ==

Axismundi Activities is the **ledger**: an append-only, URI-keyed record of things that
happened -- somebody followed somebody, liked something, announced something, replied,
withdrew one of those -- and the relationship state derived from reading it back.

It owns authenticated client submissions and local Inbox receipts, not the S2S
transport or delivery queue. An Activity is written once and never edited;
undoing something is a new Activity rather than a deletion.

= What it needs =

* **Axismundi Actors 0.3.1** or newer is required. Every Activity names an actor by URI, and that registry
  is the authority for those URIs.
* **Axismundi Object Projections** is required for the shared ActivityStreams vocabulary.
  Ledger admission reads registered Activity ancestry and property exclusions instead of
  maintaining a second type list. It also supplies Object representation and local post
  integration; Activities retains ownership of ledger storage and action effects.
* Axismundi Emoji and Axismundi Dialogs are optional. Emoji reactions and the anonymous
  remote-follow dialog use them where they are present.

= What this version does =

* An authenticated **ActivityPub C2S outbox POST** for supported commands, including
  Follow, Block, Like and Undo(Like), and creating or editing supported local Objects.
  Authentication uses WordPress REST cookies with a nonce or Application Passwords.
* Activities addressed directly to local Actors can appear in their Inboxes even
  when the S2S Bridge is not installed.
* An Actor **liked collection**, private by default. Account operators can publish
  its URI membership in Actor Profile settings. Publishing includes private-addressed
  Likes; it does not disclose member bodies or grant permission to fetch them.

* An **immutable, URI-keyed Activity ledger** with a read-only administrator log.
* **Follow and Block** relation state, for local actors and for cached remote ones, with
  the accepted inverse edge tracked separately from the outgoing one.
* **Like, Dislike, emoji reactions, Announce, Reply and votes**, each with its Undo, and
  each keyed by the URI of the thing it is about rather than by a local row id.
* **FEP-044f QuoteRequest** decisions, so a quote of somebody's post is something they
  agreed to rather than something that happened to them.
* **Object lifecycle recording**: one Create when a projectable post is first published,
  and a Delete from its stable identity when it goes.
* **Feed blocks** -- feed, loop, item template, tabs, filters, pagination, a density
  switch -- plus follow, interaction and reaction-bar blocks.
* A **public-safe outbox query** for representation plugins: the stored payload stays
  lossless while blind recipients and non-public Activities are kept out of anything
  public.

= What this version does not do =

No S2S Inbox receiver, remote delivery transport, HTTP signatures, delivery queue, or scheduled
tasks of any kind. It also does not own notifications or read state -- who gets told about
an Activity, and whether they have seen it, belongs elsewhere. Uploading media stays
deliberately silent: putting a file in the library is not an announcement.

= What is kept, and for how long =

The ledger is append-only. An Undo is recorded as its own Activity pointing at the one it
withdraws; nothing is rewritten, because a record that can be edited afterwards is not
evidence of anything. State like "does A follow B" is read back from that history rather
than stored as a fact that could drift from it.

An Activity therefore outlives the actor it names. When an Actor is tombstoned, it stops
being something anybody can follow or react to, and the record that somebody once did stays
where it is -- deleting an identity does not un-happen what it did.

== Installation ==

ActivityPub federation requires pretty permalinks. Inbox signature verification does not support plain `?rest_route=` URLs.

1. Install and activate **Axismundi Actors** and **Axismundi Object Projections**.
2. Upload this plugin folder to `/wp-content/plugins/`, or install it through
   **Plugins > Add New**, then activate it.
3. Place the follow, interaction, reaction or feed blocks where you want them. There is
   nothing to configure first.
4. The ledger is readable, read-only, from the administrator log.

Activation creates this plugin's own database tables. Nothing is contacted on the internet
during installation, and no scheduled task is added.

== External services ==

**This plugin delegates remote lookups to Axismundi Actors.** Any outbound Activity
delivery is handled and disclosed separately by the federation transport.

* **Following from another server.** Somebody who is not a member of your site can press
  Follow on a profile here and type their own Fediverse handle (`@you@example.com`). To
  send them back to their own server to finish the follow, this asks **Axismundi Actors** to
  look that handle up -- a WebFinger request to the host in the handle they typed, made by
  that plugin under its own disclosure. What comes back is the address of their server's
  follow page, which they are then redirected to. The handle is not stored and no account is
  created here. To keep the endpoint from being used to make your site probe arbitrary
  hosts, attempts are limited to ten a minute per visitor address; that address is used only
  as the key of a one-minute counter and is not otherwise recorded.

* **Following or blocking a remote Actor from a client.** When an authenticated client
  submits a Follow or Block naming an unknown remote Actor URI, this plugin asks
  Axismundi Actors to fetch that Actor document from the remote server. If a signing
  transport is active, the GET can be signed with the requesting Actor's key; the
  remote server can identify the Actor that asked. Axismundi Actors describes the
  data sent and cached under its own external-services disclosure.

== Changelog ==

= 0.3.1 =
* Advertises canonical shared inbox page links that match the returned page IDs. Previously issued short cursors remain readable.
* Clients can submit Follow and Block using an Actor URI, including a remote Actor not yet cached on the site.
* Record directly addressed local Activities in the recipient's Inbox without requiring the S2S Bridge.
* Issue supported Actor collections only while their roles are attached to the Actor.
* Requires Axismundi Actors 0.3.1 or newer.

= 0.3.0 =
* Requires Axismundi Actors 0.3.0 and Object Projections 0.3.0. With an older version this plugin pauses, the rest of the site keeps running, and an admin notice says why. It resumes by itself once both are updated.
* The shared inbox is a registry collection at collections/{uuid} and a public live feed of what is public on this site: posts, local Objects, Activities and cached remote Objects.
* List site and Actor collections at collections?context=edit, and the collections of a post or Object by owner.
* Read the Activity ledger on the same path with ?context=edit.
* One effective Like per Actor and Object, whether it came through C2S or the web button.
* Replies, likes and shares of C2S local Objects and of posts live at collections/{uuid}. Interpret embedded C2S references.
* Upgrade the database schema to version 19.

= 0.2.0 =
* Incompatible upgrade: local ids move to axismundi/activitypub/{actors,activities,objects,collections}/{uuid}. Remote servers see the new ids as new Actors; earlier follows and federated copies do not carry over.
* Serve the AP Session at axismundi/activitypub/v1/session as JSON-LD with JMAP Session names, discovered by a 307 from /.well-known/activitypub.
* Own the collection registry and routes at collections/{uuid}, including a signed inbox POST and the C2S outbox POST.
* Requires pretty permalinks.

= 0.1.7 =
* Accept several attributedTo Actors and address a Group from the C2S composer.
* Publish polls as Create(Question) and submit referenced WordPress posts through the C2S outbox.
* Fix a post's publishing authority to its first Create, and filter native post and media lists by publishing Actor.
* Publish an uploaded Video by reference, refuse an Update that has no Create, and name what a refused Update refused.
* Refuse a Delete whose object is not a local Object, and stop carrying an Accept or Reject through an Undo.
* Serve the C2S Session at the user route as an AS2 document listing the Actors the login may submit as.
* Page the admin activity history and label the admin outbox Sent, with a Created view.

= 0.1.6 =
* Add object-based Sent membership and audience and reply filters independently of Outbox Activity history.
* Record Inbox receipt provenance for new deliveries without classifying historical receipts.
* Accept C2S submissions at protocol-named Outbox routes while keeping previous POST routes available.
* Sanitize named submitted fields and escape helper markup at output with local HTML allowlists.
* Preserve Interactivity context through block wrapper attributes instead of unescaped attribute output.

= 0.1.5 =
* Serve and observe a Person's featured collection, holding an unresolved member's
  position instead of publishing a partial replacement.
* Give a Community its moderators as an observed collection, without turning moderation
  into a grant over the Group's own account.
* Let a Community review what a remote Person submits to it, recording the decision as a
  further Activity rather than as an edit.
* Record a reply addressed to a Group here rather than in a product plugin, and give a
  Community's moderators one screen to work from.
* Carry an existing group across to the Community contract only when an administrator
  asks for it, never on activation.
* End a Follow by Block without letting the accepted inverse edge return.
* Sanitize the publication-selection nonce before verification, and name the escaping
  authority at every output boundary that defers to core.

Earlier releases are recorded in changelog.txt.
