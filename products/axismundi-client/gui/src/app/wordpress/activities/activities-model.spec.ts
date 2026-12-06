import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { ACTIVITY_TYPES, type ActivityDetail, type ActivityPage, activitiesRequest, activitiesViewParams, activityActorName, activityTime,
  MAX_TYPES, activityVerb, collectionSummary, objectLabel, readActivitiesView, sameActivitiesView, statusLabel } from "./activities-model.ts";

// The IPC contract: Rust serializes real core answers and compares them with this file (BRIEF-WP-ACTIVITIES.md).
const fixture: {list: ActivityPage; listView: ActivityPage; get: ActivityDetail} =
  JSON.parse(readFileSync(new URL("activities.fixture.json", import.meta.url), "utf8"));
const ME = "0b0c6f9e-1111-4a2b-9c3d-000000000001";

test("the Rust fixture reads as the GUI types it: uuid, id and origin on every row, never direction", () => {
  const [received, sent] = fixture.list.items;
  assert.deepEqual([received.origin, sent.origin], ["remote", "local"]);
  for (const row of [...fixture.list.items, ...fixture.listView.items, fixture.get.activity]) {
    assert.match(row.uuid, /^[0-9a-f-]{36}$/);
    assert.equal("direction" in row, false, "the API speaks origin; direction stays a column name");
  }
  assert.notEqual(received.uuid, URL.parse(received.id)?.pathname, "a remote row's uuid is this site's, not in its id");
  assert.equal(fixture.listView.edit, false);
  assert.equal(fixture.listView.items[0].payload, undefined, "view carries no payload");
  assert.equal(fixture.listView.items[0].collections, undefined, "nor collections");
});

test("a row reads as a sentence: who, the verb, what, when", () => {
  const [received, sent] = fixture.list.items;
  assert.equal(activityActorName(received.actor), "Alice");
  assert.equal(activityVerb(received.type), "created");
  assert.equal(activityVerb(sent.type), "liked");
  assert.equal(activityVerb("Wave"), "Wave", "an unknown type keeps its name");
  assert.equal(objectLabel(received), "Note · social.example/…/2");
  assert.equal(objectLabel(sent), "social.example/…/1");
  assert.equal(objectLabel({object: null, object_type: null}), null);
  assert.equal(activityTime(received), "2026-12-05T10:00:00Z");
  assert.equal(activityTime({published: null, received: "2026-01-01T00:00:00Z"}), "2026-01-01T00:00:00Z");
});

test("an Actor the Actors ledger does not hold is named by its id", () => {
  const unknown = fixture.listView.items[0].actor;
  assert.equal(unknown.uuid, undefined);
  assert.equal(activityActorName(unknown), "blog.example/wp-json/axismundi/activitypub/actors/0b0c6f9e-1111-4a2b-9c3d-000000000009");
  assert.equal(activityActorName({id: "https://a.example/u", name: " ", handle: "bob@a.example"}), "@bob@a.example");
});

test("one row can sit in an outbox and an inbox at once (self-addressing): each collection shows once", () => {
  const self = {collections: [{actor: ME, kind: "outbox" as const}, {actor: ME, kind: "inbox" as const, received_via: "actor"},
    {actor: ME, kind: "inbox" as const}]};
  assert.deepEqual(collectionSummary(self), ["Outbox", "Inbox"]);
  assert.deepEqual(collectionSummary(self, ME), ["Outbox", "Inbox"]);
  assert.deepEqual(collectionSummary(self, "someone-else"), [], "focus shows only that Actor's collections");
  assert.deepEqual(collectionSummary(fixture.list.items[0]), ["Inbox"]);
  assert.deepEqual(collectionSummary(fixture.listView.items[0]), ["Outbox"], "view lists no collections but counts them");
  // The list sends counts and no collections without a filter: the counts are summarized, not the (absent) list.
  assert.deepEqual(collectionSummary({collection_counts: {outbox: 1, inbox: 4200}}), ["Outbox", "4200 inboxes"]);
  for (const row of [...fixture.list.items, ...fixture.listView.items]) assert.equal("payload" in row, false, "the list never carries payloads");
  assert.ok(fixture.get.activity.payload !== undefined, "the detail does");
  // A shared-inbox delivery at Mastodon scale: counted, never listed.
  const fanout = {collections: Array.from({length: 3000}, (_, n) => ({actor: `a${n}`, kind: "inbox" as const}))};
  assert.deepEqual(collectionSummary(fanout), ["3000 inboxes"]);
  assert.deepEqual(collectionSummary(fanout, "a7"), ["Inbox"]);
});

test("only what is not plainly active gets a status chip", () => {
  assert.equal(statusLabel("active"), null);
  assert.equal(statusLabel("undone"), "Undone");
});

test("the view round-trips through the URL; origin and actor/collection are independent", () => {
  const params: Record<string, string> = {actor: ME.toUpperCase(), collection: "inbox", origin: "local", type: "Like,Create,Wave",
    status: "undone", page: "3"};
  const view = readActivitiesView(key => params[key] ?? null);
  assert.deepEqual(view, {actor: ME, collection: "inbox", origin: "local", types: ["Create", "Like"], status: "undone", page: 3, perPage: 25});
  assert.deepEqual(activitiesRequest(view), {page: 3, perPage: 25, fresh: false,
    query: {actor: ME, collection: "inbox", origin: "local", types: ["Create", "Like"], status: "undone"}});
  assert.deepEqual(activitiesRequest(readActivitiesView(() => null)).query, {}, "everything this session may see, active");
  assert.equal(readActivitiesView(key => key === "collection" ? "inbox" : null).collection, "", "a collection needs its Actor");
  assert.equal(readActivitiesView(key => key === "actor" ? "not-a-uuid" : null).actor, "");
  assert.equal(readActivitiesView(key => key === "status" ? "active" : null).status, "", "active is the default, not a word");
  assert.deepEqual(activitiesViewParams({actor: ""}), {actor: null, collection: null}, "dropping the Actor drops its collection");
  assert.deepEqual(activitiesViewParams({actor: ME, collection: "outbox"}), {actor: ME, collection: "outbox"});
  assert.ok(!sameActivitiesView(view, {...view, origin: "remote"}));
});

test("the view keeps to what the server takes: at most MAX_TYPES types, and pages past 1000", () => {
  const all = ACTIVITY_TYPES.join(",");
  const view = readActivitiesView(key => ({type: all, page: "1001"} as Record<string, string>)[key] ?? null);
  assert.equal(view.types.length, MAX_TYPES);
  assert.equal(view.page, 1001, "next from page 1000 is page 1001, not page 1");
  assert.equal(activitiesViewParams({types: [...ACTIVITY_TYPES]}).type!.split(",").length, MAX_TYPES);
  assert.equal(readActivitiesView(key => (key === "page" ? "1e400" : null)).page, 1);
});
