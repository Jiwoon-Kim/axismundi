import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { type CollectionPage, type IdentityResult, appendRows, applyIdentities, actorKind, disambiguators, handle, pendingIds, totalLabel } from "./actor-list.ts";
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
