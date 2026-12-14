=== Axismundi Object Projections ===
Contributors: kimjiwoon
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.3.1
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Tags: activitypub, activitystreams, jsonld, federation

Projects WordPress objects into ActivityStreams JSON-LD through a transformer registry and one renderer.

== Description ==

Axismundi Object Projections turns a WordPress object -- a post, an attachment, an
archive, a folder -- or an Axismundi Actor into an ActivityStreams 2.0 object or
collection, so that the URL it already has can answer with JSON-LD when something asks
for it.

It owns **representation** and nothing else: a transformer registry, the URIs objects and
collections are named by, and the single renderer that writes the JSON. What a thing *is*
stays with the plugin that stores it; this decides how it is described to a reader that
speaks ActivityStreams.

**This plugin needs Axismundi Actors.** It resolves the identities an object names -- its
author, the accounts it mentions, the Actor documents it serves -- and without that registry
there is nobody for any of them to refer to.

**Axismundi Activities is optional, and adds four things.** Without it a published post is
public and is projected as such, which is this plugin's own default. With it, the four
authored visibility levels decide who a post is addressed to, an Actor's outbox and follow
collections have contents rather than being empty, an object states who may quote it, and an
object says who published it. Nothing here breaks when it is absent; less is said.

That last one is worth stating plainly: who an object is attributed to is decided by whatever
recorded its publication, not derived here from the WordPress author. An object nobody has
published has no `attributedTo` -- it is readable, it simply was not published by anyone.

= What this version does =

* **Content negotiation on the URL a post already has.** Ask for
  `application/activity+json` and the same address answers with JSON-LD instead of HTML.
* A **Core Post to Article transformer**, and an optional adapter for Axismundi Media
  Library attachments.
* **A post's own media**, listed as attachments so a reader can fetch what the body shows:
  the media blocks the author placed. Featured media is represented separately as `image`,
  and is an attachment only when it also appears in the body. Only media this site holds --
  a hotlinked image is left in the text, because its type and size cannot be stated.
* **Collections**: an Actor's outbox, followers and following, a shared media folder at a
  stable UUID route, and a replies collection. An Actor document always names them; without
  an Activity ledger they answer empty rather than 404.
* The **relations that make a document readable in context** -- hashtags, mentions, thread
  edges, reply context, and quote context -- kept as their own records rather than parsed
  out of content each time.
* A **remote object repository**: URI-keyed, rebuildable observations of objects this site
  has been told about, for administrators to inspect under **Tools > Remote Objects**.
* An administrator can **probe a remote collection** and its first page without storing the
  collection, following its item URLs, or downloading anything binary.

= What this version does not do =

There is no Activity ledger, no inbox write handling, no Follow/Like/Announce state, no
HTTP signatures, and no delivery. Those belong to Axismundi Activities and to the
ActivityPub transport boundary. Nothing here signs or sends an Activity.

= Alongside the official ActivityPub plugin =

Both plugins negotiate the same canonical URLs, and two answers for one address is worse
than either answer alone. So when the official ActivityPub plugin is active, this plugin's
standalone negotiator **turns itself off** and leaves those URLs to it, while the registry
and renderer stay available. Nothing here overrides or replaces that plugin's object ids.

= What is stored about other people's documents =

An observation of a remote object is a **cache, not a record**: it is keyed by the remote
URI, which stays canonical, and it can be rebuilt by fetching again. Observations expire,
and a scheduled daily task deletes the expired ones along with anything left pointing at
them.

Remote media is **never downloaded by this plugin**. A cached object's attachments are
described -- type, size, the text the author wrote about them -- and not fetched by the server.
Public media can be hotlinked when a visitor opens a rendered object, so the remote media
host receives that visitor's network request; the renderer omits the referrer. Where a
cached object is shown locally at all, it is shown `noindex`, only for objects that were
addressed publicly, and only as a courtesy view beside the remote original.

== Installation ==

ActivityPub federation requires pretty permalinks. Inbox signature verification does not support plain `?rest_route=` URLs.

1. Install and activate **Axismundi Actors 0.3.1** or newer first. This plugin projects identities from
   that registry and does very little without it.
2. Upload this plugin folder to `/wp-content/plugins/`, or install it through
   **Plugins > Add New**, then activate it.
3. Nothing else is required. A published post is projected straight away; ask its URL for
   `application/activity+json` to see the result. It carries no `attributedTo` until
   something records who published it. Add **Axismundi Activities** for that, and for the
   four authored visibility levels and Actor Inbox and Outbox collections, and the
   official **ActivityPub** plugin with **Axismundi S2S Bridge for ActivityPub** to send and
   receive.
4. Remote observations, where there are any, are listed under **Tools > Remote Objects**.

Activation creates this plugin's own database tables. Nothing is contacted on the internet
during installation, and deactivation removes the scheduled tasks it added.

== External services ==

This plugin reads documents from other websites. Every request is a `GET` made through
`wp_safe_remote_get()`: redirects are not followed automatically, the response size is
capped, and any address inside your own network is refused. Nothing about your site's
content or your users is sent as data. As with any outgoing HTTP request the server being
contacted receives **your site's IP address**, and a `User-Agent` header naming this
plugin, its version, and **your site's home URL**.

