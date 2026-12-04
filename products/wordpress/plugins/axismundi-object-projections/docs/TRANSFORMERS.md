# Transformer contract

A transformer is a **pure projection** of one WordPress source into an ActivityStreams
object (or collection). It performs no DB write, no network call, and owns no route.

## Lifecycle ownership

`axismundi_op_register_transformers` is intentionally lazy: it runs only when a
projection is first needed. It may register Object Projections transformers and
projection-time filters, but it must not register WordPress lifecycle resources.

- REST endpoints belong on `rest_api_init`.
- Rewrite rules, post types, taxonomies, blocks, and meta belong on their required
  `init`-time hooks.
- A route callback may load and use a transformer lazily; the route itself must be
  registered before REST dispatch begins.

This separation keeps protocol endpoints discoverable even when no Object has yet
been transformed during the request, and avoids late-registration notices and
missing routes on real HTTP requests.

## Registration

```php
add_action( 'axismundi_op_register_transformers', function () {
    axismundi_op_register_object_transformer( 'core-post-article', array(
        'supports'   => fn( $s ) => $s instanceof WP_Post && 'post' === $s->post_type,
        'object_uri' => fn( WP_Post $s ) => add_query_arg( 'p', $s->ID, home_url( '/' ) ),
        'transform'  => 'my_post_to_article',   // returns array | WP_Error
        'visible'    => fn( WP_Post $s ) => is_post_publicly_viewable( $s ),
        'priority'   => 10,
    ) );
} );
```

- `supports($source): bool` — cheap type/ownership check; throwing is treated as "no".
- `object_uri($source): string` / `collection_uri($source): string` — the **stable AS id**.
  Must be non-empty; the renderer asserts the transform output's `id` equals it.
- `transform($source): array|WP_Error` — the mapping. Return a plain array **without**
  `@context` (the renderer owns it). Return a `WP_Error` for a genuine failure.
- `visible($source): bool` — optional public/private gate. `false` yields
  `ax_op_not_public`, kept distinct from an error and from "no transformer".
- `priority` — lower runs first; ties break on registration order.

## What the renderer guarantees

- Required members are present and non-empty: `id`, `type`, `attributedTo`, `url` for a
  remote payload; `id`, `type` for an Actor and for a local source (a local Object may be
  unattributed, and a C2S Object has no HTML representation for `url` — 2026-12-04).
- The emitted `id` equals the declared object/collection URI.
- `name` is reduced to plain text; `content` / `summary` pass the dedicated FEP-b2b8
  positive allowlist. Embedded preview HTML uses the same sanitizer.
- Exactly one canonical `@context`, owned by the renderer; a transformer-supplied
  `@context` is dropped.
- A transformer exception becomes `ax_op_transform_threw`, never a fatal.

## Outcome codes

| Situation                         | Result                        |
|-----------------------------------|-------------------------------|
| No transformer supports the source | `WP_Error ax_op_no_transformer` |
| `visible` returns false            | `WP_Error ax_op_not_public`   |
| Transformer returns `WP_Error`     | that error, unchanged         |
| Missing required member            | `WP_Error ax_op_invalid_object` |
| `id` ≠ declared URI                | `WP_Error ax_op_id_mismatch`  |
| Success                            | JSON-LD array with `@context` |

## Built-in Core Post transformer (0.0.13)

`core-post-article` supports only the core `post` post type and emits `Article` with a
stable `/?p={ID}` id, human permalink Link, Actor `attributedTo`, title, rendered HTML,
manual Excerpt `summary`, and published/updated timestamps. A More teaser becomes an
embedded `Note` preview; without More, a manual Excerpt supplies the title+summary preview
recommended by FEP-b2b8. The preview has no independent `id` or `url`. No automatic
excerpt is invented. It requires a public user Actor, or a
deliberately public site Actor fallback. It never creates an Actor during rendering.

`axismundi_op_post_object_uri` is the compatibility seam for pre-existing object ids;
`axismundi_op_post_actor_uri` is the seam for another Actor provider. A future official
ActivityPub adapter must use the former to retain that plugin's per-post legacy choice.

