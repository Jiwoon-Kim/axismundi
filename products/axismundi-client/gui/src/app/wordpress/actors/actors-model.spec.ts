import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { type ActorDetail, type ActorImport, type ActorPage, actorHandle, actorName, actorsRequest, actorsViewParams, importResource,
  groupByType, readActorsView, sameActorsView, statusLabel, webUrl } from "./actors-model.ts";

// The IPC contract: Rust serializes real core answers and compares them with this file (BRIEF-WP-ACTORS-DIRECTORY.md).
const fixture: {list: ActorPage; listView: ActorPage; get: ActorDetail; import: ActorImport} =
  JSON.parse(readFileSync(new URL("actors.fixture.json", import.meta.url), "utf8"));

test("the Rust fixture reads as the GUI types it: one ledger, local and remote rows together", () => {
  assert.deepEqual(fixture.list.items.map(actor => [actor.origin, actor.identity_id]), [["local", 3], ["remote", 416]]);
  assert.equal(fixture.list.edit, true);
  assert.equal(fixture.listView.edit, false);
  assert.equal(fixture.listView.items[0].identity_id, undefined, "view carries no ledger internals");
  assert.equal(fixture.import.created, true);
  assert.notEqual(fixture.import.actor.uuid, "313024ad-c8c1-45aa-9a44-a491c308b7d4", "the row's uuid is this site's, not the IRI's");
});

test("an Actor is named by its name, then @username, then its id; handles read @user@host", () => {
  const [local, empty] = fixture.list.items;
  assert.equal(actorName(local), "Kim Jiwoon");
  assert.equal(actorName(empty), "example.com/users/other-tsdl1gas");
  assert.equal(actorName({id: "https://a.example/", name: " ", preferred_username: "bob"}), "@bob");
  assert.equal(actorHandle(local), "@tester@blog.example");
  assert.equal(actorHandle(empty), null);
  assert.equal(webUrl("javascript:alert(1)"), null);
  assert.equal(webUrl(local.link), "https://blog.example/@tester");
});

test("the view round-trips through the URL and becomes the request", () => {
  const params: Record<string, string> = {origin: "remote", type: "Group,Person,Bogus", search: " alice ", status: "disabled", page: "2", view: "grid"};
  const view = readActorsView(key => params[key] ?? null);
  assert.deepEqual(view, {origin: "remote", types: ["Person", "Group"], search: "alice", status: "disabled", collection: "", page: 2, perPage: 24, layout: "grid"});
  assert.deepEqual(actorsRequest(view), {page: 2, perPage: 24, fresh: false,
    query: {search: "alice", origin: "remote", types: ["Person", "Group"], status: "disabled"}});
  assert.deepEqual(actorsRequest(readActorsView(() => null)).query, {}, "All origins, the server's default statuses");
  assert.deepEqual(actorsViewParams({origin: "", types: [], search: "", status: "", page: 1, layout: "list"}),
    {origin: null, type: null, search: null, status: null, page: null, view: null});
  assert.ok(!sameActorsView(view, {...view, types: ["Person"]}));
});

test("a collection scope comes from the URL only as a lowercase UUID, and is sent as a filter", () => {
  const uuid = "20b584d1-ed5c-425f-b4eb-964d60bb6b9b";
  const view = readActorsView(key => ({collection: uuid, type: "Group"} as Record<string, string>)[key] ?? null);
  assert.equal(view.collection, uuid);
  assert.deepEqual(actorsRequest(view).query, {types: ["Group"], collection: uuid});
  assert.equal(readActorsView(key => key === "collection" ? "../actors" : null).collection, "");
  assert.equal(readActorsView(key => key === "collection" ? uuid.toUpperCase() : null).collection, "");
  assert.deepEqual(actorsViewParams({collection: ""}), {collection: null});
  assert.ok(!sameActorsView(view, {...view, collection: ""}));
});

test("type headings follow server order: one run per type, never re-sorted", () => {
  const actor = (type: string, name: string) => ({...fixture.list.items[0], type, name});
  const groups = groupByType([actor("Person", "b"), actor("Person", "z"), actor("Group", "a"), actor("Person", "late")]);
  assert.deepEqual(groups.map(group => [group.type, group.items.map(item => item.name)]),
    [["Person", ["b", "z"]], ["Group", ["a"]], ["Person", ["late"]]]);
  assert.deepEqual(groupByType([]), []);
});

test("only what is not plainly public gets a status chip", () => {
  assert.equal(statusLabel("public"), null);
  assert.equal(statusLabel("disabled"), "Disabled");
  assert.equal(statusLabel("tombstone"), "Deleted");
});

test("Import takes an acct or an https URL, as wp-admin's Fetch Actor does", () => {
  assert.equal(importResource(" @thaumiel999@designbusan.ai.kr "), "@thaumiel999@designbusan.ai.kr");
  assert.equal(importResource("acct:alice@social.example"), "acct:alice@social.example");
  assert.equal(importResource("https://social.example/@alice"), "https://social.example/@alice");
  assert.equal(importResource("http://social.example/@alice"), null);
  assert.equal(importResource("alice"), null);
  assert.equal(importResource(""), null);
});