Requests happen for two reasons, and the second is worth being clear about.

**Because an administrator asked.**

* **Fetching one remote object.** Under **Tools > Remote Objects**, an administrator can
  fetch the address of an ActivityStreams object to inspect it. What is read is that one
  JSON document; what is stored is its metadata -- tags, mentions, audience, attachment
  descriptors, extension properties, and the payload itself, escaped.
* **Probing a remote collection.** An administrator can read a collection and its first
  page from the same host to see what it contains. The collection is not stored, its item
  URLs are not followed, and nothing binary is downloaded.

**Because an application signed in to your site asked (proxyUrl).**

* An application signed in as one of your users -- with an Application Password, for example --
  can ask this site to read one ActivityStreams address as a local Actor that user may act as.
  The document is read once and passed back to the application unchanged. Nothing is stored.
* If a transport plugin is active, such as Axismundi S2S Bridge for ActivityPub, it may sign
  that request with the Actor's key, so the remote server learns which of your Actors read it.

**Because something arrived here naming an address.**

* **Only if you switch it on.** Under **Tools > Remote Objects** there is a setting called
  *Background acquisition*, and it is **off** unless an administrator turns it on. While it
  is off this site contacts a remote server only when you ask it to on that screen.
* With it on: when a publicly addressed `Announce` reaches this site's inbox carrying only
  the URI of the object it announces, that one address is queued for a single background
  fetch, so that the announcement can be shown as something rather than as a link. The
  object's author is looked up the same way if this site does not already know them.
* Either way the request tells the remote host that this site exists, including its address
  and its IP, which is why the decision is the site owner's and not a stranger's.
* This is deliberately bounded. It never runs while a page is being rendered, it does not
  fan out to the mentions or the audience named in the document, an address already known
  is not fetched again, and only `https` addresses are considered. Turning the setting off
  also clears anything already queued.

Which servers are contacted therefore depends on which addresses your administrators enter
and which sites send things to your inbox. This plugin has no service of its own and sends
nothing to its author. Each server contacted is somebody else's, run under its own terms of
service and privacy policy.

== Changelog ==

= 0.3.1 =
* Advertise the local Actor Inbox with Activities installed, without requiring the S2S Bridge.
* Omit profile URLs and usernames for local Actors that have not registered a handle.
* Advertise supported Actor collections only while their roles are attached.
* Requires Axismundi Actors 0.3.1 or newer.

= 0.3.0 =
* Requires Axismundi Actors 0.3.0. Registered collection features require Axismundi Activities 0.3.0; with an older version they pause and an admin notice says why, and the rest of the plugin keeps running.
* The shared inbox and the replies, likes and shares of local Objects and posts move to collections/{uuid}. Earlier addresses still answer.
* proxyUrl: an application signed in as one of your users can read one ActivityStreams address as a local Actor that user may act as. The document is relayed unchanged and nothing is stored.
* Read local and remote Objects on the same paths with ?context=edit.
* Attachments are projected by this plugin alone. A sensitive post or attachment is marked with _ax_op_sensitive, migrated once from the Media Library key; url lists the original and its sizes.
* Embed this site's own members in Following, Followers and Liked by default. Collections, Inbox pages and C2S Objects carry no url.

= 0.2.0 =
* Incompatible upgrade: local ids move to axismundi/activitypub/{actors,activities,objects,collections}/{uuid}. Remote servers see the new ids as new Actors; earlier follows and federated copies do not carry over.
* Serve local objects at objects/{uuid} inside the REST API and drop the front-end AP object routes.
* Move the local-object types endpoint to axismundi/activitypub/v1/types.
* Requires pretty permalinks.

= 0.1.9 =
* Author a Tombstone for a deleted local Object and serve deletion from stored state; edit an unpublished local Object without recording an Activity.
* Choose a post's publishing Actor from the editor sidebar and the Posts and Media lists, and project outbound Create history onto local object listings.
* Read local Actor and Object documents as a named Actor, look documents up by URI through AS2 collections, and filter the object collection by type and attribution.
* List local Actors by type as a directory.
* Separate recorded vocabulary semantics from enforced input policy.
* Upgrade the database schema to version 17.

= 0.1.8 =
* Serve remote Object views at remote-objects/{hash}, retaining remote identity URIs and redirecting previous query-based links.
* Add Actor Sent and authenticated Inbox read surfaces and a Public-only shared Inbox collection.
* Serve ActivityPub collections under the protocol-named REST namespace and redirect previous GET routes.
* Guard Outbox inline Object snapshots and synchronize local Object readability with current addressing.

= 0.1.7 =
* Separate Object identifiers from Actor storage with verified migration and retry incomplete identifier upgrades even when a previous schema marker claims completion.
* Add Article list representations that omit content and contentMap, with independently optional attachment descriptors.
* Serve Actor-owned Community moderator and Person featured collections, and acquire missing reply parents asynchronously.
* Include the current full attachment file alongside derivative Links on standalone
  Image objects, with source width and height on the Image itself.
* Keep embedded Article and Note attachment limits unchanged. Do not expose the
  separate unscaled original_image backup or fetch binaries during projection.
* Deduplicate media representations by URL and dimensions, preserving visibility gates.

Earlier releases are recorded in changelog.txt.