Core source ownership is broader than this currently shipped Post transformer:
`attachment` is also a Core `post_type`. `CORE-WP-OBJECT-SOURCES.md` fixes the
target boundary: one Core source adapter reads `WP_Post` plus Core attachment
metadata; Media Library may enrich and apply policy but must not be the
condition for an Attachment to exist as an ActivityStreams source.

## First-party Actor transformer (0.0.9)

Public local `Axismundi_Actor` values project at their immutable Actor URI. Object
Projections owns the Actor document and its identity/profile fields. The optional
`axismundi_op_actor_transport_fields` filter accepts only protocol transport members
(`inbox`, `endpoints`, and `publicKey`); it cannot replace the Actor `id`, `type`, human
profile `url`, Outbox, or representation-owned social collections. The Actor transformer advertises the
representation-owned Outbox when Activities exposes its public query API. That Outbox is
a separate collection transformer and never reads or mutates the Activity table directly.

### Followers and Quote policy projection

Object Projections owns the stable Actor `followers` URI and its representation, following
the existing Outbox boundary: Activities supplies public-safe relation queries, while the
Bridge is uninvolved. The first increment deliberately omits `following` and follower
member enumeration.

- The Actor document advertises a UUID-based `followers` URI.
- When `follow_collections_visibility` permits public disclosure, dereferencing it returns
  a count-only ActivityStreams `Collection` with `totalItems` and no member list.
- When policy forbids disclosure, the endpoint exposes neither count nor members and fails
  closed. Advertising an identity does not grant enumeration permission.
- QuoteRequest approval checks the internal accepted-Follow relation. It does not fetch this
  Collection, so a count-only or inaccessible representation does not weaken policy.

The shipped Followers increment is deliberately count-only. Version 0.0.23 adds the
post setting `Who can quote this post?` with an explicit unset state plus `anyone`,
`followers`, and `me`, and projects it as FEP-044f `interactionPolicy.canQuote`. `followers`
references the stable followers URI; `me` references the author Actor URI. These values are
advisory policy declarations and never constitute proof that a particular quote was
authorized.

An unset policy emits no `interactionPolicy`; Object Projections never invents a default
consent declaration for older Posts. `me` advertises the author Actor as the sole automatic
approval value, matching FEP-044f's self-quote exception. QuoteRequest decisions and
QuoteAuthorization lifecycle state remain Activities-owned later increments.

The renderer remains the sole JSON-LD context owner. GoToSocial interaction-policy terms are
added only when `interactionPolicy` is emitted. Later FEP-044f quote/authorization and Misskey
compatibility terms must follow the same `axismundi_op_jsonld_context` boundary; transformers
must not emit a second `@context`.

Object Projections also owns the dereferenceable representation of an Activities-issued
`/?ax_quote_authorization={uuid}` identity. It emits the FEP-044f authorization members,
including the quoting Object, quoted Object, and author Actor, without becoming the owner of
authorization lifecycle state. Both Object members are URI references and are never embedded.
The exact canonical query URI returns the active stamp with `Cache-Control: no-store`; after
Activities revokes it, the same URI returns `410 Gone` with a privacy-minimal Tombstone and
no quoting or quoted Object members.

## First-party Media Library adapter (0.0.4)

When Axismundi Media Library is active in Independent mode, Object Projections registers
an attachment transformer without requiring Media Library to know ActivityStreams. It
emits Image, Video, Audio, or Document with stable `/?attachment_id={ID}` identity, the
human attachment page as `url`, Actor attribution, sensitivity, canonical license, and a
nested media Link. Images use Media Library's bounded derivative service by default.

Visibility is anonymous and cache-safe: public and unlisted, ungated attachments only.
Owner/editor bypasses are deliberately not used. The adapter consumes public Media Library
functions and never queries its tables or private metadata schema.

## FEP-1311 media renditions (0.0.16)

