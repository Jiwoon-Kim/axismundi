import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { type CollectionPage, groupByOwner, ownerLabel, roleLabel, statusLabel } from "./collections-model.ts";

// The IPC contract: Rust serializes a real core answer and compares it with this file.
const fixture: {list: CollectionPage; listPost: CollectionPage} =
  JSON.parse(readFileSync(new URL("collections.fixture.json", import.meta.url), "utf8"));

test("the Rust fixture reads as the GUI types it: role, advertised_as and status are independent", () => {
  const [shared, inbox, sent] = fixture.list.items;
  assert.deepEqual([shared.owner.type, shared.role, shared.advertised_as], ["site", "shared_inbox", "endpoints.sharedInbox"]);
  assert.equal(inbox.advertised_as, "inbox");
  assert.equal(sent.advertised_as, null, "an unadvertised collection keeps its IRI");
  assert.match(sent.id, /\/collections\/[0-9a-f-]{36}$/);
  const [likes] = fixture.listPost.items;
  assert.deepEqual([likes.owner.type, likes.owner.post_id, likes.status], ["post", 11005, "closed"]);
});

test("labels: known roles read as words, no role is a user collection, active shows no badge", () => {
  assert.equal(roleLabel("shared_inbox"), "Shared inbox");
  assert.equal(roleLabel("bookmarks"), "bookmarks", "an unknown role keeps its name");
  assert.equal(roleLabel(null), "No role");
  assert.equal(statusLabel("active"), null);
  assert.equal(statusLabel("closed"), "Closed");
  assert.equal(statusLabel("tombstone"), "Deleted");
});

test("rows group by owner in server order, named from the Actors ledger when it has the Actor", () => {
  const groups = groupByOwner(fixture.list.items);
  assert.deepEqual(groups.map(group => group.items.length), [1, 2]);
  const names = new Map([["0b0c6f9e-1111-4a2b-9c3d-000000000001", "Kim Jiwoon"]]);
  assert.equal(ownerLabel(groups[0].owner, names), "Site");
  assert.equal(ownerLabel(groups[1].owner, names), "Kim Jiwoon");
  assert.equal(ownerLabel(groups[1].owner, new Map()), groups[1].owner.id, "an unknown Actor is named by its id");
  assert.equal(ownerLabel(fixture.listPost.items[0].owner, names), "Post 11005");
  const [shared, inbox, sent] = fixture.list.items;
  const interleaved = groupByOwner([inbox, shared, sent]);
  assert.deepEqual(interleaved.map(group => group.owner.type), ["actor", "site"], "a later slot of one owner joins its first group");
  assert.deepEqual(interleaved[0].items.map(item => item.role), ["inbox", "sent"]);
});
