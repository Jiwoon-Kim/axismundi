import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { LOCAL_OBJECT_TYPES, type LocalObjectDetail, type LocalObjectPage, MAX_OBJECT_TYPES, audienceIcon, audienceLabel,
  coAuthors, localObjectsRequest, localObjectsViewParams, objectActorName, objectIcon, objectStatusLabel, objectTitle,
  readLocalObjectsView, sameLocalObjectsView } from "./local-objects-model.ts";

// The IPC contract: Rust serializes real core answers and compares them with this file (BRIEF-WP-OBJECTS.md).
const fixture: {list: LocalObjectPage; listView: LocalObjectPage; get: LocalObjectDetail} =
  JSON.parse(readFileSync(new URL("local-objects.fixture.json", import.meta.url), "utf8"));
const ME = "https://blog.example/wp-json/axismundi/activitypub/actors/0b0c6f9e-1111-4a2b-9c3d-000000000001";

test("the Rust fixture reads as the GUI types it: uuid, id and origin; the document only in the detail", () => {
  for (const row of [...fixture.list.items, ...fixture.listView.items, fixture.get.object]) {
    assert.match(row.uuid, /^[0-9a-f-]{36}$/);
    assert.equal(row.origin, "local");
    assert.ok(row.id.endsWith(`/objects/${row.uuid}`), "a C2S object's id comes from its ledger uuid");
    assert.ok(Array.isArray(row.attributed_to), "attributedTo is a set, never a scalar");
    assert.ok(["public", "followers", "direct"].includes(row.audience));
  }
  for (const row of [...fixture.list.items, ...fixture.listView.items]) {
    assert.equal("document" in row, false, "the list never carries the document");
  }
  assert.ok(fixture.get.object.document !== undefined, "the detail does");
  assert.equal(fixture.list.edit, false);
  assert.equal(fixture.listView.edit, false);
  assert.equal("activity_counts" in fixture.listView.items[0], false, "edit fields stay out of view");
});

test("hidden recipients never reach a list row; they are the detail's, for the authority", () => {
  for (const row of [...fixture.list.items, ...fixture.listView.items]) {
    assert.equal(JSON.stringify(row).includes("\"bcc\""), false);
    assert.equal(JSON.stringify(row).includes("\"bto\""), false);
  }
});

test("an object with no Create is still an object: it lists, and its visibility is its addressing", () => {
  const [video] = fixture.list.items;
  assert.equal(video.type, "Video");
  assert.equal(video.activity_counts, undefined, "view rows do not expose Activity counts");
  assert.equal(video.audience, "direct");
  assert.equal(video.public, false);
});

test("the authority is one and sits in the set; co-authors are the rest, and a broken set is not guessed", () => {
  const note = fixture.list.items[1];
  assert.equal(note.authority.id, ME);
  assert.deepEqual(coAuthors(note)!.map(actor => actor.id), [note.attributed_to[1].id]);
  assert.deepEqual(coAuthors(fixture.list.items[0]), [], "sole author: no co-authors");
  const broken = {authority: note.authority, attributed_to: [note.attributed_to[1]]};
  assert.equal(coAuthors(broken), null, "authority missing from the set breaks the ledger invariant");
  const duplicated = {authority: note.authority, attributed_to: [note.authority, note.attributed_to[1], note.attributed_to[1]]};
  assert.equal(coAuthors(duplicated)!.length, 1);
});

test("names and titles fall back without inventing", () => {
  assert.equal(objectActorName({id: ME, name: "Kim Jiwoon"}), "Kim Jiwoon");
  assert.equal(objectActorName({id: ME, preferred_username: "jiwoon"}), "@jiwoon");
  assert.equal(objectActorName({id: "https://social.example/users/alice"}), "social.example/users/alice");
  assert.equal(objectTitle(fixture.list.items[0]), "Harbor at dusk");
  assert.equal(objectTitle(fixture.list.items[1]), "Hello, fediverse.");
  assert.equal(objectTitle({type: "Video", id: `${ME}/objects/5a1e0000-0000-4000-8000-000000000009`, name: null, excerpt: ""}),
    "Video · 5a1e0000…");
});

test("audience, icon and status labels", () => {
  assert.deepEqual([audienceLabel("public"), audienceLabel("followers"), audienceLabel("direct")], ["Public", "Followers", "Direct"]);
  assert.equal(audienceIcon("followers"), "group");
  assert.equal(objectIcon(fixture.list.items[0]), "movie");
  assert.equal(objectIcon({type: "Note", media: null, status: "deleted"}), "delete");
  assert.equal(objectIcon({type: "Note", media: {url: "https://x.example/a.png", media_type: "image/png"}, status: "active"}), "image");
  assert.equal(objectStatusLabel("active"), null);
  assert.equal(objectStatusLabel("deleted"), "Deleted");
});

test("the view round-trips through the URL and keeps to what the server takes", () => {
  const params: Record<string, string> = {attributedTo: ME, type: "Video,Note,Wave", status: "deleted", audience: "direct", page: "1001"};
  const view = readLocalObjectsView(key => params[key] ?? null);
  assert.deepEqual(view, {attributedTo: ME, types: ["Note", "Video"], status: "deleted", audience: "direct", page: 1001, perPage: 25});
  assert.deepEqual(localObjectsRequest(view), {page: 1001, perPage: 25, fresh: false,
    query: {attributedTo: ME, types: ["Note", "Video"], status: "deleted", audience: "direct"}});
  assert.ok(sameLocalObjectsView(view, readLocalObjectsView(key => params[key] ?? null)));
  // attributedTo is an Actor URI: a handle or a ledger uuid is not one.
  assert.equal(readLocalObjectsView(key => (key === "attributedTo" ? "@jiwoon@blog.example" : null)).attributedTo, "");
  assert.equal(readLocalObjectsView(key => (key === "attributedTo" ? "0b0c6f9e-1111-4a2b-9c3d-000000000001" : null)).attributedTo, "");
  assert.equal(readLocalObjectsView(key => (key === "status" ? "active" : null)).status, "", "active is the default");
  assert.equal(readLocalObjectsView(key => (key === "audience" ? "everyone" : null)).audience, "");
  const all = readLocalObjectsView(key => (key === "type" ? LOCAL_OBJECT_TYPES.join(",") : null));
  assert.ok(all.types.length <= MAX_OBJECT_TYPES);
  assert.deepEqual(localObjectsViewParams({attributedTo: "", page: 1, audience: ""}), {attributedTo: null, page: null, audience: null});
  assert.equal(localObjectsViewParams({types: ["Video", "Note"]}).type, "Note,Video", "chips keep the canonical order");
});