The `url` = human page + nested single media `attachment` structure described above is
**superseded**. A standalone attachment emits one FEP-1311 `url` **Link array**, while an
attachment embedded in an Article, Note, or preview emits one bounded scalar media URL for
wider-fediverse interoperability. See MEDIA-RENDITIONS.md for the full contract:

- Media Links first (`mediaType` / `width` / `height` / `size`), the `text/html` page **last**,
  so a naive `url[0]` consumer of an `Image` reads media rather than the page. Resolve the HTML
  representation by `mediaType`, never by position.
- Images advertise already-generated derivatives supplied by Media Library's
  `axismundi_media_federation_renditions()`. A standalone Attachment never advertises its
  original; an embedded Article/Note may use a source only when it already fits the explicit
  1024px, pixel, and byte caps. Video / audio / documents keep their existing single-file policy
  while no transcoding substrate exists.
- `id`, `type`, and `mediaType` form **one shared core** across the standalone Attachment,
  Article/Note `attachment[]`, and `preview.attachment`. URL cardinality is role-dependent:
  standalone keeps the ordered Link ladder; embedded uses its first eligible media URL as a
  scalar string. The descriptive `name` also diverges: standalone keeps `post_title`; embedded
  media uses the image **alt text** and omits `name` when alt is empty.
- Object Projections **serializes only** — Media Library owns selection, and no attachment
  metadata internals are read here.

## Media folder collection (0.0.18; children 0.0.20)

A federated folder is an `OrderedCollection` at its immutable identity URI, paginated as
`OrderedCollectionPage`. Media Library owns identity, ACL, ordering, and item selection —
this transformer serializes and owns the public read route, nothing else.

`orderedItems` is **heterogeneous by contract**: a folder is an OS-directory affordance
(FEDERATED-MEDIA.md §3.1), so its listing carries the folder's child folders *and* its
direct media. AS2 permits a Collection among a Collection's items; this is not an
extension.

```
orderedItems = [ child folder refs … , media objects … ]
totalItems   = visible children + visible media
```

Frozen rules:

1. **Children first, then media.** Not a preference: media order is
   `_ax_media_folder_added_at`, which a child folder has no value for, so the two cannot
   interleave under one key. Children sort by name, media by add time descending. The order
   is total, so page boundaries are stable even though they cut across both kinds.
2. **A child is a shallow reference, never an inlined collection.** It carries `id`, `type`,
   `name`, `totalItems`, and its human `url` — enough to render a row and open it. Inlining
   a child's items would recurse the whole tree into one document; depth costs one request
   per level, as a drive does.
3. **A media item is the full standalone object**, identical to what its own `id` returns.
   The collection is not a summary, so a consumer needs one request per page rather than
   one per item. This is why the item and its `id` fetch the same document byte for byte.
4. **A child is listed only if it would federate alone.** The gate is Media Library's
   `axismundi_media_folder_federation_allowed()`, unchanged and unduplicated. `internal`,
   private, and gated children are absent from `orderedItems` **and** from `totalItems` —
   a name is a disclosure.
5. **`totalItems` counts what is listed.** A parent whose media are all private and whose
   children are all internal reports 0 and offers no `first`.

From 0.0.13, the adapter consumes the Media Library relation API in both directions.
Featured media becomes Article `image`; distinct active in-content image/video/audio/file
references become Article `attachment`. Arbitrary external URLs in rendered HTML are not
reverse-resolved into WordPress IDs. Each public Attachment advertises a `usedIn`
OrderedCollection (an Axismundi extension term) containing only distinct public Article
URIs. Private usage is never enumerated.

Public Article and Attachment projections advertise count-only `likes` and `shares`
collections backed by the Activities ledger. They intentionally do not enumerate Actor or
Activity members. Both use `OrderedCollection` for Axismundi representation consistency;
Mastodon's corresponding ActivityPub endpoints use unordered `Collection`, and the
ActivityPub vocabulary permits either. Human-facing liker and booster lists are separate
local UI/API projections, not members synchronized through S2S federation.

## The Collection paging model, and what each of ours does

