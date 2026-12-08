# Client to Server: one submission contract

Status: **design, not implemented.** Decided 2026-09-28. Section 9 says what exists today.

Every claim about the protocol here is quoted from
[ActivityPub](https://www.w3.org/TR/activitypub/) rather than paraphrased, because the
client-to-server and server-to-server halves of the same verb have deliberately different
rules and the difference is easy to lose.

## 1. What C2S is, and what it is not

C2S is not a save hook. It is a submission:

> Clients MUST discover the URL of the actor's outbox from their profile and then MUST make
> an HTTP `POST` request to this URL with the Content-Type of
> `application/ld+json; profile="https://www.w3.org/ns/activitystreams"`

The server owns the identity of what comes back:

> If an Activity is submitted with a value in the `id` property, servers MUST ignore this and
> generate a new `id` for the Activity.

> Servers MUST return a `201 Created` HTTP code, and unless the activity is transient, MUST
> include the new `id` in the `Location` header.

A client may submit a bare object instead of an Activity, and the server wraps it:

> The server MUST accept a valid ActivityStreams object that isn't a subtype of `Activity` in
> the POST request to the outbox. The server then MUST attach this object as the `object` of a
> Create Activity.

> Any `to`, `bto`, `cc`, `bcc`, and `audience` properties specified on the object MUST be
> copied over to the new Create activity by the server.

So the submitted document is a **request**, not a record. What gets stored is the server's own
Activity. That distinction is the whole reason this file exists: today a WordPress save is
treated as though it were already the Activity, which is why the actor had to be guessed.

## 2. Why this belongs to Activities

| plugin | owns |
|---|---|
| Actors | Actor identity, the acting Actor, `can_act_as()` |
| **Activities** | **the C2S submission contract, verb side effects, the Activity ledger, outbox projection, recipients** |
| Object Projections | `WP_Post` ↔ AS2 Object, Object URIs, the current snapshot |
| Note / Forum / Calendar | Object types and their context |
| official ActivityPub plugin | S2S transport: HTTP Signatures, key handling, delivery |
| ActivityPub Bridge | official inbound → normalised inbound Activity |

C2S is not a transport concern, so it does not follow S2S into the official plugin. It is the
boundary where a local principal asks to act as an Actor, and only Activities holds the ledger
that answers what that Actor has already done.

### Three adapters around one meaning layer

C2S and S2S are **adapter boundaries, not two domain models**. Activities does not grow a
second ledger or a parallel vocabulary for each; they are different ways in and out of the
same one.

```txt
wp-admin / Reader / PWA / REST client
    → local submission adapter  ┐
                                ├→ Activities command service ─┐
official plugin inbox + signature verification                 │
    → S2S inbound bridge        ┘→ Activities ingestion ───────┤
                                                               ↓
                                                   Activities ledger
                                                   outbox projection
                                                               ↓
                                                    S2S outbound bridge
                                                    → official plugin delivery
```

Activities owns the middle: verifying a local submission, reflecting a verified remote
Activity, and projecting the outbox. Signatures, inbox HTTP, shared inboxes and delivery retry
stay with the official plugin. Activities re-verifying a signature would duplicate ownership.

Object Projections decides nothing about identity on any of these paths.

### Naming

The block and classic editors are **local submission adapters**, not ActivityPub C2S HTTP
clients. Calling them C2S clients would claim wire conformance we do not have. When the Actor
outbox `POST` endpoint exists it becomes the real C2S wire adapter, and it calls the same
command service.

### The same verb, two trust boundaries

`Create` is one vocabulary term used at two different points, which is why the rules attached
to it differ:

| | C2S `Create` | S2S `Create` |
|---|---|---|
| direction | client → its own server's outbox | origin server → remote inbox |
| what it is | a request to publish | a finished, already-published fact |
| who is trusted | an authenticated principal, whose chosen Actor is re-checked | a verified origin server |
| the `id` | ignored; the server mints one | authoritative; it identifies the Activity |
| the `object` | may be bare, and gets wrapped | as the origin server sent it |

The S2S row is deliberately not "complete". ActivityStreams allows `object` to be a link, and
we already handle an inbound `Announce` that carries only a URI. What a receiver owes a
`Create` is verification — of origin, and of the Activity's relationship to its Object — not an
assumption that the body travelled with it. The one verb with a stated completeness contract
is `Update`, and only server to server; see §5.

## 3. The submission contract

```php
axismundi_act_submit_c2s(
    int   $principal_user_id,   // who is authenticated
    int   $actor_identity_id,   // who they are asking to act as
    array $command,             // operation, subject, expected version, audience intent
    array $context = array()    // source surface, idempotency key
);
```

**Principal and acting Actor are separate arguments and neither is inferred.** The caller
states both; the server verifies the relation with `can_act_as()` at submission time, not from
a stored preference. This is the specific thing the current code gets wrong — it reads
`get_current_user_id()` and the acting-Actor preference from inside a lifecycle hook, so there
is no answer to "which command authorised this publication" on the REST, scheduled-publication
and proxy-save paths.

**The Actor is named by identity, not by URI.** Our `actor_uri` is immutable, so this is not
about the URI going stale; it is that the permission kernel is identity-keyed throughout —
`can_act_as()` resolves through `get_by_identity()`, `set_acting_actor()` and
`managed_actor_can_manage()` both take an identity id. An Actor has four public lookups (actor
URI, profile URL, handle, uuid), so accepting a string would make the command guess which one
it was handed before it could check anything. The command takes the identity; the server
resolves it to the `actor_uri` and the `attributedTo` URI when it writes the Activity, because
what gets recorded and federated is URIs.

### The submitted command is not the Activity

```txt
command                        recorded Activity
  operation: Create|Update       id        minted by the server
  post_id                        actor     resolved from the identity
  expected_version               object    OP's current projection
  audience intent                to/cc     resolved by the audience resolver
```

The caller says what it wants done to which post; it does not hand over a document to be
stored. This is the same separation the spec draws when it makes the server ignore a submitted
`id`, and it is what keeps a client from asserting an actor or an audience it has not been
granted.

`expected_version` is required for anything that already exists. Gutenberg and Classic write
to `wp_posts` before we hear about the save, so between that write and the submission another
edit can land, and without a version the Activity silently describes a body nobody chose to
publish. The command carries `post_id` plus the modified timestamp (or a content hash) the
caller believed it was publishing, and the server records nothing if the post has moved on.

Keeping the principal abstract rather than binding it to a cookie and nonce is what lets a
later OAuth client reach the same command. The spec does not decide this for us:

> Unfortunately at the time of standardization, there are no strongly agreed upon mechanisms
> for authentication.

with OAuth 2.0 bearer tokens named only as a MAY, through the actor's `endpoints`. So the
authentication method is ours to choose per surface, and the command must not care which was
used.

An `$actor_identity_id` of `0` is a real request, not an error — see §8.

## 4. Storage comes first

An Activity that references an Object nothing can serve is a broken record. `wp_posts` is the
source of truth for locally authored content, and the Object URI is derived from the saved
post, so the save has to happen before the Activity is recorded:

```txt
C2S command
  → authenticate principal, verify can_act_as( actor )
  → verify the verb is permitted for this actor on this object
  → save/modify wp_posts            (object type adapter)
  → OP builds the current Object    (projection, no identity decision)
  → Activities mints the Activity id and records it
  → outbox exposes it
  → official plugin signs and delivers
```

The two entry shapes differ only in who performs the save:

- **Gutenberg and Classic** already wrote to `wp_posts` before we hear about it. The editor
  submits afterwards, and the adapter's "save" step is a no-op that just resolves the post.
- **React admin, PWA and any later client** submit first; the object type adapter creates or
  modifies the post, then the same path continues.

Delivery failure must not roll back the local post. It stays a pending delivery.

## 5. Per-verb contracts

### Create

> When a `Create` activity is posted, the `actor` of the activity SHOULD be copied onto the
> `object`'s `attributedTo` field.

We make the SHOULD a local MUST: a locally created Object is attributed to the Actor that
created it, always. That is what makes attribution recoverable later without a dedicated
column.

### Update — the asymmetry that matters

C2S and S2S mean different things by the same verb.

> For client to server interactions, updates are partial; rather than updating the document
> all at once, any key value pair supplied is used to replace the existing value with the new
> value.

> For server to server interactions, an `Update` activity means that the receiving server
> SHOULD update its copy of the `object` of the same `id` to the copy supplied in the `Update`
> activity. Unlike the client to server handling of the Update activity, this is not a partial
> update but a complete replacement of the object.

So an inbound C2S patch cannot be forwarded as-is. The path is: apply the patch to `wp_posts`,
have OP project the **complete** current Object, and send that as the S2S payload. A remote
receiver has no way to apply our partial.

`Update.actor` is the Actor that performed the edit. `object.attributedTo` does not change.
A contributor revising an Organization's Article emits `Update.actor = contributor`,
`attributedTo = Organization`, and the Object stays the Organization's.

For core WordPress posts, the assigned publisher can change before the first outbound
`Create`. Afterwards, that `Create.actor` fixes publication authority and existing
`attributedTo` members cannot be removed. An explicit, authorised joint-attribution addition
can publish an `Update` under the original Actor. Neither `Update.actor` nor `Announce.actor`
is itself evidence that an Actor should be added to the Object's attribution.

### Delete

> The `Delete` activity is used to delete an already existing object. The side effect of this
> is that the server MAY replace the `object` with a `Tombstone`.

Authority to delete is the Object's attribution, or an explicit delegation. It is specifically
not "whoever performed the newest Activity" — that reading refuses an owner their own
withdrawal as soon as anyone else has edited the Object. We have no delegation model yet, so
delegated deletion is refused rather than silently allowed.

삭제 표현과 발행 시점은 소스별로 구분한다 (오너 결정).

- OP C2S 로컬 본문: Delete 후 최소 Tombstone을 보존하고, 공개 객체의 AP/HTML은 410.
- Core Post (`wp_posts`, `post`): draft/private/trash는 로컬 가용성 변경이다.
  이 상태 전환만으로 Update/Delete를 발행하지 않고, 공개 읽기는 404이며 Tombstone을 합성하지 않는다.
- Core Post 영구삭제: 기존 Create가 있는 객체는 `pre_delete_post`에서 원장의 귀속과
  principal 인가를 확인하고 Delete를 기록한다. 실패하면 삭제를 막는 기존 가드를 유지한다.
  원본 제거 후 AP/HTML은 404이며, 레지스트리는 누락된 원본을 Tombstone으로 대체하지 않는다.
- 공개 상태로 돌아오는 것은 앞선 Create를 Delete한 뒤 재생성하는 일이 아니다.
  기존 귀속과 lifecycle을 유지한다. 다른 CPT와 원격 캐시의 삭제 정책은 이 결정으로 바꾸지 않는다.

이는 [FEP-4f05](https://codeberg.org/fediverse/fep/src/branch/main/fep/4f05/fep-4f05.md)의
soft-delete(200 Tombstone + Delete 전파)를 WP 휴지통에 구현하는 것이 아니다.
휴지통/비공개 전환은 원격 사본을 즉시 철회하지 않는다는 한계가 있다. 원장 보존 정책은 변경하지 않는다.

검증 명령: `AX_C2S_HTTP_ORIGIN=http://wordpress wp eval-file wp-content/plugins/axismundi-activities/tests/audit-wp-post-deletion.php`
(wp-env CLI 컨테이너 내부). 실제 WP 상태 변경과 AP/HTML 응답, 영구삭제 Delete, 원장/principal 보존을 검사한다.

### 각 동사는 응답하거나 취소할 수 있는 대상만 받는다

"활동을 대상으로 삼지 않는다" 는 규칙이 아니다 — `Accept(Follow)` · `Reject(Follow)` ·
`Undo(Like)` 가 모두 활동을 대상으로 삼고 그것이 정상이다. 규칙은 **동사별로 받을 수 있는
대상이 정해져 있다** 이고, 거부는 **원장에 기록하기 전에** 일어나야 한다.

실측 2026-11-14, 이 outbox 가 실제로 하는 일:

```txt
Undo     대상이 이 Actor 가 쓴 Like 여야 한다 → 아니면 ax_c2s_undo_target 403
         (c2s-outbox.php, record_source_activity 호출 전)
Delete   대상이 로컬 Object 여야 한다 → 아니면 ax_c2s_delete_target 422
Accept   받지 않는다 → ax_c2s_not_implemented 422
Reject   받지 않는다 → ax_c2s_not_implemented 422
```

그래서 **`Reject(Reject)` 는 지금 제출 자체가 되지 않는다.** 타입 allowlist 가 먼저 답하기
때문이고, 대상 타입 규칙 때문이 아니다. Accept·Reject 를 받게 되는 슬라이스가 그 규칙을
함께 가져와야 한다 — 두 동사의 대상은 **응답을 기다리는 요청**(`Follow`, 그리고 쓰게 되면
`Invite`·`Offer`·join·quote 요청)이고, 응답은 대상이 될 수 없다. 거절을 거절하는 것에는
정의된 의미가 없다.

**관계를 전이시키지 않는 것과 제출을 거부하는 것은 다른 보장이다.** 전자는 상태기계가
어떤 증거를 세는지의 문제이고(`relations.php` 의 Undo 홉 한정), 후자는 원장에 행이 생기는지의
문제다. 감사는 둘을 따로 확인한다 — 관계 상태 불변, 그리고 거부된 제출이 원장 행을 남기지
않음.

### Addressing

> The server MUST remove the `bto` and/or `bcc` properties, if they exist, from the
> ActivityStreams object before delivery.

Recipient calculation stays where it already is, in the shared audience resolver.

## 6. The outbox is a projection, not the ledger

> The outbox stream contains activities the user has published, subject to the ability of the
> requestor to retrieve the activity (that is, the contents of the outbox are filtered by the
> permissions of the person reading it).

> If a user submits a request without Authorization the server should respond with all of the
> Public posts.

The ledger holds more than the outbox shows, and §5.1 leaves the extent to implementation
discretion. The outbox endpoint is a filtered public view over the ledger; it is not storage.

`POST` to the outbox is the standard surface and `axismundi_act_submit_c2s()` is its handler.
The editors call the handler directly rather than making an HTTP request to themselves. Both
must go through the same function or the two will drift.

## 7. Delivery

> Federated servers MUST perform delivery on all Activities posted to the outbox

We satisfy this through the official plugin: Activities hands it a canonical Activity and a
recipient list and never signs or makes the HTTP request itself.

## 8. Clients, and the ones that cannot choose an Actor

| surface | when it submits | actor |
|---|---|---|
| Gutenberg, Classic | publish, update of a published post, transition out of published | acting Actor, chosen in the editor |
| WP-admin React, PWA | explicit user action | chosen explicitly |
| official WordPress / Jetpack apps | via the existing WordPress REST API | **none supplied** |
| later mobile C2S | explicit, with OAuth | chosen explicitly |

The official apps build from `wordpress-mobile/WordPress-Android` and have no acting-Actor
switcher, so they will never name an Actor. The policy for a request that names none:

1. the principal's own Person Actor, if they have one;
2. otherwise save to `wp_posts` and record **no** Activity.

The server never guesses an Organization or the site Actor. An unattributed local Object is a
real state: it can still be projected for reading, it is simply not published by anyone.

### Scheduled publication

A scheduled post already has a `wp_post` and therefore a stable Object URI, so the identity of
what will be published is settled the moment it is scheduled. The Actor is settled then too.

What must not happen is reading the acting Actor again when the schedule fires. The acting
Actor is the current state of a UI control; the schedule is an intent fixed in the past. An
author who scheduled an Organization's article and has since switched back to their own Person
would otherwise have that article quietly published under the wrong name.

So the choice is frozen at scheduling time and re-verified, not re-read, at execution:

```txt
at scheduling            object_uri, actor identity, expected version,
                         audience snapshot, scheduled_for, state = pending

when it fires            re-verify can_act_as() for that identity
                         → OP serialises the current Object
                         → the Create becomes active, then delivers
                         → or the submission is left failed
```

Two rules follow.

**A pending submission is not an active ledger row.** Measured on 2026-09-28: a `future` post
fails `axismundi_op_post_article_visible()`, `axismundi_op_transform_object()` returns
`ax_op_not_public`, and both an `application/activity+json` and an HTML request to its Object
URI return 404 with no body. Writing a Create for it into the ledger as active would advertise
in the outbox something the Object endpoint correctly refuses to serve. A pending submission is
therefore excluded from the outbox projection, from delivery, and from public Activity reads
until it fires.

(`axismundi_op_resolve_source_by_uri()` does find the `future` post — it resolves sources, not
public objects. Any new endpoint built on the resolver has to apply the visibility gate itself;
the existing ones do.)

**Editing a scheduled post replaces the pending intent.** Nothing has been federated yet, so
there is nothing to `Update`. The pending submission's expected version and audience snapshot
are replaced, and exactly one live intent exists when the schedule fires.

**A schedule without a recorded intent federates nothing.** C3 stores replaceable intent in
`ax_activity_submission`, not in the immutable Activity ledger. The source triple
`(source_owner, source_kind, source_ref)` identifies one current submission, and `intent_uuid`
identifies its replaceable generation. `activity_type` is explicit; the current Post adapter
only dispatches `Create`. This storage identity does not advertise a general Activity scheduler.
Core remains the clock and trigger;
`scheduled_for` is a validation copy of `post_date_gmt`, replaced whenever the post is rescheduled.
Only an explicitly submitted Account can create a pending intent. Old schedules are not backfilled.
At firing, the frozen principal, Actor, source and audience are re-verified. If the resolved
audience has changed, the intent fails rather than silently taking a new audience. The Create
uses the snapshot and consumes the exact intent generation in the ledger's transaction, before
recorded/delivery hooks run. Failed intents remain private and visible to source editors.
The post still becomes public in WordPress if federation fails. No current selection or author's
Person is substituted. See `BRIEF-C3-SCHEDULED-PUBLICATION.md` for implementation and checks.

If `can_act_as()` fails at execution, the submission is left failed and the author is asked to
choose again.

### Objects that predate the ledger

Activating this plugin on a site with existing posts produces Objects with no Create. They are
not backfilled, and `post_author` is specifically not used to invent one: that is the ownership
error this whole design removes, and there is no way to tell a post written as an Organization
from one that was never meant to federate at all.

| what is on record | what the Object gets |
|---|---|
| a Create in this ledger | that Create's attribution |
| legacy metadata a migration can read | whatever that migration establishes, explicitly |
| nothing | no attribution; readable, with no Create, outbox entry or delivery |

Attribution for these is claimed, never inferred. A claim is checked twice — the principal may
edit the post, **and** may act as the chosen Actor — because an editor may revise someone else's
work and because `post_author` cannot name an Organization at all. Where a default is offered it
is narrow: the principal is the author, no Actor was chosen, and their own Person is *suggested*
rather than applied. Administrator proxy edits, imports and cron claim nothing.

A claim settles who the current representation belongs to. It is not a publication and it is not
an `Update`: remote servers have never seen the Object, so there is nothing for them to update.
The first federated `Create` happens later, when someone asks for it, and it happens as a present
act rather than a forged past one. The post may still become publicly readable on schedule — that is WordPress's
decision about its own content — but a federated Create is not made in the name of an
Organization whose authority has been withdrawn, and never falls back to a Person or the site
Actor.

`save_post` firing is not an intent to publish. Autosaves, drafts, scheduled transitions and
administrator proxy saves all reach it, so the editor integration decides when a submission
actually happens rather than submitting on every write.

## 9. What exists today, and the order to get there

Implemented:

- `axismundi_act_submit_c2s()` — the command service. Principal, actor identity and expected
  version are arguments; it verifies `can_act_as()`, the principal's capability over the
  source, and the version, then records. `Create` and `Delete` only.
- The block and classic editors call it as the first local submission adapter, offering an
  identity that the service re-checks rather than trusts.
- `axismundi_act_get_object_attribution()` — attribution read from the Create that began the
  current generation, so a foreign Update cannot move an Object to its editor.
- `Create` on an Object already attributed elsewhere is refused as an unauthorised
  reassignment. `Delete` is authorised by attribution, not by the newest Activity's actor, and
  the principal must still pass `can_act_as()` for it -- a WordPress capability to delete the
  post is not authority to speak as the Organization that published it.

Not yet true, and this file is the target rather than a description:

- The trigger is still OP's `axismundi_op_object_publish_candidate` hook, so publication is
  still started by a projection observing a save rather than by a submitted intent. The
  adapter therefore reads the principal and the offered identity from the ambient request.
- ~~There is no outbox `POST` endpoint.~~ **2026-11-01 정정: 있다.**
  `includes/c2s-outbox.php:115` 가 `POST axismundi/v1/actors/{uuid}/outbox` 를
  `rest_api_init` 에 등록한다. 쿠키+nonce 또는 application password 로 인증하고,
  `can_act_as()` 와 활성 로컬 Actor 를 서비스 경계에서 재검증하며,
  `Idempotency-Key` 와 intent 비교로 재시도를 흡수한다. 받는 것은
  Like · Undo(Like) · Create(Note) · bare Note · Delete(local Object) 이고,
  Create(Note) 는 `c2s-local-object.php` 가 로컬 Object 로 저장한다.
  감사: `audit-c2s-outbox-http.php` · `audit-c2s-outbox-mutations.php`.
  그러므로 위의 "트리거가 저장을 관찰한 투영에서 시작된다" 도 이 경로에는
  해당하지 않는다 — 제출된 의도가 트리거다. 남은 것은 Follow 미수용,
  Update 미구현, IntransitiveActivity 미지원, 그리고 UI 부재다.
- No Update is recorded for local posts. The service refuses the operation rather than
  pretending to accept it, which is why the attribution rule above is exercised only by tests.
- Nothing stops a local Activity from claiming a past `published`. `axismundi_act_datetime()`
  parses with `strtotime` and never compares against the current time, on the same path that
  serves outbound rows (`repository.php` line 1221). §10 states the rule that is missing.

Order:

1. Retire the OP hook, or keep it only as a compatibility adapter that submits, so that intent
   comes from the editor rather than from a projection.
2. Record Update for local posts, with the partial-to-complete translation in §5.
3. Pending submissions are implemented by C3, with frozen identity and atomic consumption.
   A legacy scheduled post without an intent still reaches the adapter with no session and
   publishes under the author's own Person.
4. The outbox `POST` endpoint over the same command service — the first true C2S wire adapter.
   Nothing before this point needs it; React, PWA and any later mobile client call the command
   service the way the editors do.
5. A dedicated `attributedTo` column once an Update may carry a different actor than the
   Create — attribution stops being recoverable from the Create at that point.
6. Reassignment as an explicit, separately authorised command.

## Related

- `axismundi-object-projections/docs/LOCAL-OBJECTS.md` — why identity and body stopped being
  derived at projection time.
- `docs/BOUNDARIES.md`, `docs/LIFECYCLE.md` — the ledger's existing contracts.

## 10. `published` is a claim, and a local Activity may not backdate it

2026-10-25. WordPress lets an author set `post_date` to any past time, so a post can
claim to be published in 1996. That makes `published` **authored metadata, not an
observation**, and it forces a distinction the specification does not make for us.

### The specification requires no equality

ActivityPub §6.2 says what a server copies between a `Create` and its object, and
`published` is not in it.

```txt
SHOULD   actor → object.attributedTo
SHOULD   recipients of the Create → its object, and the object's → the Create,
         on initial distribution
MUST     §6.2.1 -- to/bto/cc/bcc/audience on a bare object are copied to the
         Create the server wraps it in
published   no normative text. It appears only in examples 15, 16, 17.
```

Both are Objects, so `published` means the same thing on each -- "the date and time at
which the object was published". They are therefore allowed to differ, and for imported
material they **should**: the object says 1996, the activity says today, and both are true.

Measured on staging 2026-10-25: our embedded `Create`s currently match their object's
`published` exactly, because nothing has been backdated yet.

### The rule: real time or scheduled, never backwards

A draft is not an activity; it has no ledger row. Sending fixes the time; scheduling fixes
a future time; claiming a past time is forgery. The mail analogy is exact -- a scheduled
send carries a future `Date`, and no send carries 1996.

```txt
핀   A local outbound Activity's `published` is the confirmed submission time, or the
     scheduled time for a scheduled publication. A past value is **refused, not
     silently corrected** -- correcting it would change the author's claim.
핀   This binds every activity type, not `Create`. `Question`, `Offer`, `Like`,
     `Announce` take the same ledger path.
핀   `object.published` stays free. Publishing a 1996 article today gives
     object.published = 1996 and Activity.published = today.
핀   An inbound Activity's past `published` is **the peer's claim** and is recorded as an
     observation, not refused. Applying the guard regardless of direction would break
     federation with any server holding archival material.
```

The guard does not exist yet; §9 lists it among what is not true, with the measurement.

### `feed_sort_at` is an immutability device, not a backdating defence

Recorded because it was asserted twice here and was wrong both times.

```txt
틀렸던 말 1   "COALESCE(published_at, received_at, created_at) replaces an old value
              with the received time."  COALESCE only skips NULL. A 1996 value is chosen.
틀렸던 말 2   "feed_sort_at keeps the feed order stable against a backdated published."
              `axismundi_act_feed_sort_at()` returns `published_at` verbatim when set.
              What it stabilises is the **cursor** -- one immutable key shared by writes,
              upgrades and continuation reads. A past date still sorts to the past.
```

So the feed is protected by the pin above, not by the sort column: once a local activity
cannot claim the past, the only way a distant date reaches our ordering is a remote
observation, which is correct.


### `updated` belongs to the object, never to the activity

Asked 2026-10-25: may a `Create` carry `updated`? AS2 permits it -- a `Create` is an
Object, so the property is available -- but it is wrong in this model and useless to a
receiver.

```txt
불변 사건      LIFECYCLE.md §1 holds an Activity immutable. "the time this was updated"
               on something that is never updated is either a contradiction or noise.
수정의 표현    the object changes, and ActivityPub models that with an `Update`
               activity, not by amending the Create.
수신자         has nothing to do with it. There is no edit-an-activity concept to act on.
```

Measured 2026-10-25, and the codebase is already consistent:

```txt
'updated' =>  emitted in calendar, forum, media-library, note and the media projection
              -- every one of them an **object** projection, from get_post_modified_time()
              no code puts `updated` on an activity document
staging       six Creates, all with activity.updated absent, while their embedded Notes
              carry object.updated
ledger        the payload's `updated` is read in exactly one place, questions.php:187,
              and there it is a **Question object's** value
```

The trap is reading the rule one word too wide. The embedded object **must** keep its
`updated`: that is how a receiver learns a Note has been edited. The distinction is
outside the activity versus inside the object, not "no `updated` anywhere near a Create".

```txt
핀   An activity document carries no `updated`. An activity is an immutable event; a
     modification to its object is expressed as an `Update` activity.
핀   The embedded object keeps `updated`. It is the wire form of its edit history.
핀   `activities.updated_at` is row bookkeeping, not AS2 `updated`. It is not projected.
핀   Each `Update` activity carries its own `published`, and the no-backdating pin above
     applies to it unchanged -- an edit recorded today may not claim to have happened
     earlier.
```

## 11. The federated-object list comes from the ledger

Publishing to the site and publishing to the federation are separate commands. A WP
`publish` may trigger the second -- the way a subscriber mailing does -- but it is not the
same event, and the federated set is therefore not "every published post".

```txt
Activity ledger
  → activities this instance sent (the existing outbound classification,
     not the word "local" as a direction value)
  → activity_type = Create
  → group by object identity
  → apply Delete state and access rights
```

`identity` is the join: a WP post id names a local authored thing, an Object identity names
what federation keeps referring to. Having an identity does not mean "federated" -- the
Create/Update/Delete history attached to it does. That removes any need for a second list
of federated objects.

```txt
federated = a federation publication was confirmed and its Create recorded.
            **Not** delivery success -- an object with no recipients, or one whose
            delivery is still retrying, must not vanish from the list.
```

Two read surfaces follow from the same ledger without being the same query: an Object
DataView is one row per object, an activity feed is one item per activity. And the filter
above is the **local** federated set only; remote objects arrive by other paths such as
`Announce`, so a reader must not restrict everything to `Create`.

2026-10-25 후속 연구 메모: 공동 귀속/발행 동의와 동일 Object의 복수 Create 구상은
`../../../architecture/activitystreams-open-items.md`의
"Research Note: Collaborative Attribution And Publication"에 보존했다. 채택된 프로토콜이
아니며, 기본 C2S 저작이나 Account 전환의 선결 조건으로 추가하지 않는다.

## 12. Question은 와이어에서 Create에 감싸인다 — 저장 소유와는 별개다 (2026-10-26)

AS2 어휘는 `Question`을 `IntransitiveActivity`의 하위로 정의한다. 연합 실무는 그렇지 않고,
FEP-9967이 그 차이를 명시적으로 적는다.

```txt
FEP-9967 "Polls"   Question 은 Create 활동으로 **MUST** 발행된다
                   AS2 가 Question 을 intransitive activity 로 정의하는 것에서 의도적으로 벗어난다
                   투표는 Create(Note), name 이 선택지와 일치, inReplyTo 가 Question,
                   to 가 저자. "The object MUST NOT have a `content` property."
                   다중 선택은 "each vote MUST be sent as a separate activity"
Mastodon 사양서    Question "is used as an Object type instead of as an IntransitiveActivity",
                   "wrapped in a Create just like any other status"
```

이미 기록해 둔 규칙 -- vote 는 `Create(Note){name}` 이고 `content` 가 비어야 분류된다 -- 는
이 FEP 와 일치한다. 어휘가 아니라 와이어를 따른 결과다.

**그러므로 와이어 타입으로 저장 소유를 추론하지 않는다.** 2026-10-26 리뷰에서 같은 추론으로
두 번 틀렸다 -- 먼저 "Question 은 intransitive 라 소스 참조를 가질 수 없다"(와이어상 object
이므로 틀림), 다음 "Question 은 Activity 자체라서 Activities 가 저장한다"(결론은 맞지만
근거가 틀림). 둘은 독립된 사실이다.

```txt
와이어 타입   Create(Question).  FEP-9967 MUST
저장 소유     Activities.        우리 결정이고 와이어 타입에서 따라 나오지 않는다
```

제출 계층의 분기도 AS2 타입 계층이 아니라 **무엇이 제출됐고 누가 그 저장을 소유하는가**로
가른다. 진짜 intransitive 는 `Arrive` · `Travel` 이고 현재 범위 밖이다.

### 측정된 공백 -- 투표 수신 시 Update 를 발행하지 않는다

```txt
FEP-9967   저자는 갱신된 Question 으로 Update 를 발행한다.
           "This activity MUST be immediately delivered to the actor that sent the vote."

측정 (2026-10-26)
  Update 를 발행하는 production 코드   actor-lifecycle.php:53 한 곳뿐 (Actor 프로필 변경)
  questions.php 의 Update 는 전부 수신 처리
    :5    "its results arrive in Update"        받는 쪽 주석
    :624  Create/Update 수신 시 Question 투영
  record_vote() 는 집계를 커밋하고 끝난다. 발행 경로가 없다
  훅은 axismundi_act_question_projected 하나이고 투표 수신이 아니라 투영 시점에 돈다
```

원격 Question 에 투표하는 쪽은 구현되어 있고, **로컬 Question 이 투표를 받았을 때 결과를
되돌려 보내는 쪽이 비어 있다.** 로컬 폴은 자기 집계를 소유하므로 데이터는 맞지만, 투표자는
자기 표가 반영된 것을 보지 못한다.

**다만 이 분기는 아직 도달 불가능하다.** 별도 슬라이스로 떼면 구현할 대상이 없는 슬라이스가
된다.

```txt
question 행          15
vote 행               0        ← record_vote() 가 한 번도 돈 적이 없다
원장 Question         outbound Create 509 (전부 발신, 수신 0)
작성 표면             ax_question CPT 없음 -- Question 작성 UI 가 아직 없다
```

Question 작성이 가능해지는 조건이 사슬로 묶여 있고, Update 발행은 그 사슬의 **완료 조건**이지
앞에 둘 수 있는 작업이 아니다.

```txt
ax_note CPT 컷오프
  → OP C2S 객체 테이블        Note 본문을 소유할 자리
  → Create(Question) 작성 UI  Question 은 Create 의 object 이므로 객체 저장이 먼저다
  → poll 성립                 비로소 로컬 Question 이 투표를 받는다
  → Update 발행이 필수가 된다  FEP-9967 MUST. poll 기능의 완료 조건이다
```

## 13. attachment 은 파일 참조다 — 발행물 참조가 아니다 (2026-10-29)

미디어 라이브러리는 **사이트 공유 자원**이다. 워드프레스 코어는 글을 쓸 때 업로더를 묻지
않으며, 우리는 그 정책을 그대로 가져온다. 로컬 attachment 재사용은 **무조건 허용**이다.

```txt
로컬 attachment    사이트의 파일.  독립 AP 정체성 없음.  업로더 무관, 무조건 허용
리모트 캐시 객체    남의 outbox 에 있는 발행물.  id · attributedTo · 자기 컬렉션 보유
```

선은 "누가 올렸나"가 아니라 **"파일인가 발행물인가"** 다.

### 폐기되는 게이트

`axismundi_op_prepare_local_note()` 의 `edit_post` 검사와 그 주석
("Unknown media ownership is not an implicit upload grant") 은 이 결정으로 폐기된다.
그 게이트는 코어보다 좁은 편집기를 만들고 있었고, 지키는 것도 없었다 -- 측정 결과
업로드 파일은 비공개 글에 붙은 것까지 URL 로 직접 접근 가능하다. WP 는 uploads 를
보호하지 않으므로 그 게이트가 막던 것은 **이미 공개인 바이트의 재사용**뿐이다.

라이선스와 재사용 권한 목록으로 다시 조이는 것은 별도 내부 정책이다. "무조건 허용"을
영구 규칙으로 읽지 말 것.

### 리모트 객체 id 는 attachment 멤버가 될 수 없다

AS2 `attachment` 는 Object 도 Link 도 받으므로 PeerTube Video 를 그 `id` 로 넣는 것은
스펙상 합법이다. 거부하는 근거는 상호운용이다.

```txt
렌더링   수신측은 attachment 를 {type,url,mediaType} 미디어로 그린다.
         전체 객체를 받으면 id 를 역참조하는 구현과 url 만 쓰는 구현이 갈린다
대화     그 Video 의 replies · likes 는 원본 소유다.  우리 Note 에 담기면
         상호작용이 두 곳으로 쪼개진다
삭제     원본이 Delete 를 보내도 우리 Note 의 멤버는 그대로 남는다
저작자   렌더러는 attachment 를 "이 글의 것"으로 표시한다.  남의 저작물이
         저작자 표시 없이 우리 것처럼 보인다
```

마지막 항목은 미디어 권리 결정(creator 는 명시 필드만, `post_author` 폴백 금지)과
정면으로 부딪친다.

리모트 발행물을 가리키는 올바른 동사는 이미 있다 -- `Announce`, FEP-044f `quote`,
`inReplyTo`. 미디어 자체를 쓰려면 그 객체의 `id` 가 아니라 `url`(실제 미디어 파일)을
`attachment` 의 Link 로 넣는다.

**이 네 근거는 리모트 발행물에 대한 것이다** (2026-11-14 범위 명시). 로컬 객체를
`attachment` 멤버로 넣는 것은 합법이고, 살아남는 근거는 "대화" 하나뿐이다 — 삭제와 저작자는
양쪽을 우리가 가지므로 성립하지 않고, 렌더링은 inline 으로 해결된다. 그래서 로컬에 대해서는
금지가 아니라 **레인 분리**가 정책이다: 미디어 라이브러리 파일은 `attachment` 로 간다.
`uploadMedia` 및 업로드한 Video의 참조 발행은 현재 제공하지 않는다.

### 측정된 공백 -- URL 해석이 렌디션을 놓친다

2026-10-29 측정. `attachment_url_to_postid()` 는 전체 크기 원본만 해석한다.

```txt
full                 .../1da5bd...jpg             → 18210
rendition:medium     .../1da5bd...-240x300.jpg    → 0
query                .../1da5bd...jpg?v=2         → 0
protocol-relative    //.../1da5bd...jpg           → 0
```

같은 함수가 `axismundi_op_project_local_object()` 에서 미디어 관계의
`object_attachment_id` 를 정한다. 그러므로 렌디션 URL 로 첨부된 미디어는 `0` 으로
기록되고, **"이 이미지가 어떤 객체에 쓰였나"(used-in) 가 조용히 빈다.** Photon 가상
렌디션을 수용하도록 만들어 둔 터라 렌디션 URL 은 비정상 입력이 아니라 정상 경로다.

인가 결함으로서는 위 결정과 함께 소멸한다. **관계 기록의 완전성 문제로 남는다.**
고칠 자리는 같은 한 줄이고, 이유가 다르다.

### 첨부 계약 구현과 리뷰 보완

로컬 파일 재사용의 edit_post 제한은 제거했고, 원본/메타데이터에 기록된 렌디션/쿼리/
프로토콜 상대/Photon 참조를 실제 첨부 ID로 연결한다. 원본 편집 권한을 부여하는 것은 아니다.

"파일인가 객체 문서인가"는 로컬/리모트에 공통 적용한다. 캐시된 정확한 리모트 객체 ID뿐
아니라 알려진 OP 로컬 본문 URI와 WP 객체 URL도 attachment.url로 거부한다. 로컬 본문의
쿼리/fragment 표기와 attachment 페이지 URL도 파일 참조로 취급하지 않는다. 실제 업로드
파일 URL의 쿼리는 WP 페이지 쿼리로 해석하지 않는다.

원격 거부 범위는 **캐시된 정확한 ID**다. 미캐시 외부 발행물 ID나 리다이렉트는 판별하지
않는다. 제출 중 fetch를 추가하지 않으며, 이 한계를 모든 리모트 발행물 거부로 표현하지 않는다.

성능 후속: 메타데이터의 `LIKE '%"파일명"%'` 조회는 파일명 값에 대한 인덱스 검색이 아니다.
meta_key 조건으로 후보가 좁혀질 수는 있지만 실행 계획/비용은 이번에 측정하지 않았다.
피커·업로드의 ID 기반 참조 계약을 정할 때 함께 검토하며, 이번에 새 역방향 색인을 만들지 않는다.

## 14. 같은 Create, 다른 진입 경로 — 제출 계층은 이미 있다 (2026-11-13)

바깥에서 보면 하나의 `Create`다. 안에서는 **객체가 이 트랜잭션에서 태어났는지**가 다르다.

```txt
C2S outbox POST      "이것을 만들어라"   객체 생성이 이 제출의 부작용이다
CMS publish          "이것을 만들었다"   객체는 이미 있고, 그 사실을 원장에 올린다
```

§2 의 "세 어댑터, 하나의 의미 계층" 이 이 구조를 이미 말하고 있고, §2 의 표는 C2S 와 S2S
를 가른다. 여기서 더 갈라야 하는 것은 **로컬 제출 두 경로**다.

| | C2S outbox POST | 로컬 소스 발행 |
|---|---|---|
| Object URI | 이 트랜잭션에서 발급 | 이미 존재한다 (`axismundi_op_post_object_uri()`) |
| 객체 저장 | 원장 트랜잭션의 participant | 없다. 저장은 이미 끝났다 |
| 원장에 제출하는 `object` | 임베드 (Group audience 면 스냅샷) | URI 문자열 |
| 실패 의미 | 객체도 안 남는다 | 객체는 남고 발행만 안 된다 |

`c2s-local-object.php:123` 의 `$participant` 가 첫 열이고, `post-lifecycle.php:72` 가
`'object' => $object_uri` 로 두 번째 열이다. **표의 마지막 행은 원장 입력이고 최종 HTTP
본문이 아니다** — 직렬화 결과까지 문자열인지는 이번에 재지 않았다. **두 번째 열의 와이어 형태가 FEP-c3ab 가
다루는 바로 그 형태다** — 참조형 `Create`. 그래서 이 분해는 c3ab 와 같은 주장을 공유한다.

### 제출 계층을 새로 만들지 말 것

`wp_ax_activity_submission` 이 이미 있다 (`scheduled-publication.php:5`). 파일 머리말이
스스로 "source-neutral identity; this slice supplies only the WordPress Post Create
adapter/clock" 이라고 적고 있고, 실제로 소스 중립이다 — v12 의 `post_id` 를 버리고
`(source_owner, source_kind, source_ref)` 로 이미 마이그레이션했다.

```txt
intent_uuid        PK. 제출 식별자 — Activity id 와 분리되어 있다
source 삼중        UNIQUE. 소스당 살아 있는 의도는 하나
activity_type      칼럼은 있다. 쓰이는 값은 'Create' 하나뿐
object_uri         참조형 제출의 대상
audience_json      동결된 수신 의도
expected_version   + source_hash. 준비 이후 원본이 바뀌면 거부
state              pending → completed · cancelled · failed
```

식별자도 넷 다 이미 있다. **새 ID 를 발명할 필요가 없다.**

```txt
Object URI      무엇에 관한 사건인가        OP 소유
Activity id     어떤 사건이 일어났는가      원장
intent_uuid     그 등록을 요청한 작업       ax_activity_submission
delivery_id     어느 수신처로 보내는 작업   bridge delivery + recipients
```

재시도가 새 Activity 를 만들지 않는다는 요구도 이미 구조에 있다 — `source_event_key` 가
원장에서 `FOR UPDATE` 로 잠기고, 같은 키에 다른 입력이면 `ax_c2s_retry_conflict` 다.

### 그래서 남은 것은 셋뿐이다

```txt
① intent 행이 시계에만 달려 있다   post_status='future' 일 때만 생긴다. 즉시 발행은
                                   $intent = null 로 통과한다 (c2s.php:169)
② activity_type 이 Create 하나     Update·Delete·Announce 는 intent 행이 없다.
                                   마이그레이션도 'Create' 를 하드코딩한다
③ 별도 소스를 연결한다             업로드 및 JMAP 발 객체는 후속 작업.
```

3단계는 이미 따로 돌릴 수 있다 — `enqueue_delivery()`, `find_delivery($activity_uri)`,
`retry_failed_delivery()`, `cancel_delivery()`, `delivery_report()`.

**독립 호출은 임의 순서가 아니다.** 객체가 준비되기 전에 `Create` 를 기록하지 않고, 기록
전에 배달하지 않는다. 배달이 실패하면 **같은 Activity id 로 배달만** 다시 돌린다. 단계를
분해하는 목적은 순서를 뒤집는 것이 아니라 **멈출 수 있게** 하는 것이다.

그래서 ①도 "즉시 발행에도 intent 행을 만들라"가 아니다. 기록과 배달 사이에서 멈추거나
재개하거나 제출 상태를 조회할 요구가 실제로 생길 때 만든다. 지금 즉시 발행에 intent 행이
없는 것은 결함이 아니라 미사용이다.

### 미디어 업로드에는 스펙이 없다

AP §6.12 Uploading Media 는 **non-normative** 이고, "the precise mechanism is out of scope
for this version of ActivityPub" 라고만 말한다. 규범은 "servers MAY support uploading
document types to be referenced in activities" 한 문장이다. (§6.11 은 Delivery 다.)

바이너리 전송과 발행의 계약은 Rust 클라이언트와 함께 다시 설계한다.

### 가시성과의 접점은 한 문장이다

객체의 조회 정책, 활동의 주소 지정, 실제 inbox 배달은 **각 단계에서 따로** 결정된다.
영상이 이미 익명으로 조회 가능해도 아직 `Create` 를 기록하지 않았을 수 있고, 그 `Create` 를
팔로워에게만 보내도 영상의 조회 정책은 바뀌지 않는다. 같은 판정을
`architecture/activitystreams-open-items.md` 가 이미 적고 있다 — "Create 전에도 파일 자체는
공개다. 객체가 초안이라는 사실도, 해시 파일명도 접근 제어가 아니다."

### 바꾸지 말 것

- **outbox `POST` 이 공개 쓰기 표면이다.** AP §6 가 outbox 제출을 요구한다. 제출 API 는
  내부 진입점 하나가 더 생기는 것이고, outbox 를 읽기 모델로 격하시키는 교체가 아니다.
  CQRS 로 읽는 것은 우리 내부 설명으로는 맞지만 프로토콜 주장으로 쓰면 C2S 클라이언트를
  깬다.
- **C2S 경로의 participant 융합은 의도다.** 저장 실패한 객체에 Create 를 기록하지 않으려면
  한 트랜잭션이어야 한다. 분해 대상은 1-2단계의 *배선*이지 이 원자성이 아니다.
- **`post_author` 는 여전히 `attributedTo` 가 아니다.** §8 "Objects that predate the
  ledger" 가 그대로 적용된다. 참조형 제출은 귀속을 주장으로만 받는다.

### 한 가지 측정되지 않은 것

두 경로가 외부에 **완전히** 같은 사건으로 보이는지는 와이어에서 재지 않았다. 임베드와
URI 참조는 수신 구현에 다르게 보일 수 있고(Mastodon 의 `object` 문자열 처리), 그것이
c3ab 가 묻고 있는 질문이다. "외부에서 같다" 는 우리 의도이며, 측정된 사실로 적지 않는다.

## 15. Authenticated Session discovery

`GET /wp-json/axismundi/v1/users/me` is an Axismundi-specific
authentication and discovery surface, not a public AS2 document or a
standardized AP Session. It uses the same WordPress transport authentication
as outbox submission (Application Password or authenticated cookie with a REST
nonce). The client requests, and the server returns,
`application/ld+json; profile="https://www.w3.org/ns/activitystreams"`.
The private, non-cacheable `c2s:Session` has no top-level `id`; its `url`
names the endpoint, not the authenticated snapshot. A successful login with
no eligible Actor receives an empty `actors` array.

The client uses this route relative to the WordPress REST root. This local
contract does not implement the pre-FEP's proposed
`/.well-known/activitypub` discovery or claim conformance to the draft.

Each entry contains only `id` (the canonical Actor URI). Clients dereference
that URI with an AS2 Accept header to read the Actor and discover its outbox.
The list uses live outbox
authorization, not the current browser selection, JMAP Accounts, or a Principal
ID. It does not advertise signed fetch or imply authorization for every payload.
Outbox POST rechecks authority independently of discovery.

ActivityPub and JMAP are separate sessions that share only authentication.
Clients must not pair a JMAP Account with an ActivityPub Actor; the JMAP
Account carries no link to the Actor (the former `NON-STANDARD` `actorUri`
extension was removed on 2026-11-21). Membership and authorization remain
independent.

Future extension advertisement describes operations the selected Actor can
actually use, not every term the vocabulary registry recognizes. A registered
FEP term, a renderable document, or an Activity accepted by the ledger is not
evidence of C2S submission support. JSON-LD context alone is not a submission
form contract: it does not describe required inputs, validation, or effects.
See [Activity type support](TYPE-SUPPORT.md).

## 16. 백로그: 원장에 들어가는 것은 POST로 받은 Activity뿐 (2026-12-08 소유자, 미구현)

방향만 정해 두고 구현은 미룬다. §12의 "Create(Question) 저장 소유 = Activities"를 바꾸는 결정이다.

```txt
Activities 원장   S2S inbox POST 로 받은 Activity, C2S outbox POST 로 제출된 Activity 만
원격 객체 캐시     우리가 GET(역참조)으로 가져온 것 전부 -- Activity 문서도 포함
                  예: 원격 조회로 fetch 한 Create 는 원장이 아니라 원격 객체 캐시에 들어간다
```

- 이유: Lemmy 의 `Announce(Create(Note))`, Mastodon·Misskey 의 FEP-9967 `Create(Question)` 처럼
  Activity 안에 Activity 나 객체가 감싸여 오는 경우를, "배달받은 것"과 "가져온 것"으로 나눠야 처리할 수 있다.
  가져온 Activity 를 원장에 넣으면, 배달받은 적 없는 것이 수신 기록처럼 보인다.
- C2S 쪽 저장:
  - 맨 `Question` 을 outbox 에 POST(AS2 의 IntransitiveActivity 형태) → Activities 원장.
  - `Create(Question)` 을 POST → `Create` 는 Activities 원장, `Question` 은 OP 로컬 객체 저장소.
    `Create(Note)` 와 같은 갈래가 된다.
- 어려운 점: URI 중복 제거. 같은 Activity URI 가 먼저 GET 으로 캐시에 들어온 뒤 나중에 inbox 로 배달될 수 있고,
  그 반대도 있다. 두 저장소가 같은 URI 를 가질 때 무엇이 권위인지(배달본 우선?), 캐시 행을 지울지 남길지 정해야 한다.
- 관련: 원격 캐시를 "Update/Delete 를 받을 수 있는 객체"로 좁히는 아이디어(원격 캐시 범위 메모)와 같이 본다.

### 현행 예외와 미결정 사항

- 일반 `Announce(Create(Note))`는 바깥 Announce만 기록한다. 원격 Group의 Announce는 예외로, 안쪽 Create를 별도 inbound 행으로
  기록한다(`axismundi_op_unwrap_inbound_group_announce`). 이 예외를 없앨 때도 안쪽 Note 관측·캐시는 유지해야 한다.
- 현재 Remote Objects 저장의 타입 허용 목록에는 `Person`과 `Create`가 없다. 다만 타입 배열에서 첫 허용 항목을 고르므로
  `["Person","Profile"]`처럼 교차하는 문서는 분류가 모호하다. 가져온 문서의 대상 모델을 먼저 정하고,
  Actor URI를 Remote Objects에 넣었을 때는 Remote Actors 경로를 안내하는 방안을 검토한다.
- GET이 Activities 원장에 쓰지 않는다는 원칙과 **어떤 GET을 캐시할지**는 별개다. 원격 Activity는 캐시할 경우 원격 캐시에만
  저장한다. 웹 탐색을 읽기 전용으로 둘지, 어떤 관측·조회가 캐시를 채울지, `proxyUrl`이 기존 캐시를 사용할지는 미결정이다.
  현재 원격 `proxyUrl`은 원본 GET을 중계하며 캐시를 읽거나 채우지 않는다.
