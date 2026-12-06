import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { type CollectionPage, type IdentityResult, type ItemView, type MemberView, activityActorRows, appendRows, applyIdentities, actorKind, disambiguators, handle, pendingActivityIds, pendingActorIds, pendingIds, totalLabel } from "./actor-list.ts";
import type { ObjectResult } from "./object-list.ts";
import { displayImages } from "./collection-resource.ts";

const fixture: {page: CollectionPage; identities: IdentityResult[]} = JSON.parse(readFileSync(
  new URL("actor-list.fixture.json", import.meta.url), "utf8",
));

test("Rust's collection page keeps every member form in server order", () => {
  const rows = appendRows([], fixture.page.members);
  assert.deepEqual(rows.map(row => [row.id, row.state]), [
    ["https://example.test/actors/a", "ready"],
    ["https://example.test/actors/b", "ready"],
    ["https://remote.test/users/c", "pending"],
    ["https://remote.test/users/d", "pending"],
  ]);
  assert.equal(fixture.page.next, "https://example.test/collections/1?page=2");
  assert.equal(fixture.page.totalItems, null);
  assert.equal(totalLabel(fixture.page.totalItems, rows.length), "4 shown, total unknown");
});

test("a second page appends without duplicating ids", () => {
  const rows = appendRows(appendRows([], fixture.page.members), fixture.page.members);
  assert.equal(rows.length, 4);
});

test("identity results fill only pending rows and keep unavailable visible", () => {
  const rows = applyIdentities(appendRows([], fixture.page.members), fixture.identities);
  assert.deepEqual(pendingIds(rows), []);
  const c = rows.find(row => row.id.endsWith("/c"))!;
  assert.equal(handle(c), "@bot@remote.test");
  assert.equal(actorKind(c.view), "Service");
  const d = rows.find(row => row.id.endsWith("/d"))!;
  assert.deepEqual([d.state, d.status], ["unavailable", 410]);
});

test("same handle, different ids: two rows, told apart by id", () => {
  const rows = appendRows([], fixture.page.members);
  assert.equal(handle(rows[0]), handle(rows[1]));
  const tails = disambiguators(rows);
  assert.equal(tails.get(rows[0].id), "example.test/actors/a");
  assert.equal(tails.get(rows[1].id), "example.test/actors/b");
  assert.equal(actorKind(rows[1].view), "Group");
});

test("icons come from mediaRefs", () => {
  const rows = appendRows([], fixture.page.members);
  assert.deepEqual(displayImages(rows[0].view!.mediaRefs).map(i => [i.role, i.url]), [["icon", "https://example.test/a.png"]]);
  assert.deepEqual(displayImages(rows[1].view!.mediaRefs), []);
});

/** An Activity view with only what an Activity collection row reads. */
function activity(id: string, actor: string | null): ItemView {
  const base = fixture.page.members.find(member => member.form === "embedded")!;
  const view = (base as {view: ItemView}).view;
  return {...view, id, types: ["Like"], actor: actor ? [actor] : null, object: null};
}

test("an Activity collection gives one Actor row per Activity, in server order, keyed by the Activity", () => {
  const alice = "https://remote.test/users/alice";
  const members: MemberView[] = [
    {form: "embedded", partial: false, view: activity("https://remote.test/likes/1", alice)},
    {form: "reference", id: "https://remote.test/likes/2"},
    {form: "embedded", partial: false, view: activity("https://remote.test/likes/3", alice)},
    {form: "reference", id: "https://remote.test/likes/4"},
  ];
  const first = activityActorRows(members, new Map(), new Map());
  assert.deepEqual(first.map(row => [row.key, row.id, row.state]), [
    ["https://remote.test/likes/1", alice, "pending"],
    ["https://remote.test/likes/2", "https://remote.test/likes/2", "pending"],
    ["https://remote.test/likes/3", alice, "pending"],
    ["https://remote.test/likes/4", "https://remote.test/likes/4", "pending"],
  ]);
  // Activities are read before Actors; one Actor on two rows is resolved once.
  assert.deepEqual(pendingActivityIds(members, new Map()), ["https://remote.test/likes/2", "https://remote.test/likes/4"]);
  assert.deepEqual(pendingActorIds(first), [alice]);

  const activities = new Map<string, ObjectResult>([
    ["https://remote.test/likes/2", {state: "available", id: "https://remote.test/likes/2", view: activity("https://remote.test/likes/2", "https://other.test/u/bob")}],
    ["https://remote.test/likes/4", {state: "unavailable", id: "https://remote.test/likes/4", status: 404}],
  ]);
  const identities = new Map<string, IdentityResult>([[alice, fixture.identities.find(result => result.state === "available")!]]);
  const rows = activityActorRows(members, activities, identities);
  assert.deepEqual(rows.map(row => [row.id === row.key ? "activity" : "actor", row.state]),
    [["actor", "ready"], ["actor", "pending"], ["actor", "ready"], ["activity", "unavailable"]]);
  assert.equal(rows[3].status, 404);
  // The same Actor twice is not an ambiguity to disambiguate.
  assert.equal(disambiguators(rows).size, 0);
});