Activity Streams Core section 4.6.1 is the model. A Collection too large for one document
is split into pages: `CollectionPage` extends `Collection`, a page names its whole through
`partOf`, the whole names its ends through `first` and `last`, pages link through `next`
and `prev`, `current` names the page holding the most recent items, and `startIndex` on an
`OrderedCollectionPage` gives the page's offset within its parent. Pages of an
`OrderedCollection` **SHOULD** be `OrderedCollectionPage`, otherwise a consumer cannot
rebuild the order. Section 4.6 shows a Collection whose `items` are omitted entirely while
the items live in the `first` page, and shows `totalItems` as the size of the whole
collection, not of the page returned: its example carries `totalItems: 10` on a first page
holding one item.

Measured across our ten collection transformers on 2026-10-17, there are three behaviours.

| Collection | `totalItems` | Paging |
| --- | --- | --- |
| Actor followers | the real count | `first`, and the page is an `OrderedCollectionPage` with `partOf` |
| Media folder | `$items['total']`, on both the collection and the page | paged |
| likes / reactions / shares | real counts from the ledger | counts only; no item list |
| Attachment `usedIn` | `count($items)` over an unbounded read, so a true total | none, and the set is bounded in practice |
| Replies | **deliberately absent** | bounded scan; omitting the count rather than claiming a partial one is recorded in `replies-collection.php` |
| Actor outbox | deliberately absent: membership passes a product filter after the ledger query | cursor-paged `OrderedCollectionPage`, rooted at `first` |

The Outbox used to be the defect: `axismundi_act_get_public_outbox( $uri, 200 )` truncated
the ledger, reported the truncation as `totalItems`, and offered no `first` or `next`. The
cursor-paged reader replaces that cap. The root carries `first` but no members; every page is
an `OrderedCollectionPage` with `partOf` and, when another public member exists, `next`.

The reader's membership rule is the Activity-domain `axismundi_act_public_outbox_payload`
filter, which runs after a ledger read and may deliberately admit a non-Public activity. It
therefore walks past any number of non-members, including a long private run, until it fills
the page or exhausts the ledger. It does not publish `totalItems`: the indexed
`has_public_audience` count is not the same thing as the filter's membership rule, and a
plausible but mismatched count would merely replace the old lie with a smaller one.

The page reader is not the Actor profile feed reader. A profile feed intentionally reduces
the ledger to `Create` and `Announce`, because an `Update` or `Delete` is not a separate
timeline card. The Outbox is the published Activity stream, so it reads every effective
outbound Activity; a peer following it must still be able to learn of public `Update` and
`Delete` records. Both readers order by the same immutable `feed_sort_at`, then ledger `id`,
but their membership predicates are deliberately different.

This is intentionally an unlimited collection, not an unlimited response. The page size is a
transport boundary; the collection itself has no history cap. Any retention, rate, or reader
window limit is a separate policy decision and must be implemented as such rather than hidden
inside this projection.

#### What WordPress core does, and where we differ on purpose

Read from core rather than recalled, in
`wp-includes/rest-api/endpoints/class-wp-rest-posts-controller.php`:

```php
$count_query->query( $query_args );        // a second query, posts_per_page = 1
$total_posts = $count_query->found_posts;  // run only to obtain the count
$max_pages   = (int) ceil( $total_posts / $per_page );
if ( $page > $max_pages && $total_posts > 0 ) → 400 rest_post_invalid_page_number
$response->header( 'X-WP-Total', $total_posts );
$response->header( 'X-WP-TotalPages', $max_pages );
$response->link_header( 'prev', … );  $response->link_header( 'next', … );
```

Four things to take from it.

**Core pays a whole extra query for the total, and can.** Its membership predicate
lives entirely in SQL, so counting is the same question asked with
`posts_per_page = 1`. Ours does not: the public Outbox decides membership in PHP
after the read, through a filter that may admit an Activity whose raw audience is
not Public. That is the precise reason we omit `totalItems` rather than a
reluctance to spend a query, and core is the proof that the cost would be
acceptable if the predicate were expressible in SQL. If membership is ever
materialised, the count becomes affordable on core's own terms.

**An out-of-range page is a 400, not an empty page and not a silent reset to the
first.** Core returns `rest_post_invalid_page_number`. Our invalid-cursor
behaviour matches, which is worth recording as corroboration rather than
coincidence: a reader that silently restarts at the newest page turns a broken
link into an infinite loop over the head of the collection.

**Core puts paging in HTTP headers; ActivityStreams puts it in the document.**
`X-WP-Total`, `X-WP-TotalPages` and `Link: rel="prev"/"next"` are headers, while
`first`, `next` and `partOf` are members. These are not alternatives. The Outbox
route mirrors a page document's `next` as `Link: rel="next"`, so ordinary HTTP
clients can follow the same chain without changing the AS2 representation. `prev`
is harder for us than for core -- core clamps it arithmetically from a page number,
while a reverse cursor has to be derived -- so a forward-only `next` is the honest
subset.

Outbox cursor URLs are stable positions, not immutable snapshots. An Undo, Delete,
or retention action can remove a member after a client caches a page. The route uses
`Cache-Control: public, max-age=60`: caches may serve one minute of stale membership,
never a permanently frozen page. Longer retention or different cache windows are
instance operations policy, not hidden pagination behavior.

**Core's `per_page` ceiling is 100 and its default is 10.** Ours are 50 and 50.
Both are policy; the difference is that core's pages are cheap offsets into one
SQL query while ours walk private runs, which is why the ceiling is lower.

The taxonomy connection is worth noting while this is open. Hashtag archives and media
folders are WordPress taxonomies projected as Collections, and a taxonomy term's archive
is exactly the unbounded case the paging model exists for. The folder collection already
pages; the hashtag archive should be read against this table before it grows.

## Claimed Article projection (0.1.1)

A product that owns a post's context does not write a second Article. It claims the one
this plugin builds:

```php
axismundi_op_post_to_article( WP_Post $post, array $claimed = array() );
```

`$claimed` accepts exactly three keys, and each one exists because the product, not this
plugin, is the authority for it:

| key | meaning |
|---|---|
| `id` | the object URI the product's own routing serves |
| `attributedTo` | the Actor it resolved under its own rules |
| `addressing` | `{to: string[], cc: string[]}`, when the product addresses the object rather than the authored visibility policy doing it |

Everything else -- body, language decision, tags, media, summary, preview, sensitivity,
interaction policy -- stays here, so a change in how this site describes a post reaches
every product that publishes one. The return value is the projection, and the product
overlays only the members it owns. Axismundi Forum publishes a Topic this way: it claims
the three, then adds `audience`, `context`, `updated` and `commentsEnabled`.

This is a public seam. Its Forum-side contract is pinned by
`axismundi-forum/tests/audit-forum-topic-inherits-article.php`, which asserts that a Topic
carries every member a core Post Article carries and adds only the Group context ones.

## Media a post publishes (0.1.1)

FEP-1311 places media in `attachment`, and FEP-b2b8 asks that media embedded in the content
appear there too. This plugin answers from what the author placed: the featured image, then
the attachment ids the editor stores on its own media blocks, in reading order. Rendered
markup is never read, and only media this site holds is published -- a hotlinked image has
no attachment id, so its media type and dimensions cannot be stated truthfully.

```php
apply_filters( 'axismundi_op_post_media_ids', int[] $ids, WP_Post $post );
```

This is the public seam for media. A product that **records** what a post uses replaces the
list rather than having it inferred; Axismundi Media Library does exactly that through its
usage relations, and its recorded fact beats a reading of the post's own blocks.

The list is deliberately uncapped. Publishing fewer media than the article holds would
understate the document, and how many to display or pre-fetch is the receiving server's
policy. A product that wants a shorter list trims it in this filter.

Descriptors are anonymous: `{type, url, mediaType, width, height, name?}` with no `id`,
because an embedded attachment belongs to the document carrying it. Promoting an attachment
to an object with its own id, renditions and rights is the Media Library's work.
