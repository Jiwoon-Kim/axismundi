import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { type CollectionResource, type MediaCandidate, type MediaRef, applyLocalized, declaredAttachmentUrls, displayImages, imageRequestAllowed, isDeclaredAttachment, readStatus } from "./collection-resource.ts";

test("media slots select one raster candidate independently of source order", () => {
  const candidate = (name: string, width: number, mediaType: string | null = null): MediaCandidate =>
    ({href: "https://example.test/" + name, width, mediaType, height: null, rel: [], name, hreflang: null});
  const candidates = [candidate("z", 64), candidate("a", 64), candidate("unsupported", 64, "image/svg+xml"), candidate("large", 640, "image/png")];
  const select = (values: MediaCandidate[]) => displayImages([
    {role: "icon", form: "object", candidates: values},
    {role: "image", form: "object", candidates: values},
  ]);
  assert.deepEqual(select(candidates), select([...candidates].reverse()));
  assert.deepEqual(select(candidates).map(({role, alt}) => [role, alt]), [["icon", "a"], ["image", "large"]]);
});

test("Rust's collection projection retains server links and keeps extensions in raw", () => {
  const resource: CollectionResource = JSON.parse(readFileSync(
    new URL("collection-resource.fixture.json", import.meta.url), "utf8",
  ));
  assert.deepEqual(resource.view.items, ["https://example.test/item"]);
  assert.equal(resource.view.next, "https://example.test/next");
  assert.equal(resource.tombstone, false);
  assert.ok(resource.raw?.includes('"publicKey"'));
  assert.ok(!Object.hasOwn(resource.view, "publicKey"));
  // A disk copy says so, in the names the profile note reads.
  assert.deepEqual(resource.cached, {fetchedAt: 1796642781, stale: true});
});

test("denied and missing resources are distinct from other failures", () => {
  assert.equal(readStatus(new Error("loader", {cause: "ActivityPub proxy: HTTP 404."})),
    "Resource unavailable or access denied.");
  assert.equal(readStatus("ActivityPub proxy: HTTP 502."), "ActivityPub proxy: HTTP 502.");
});

test("image requests require HTTPS and follow the permission", () => {
  assert.equal(imageRequestAllowed("https://example.test/image", "blocked", () => true), false);
  assert.equal(imageRequestAllowed("https://example.test/image", "declared", () => false), false);
  assert.equal(imageRequestAllowed("https://example.test/image", "declared", () => true), true);
  assert.equal(imageRequestAllowed("https://example.test/image", "allowed", () => false), true);
  assert.equal(imageRequestAllowed("https://admin:secret@example.test/image", "allowed", () => true), false);
  assert.equal(imageRequestAllowed("http://localhost/image", "allowed", () => true), false);
});

test("a body image loads by default only when the object declares it as an attachment", () => {
  const candidate = (href: string): MediaCandidate =>
    ({href, mediaType: null, width: null, height: null, rel: [], name: null, hreflang: null});
  const refs: MediaRef[] = [
    {role: "attachment", form: "link", candidates: [candidate("https://media.test/a.png"), candidate("https://media.test/a-small.png")]},
    {role: "icon", form: "iri", candidates: [candidate("https://media.test/icon.png")]},
    {role: "attachment", form: "iri", candidates: [candidate("not a url")]},
  ];
  const declared = declaredAttachmentUrls(refs);
  assert.deepEqual([...declared], ["https://media.test/a.png", "https://media.test/a-small.png"]);
  assert.equal(isDeclaredAttachment("https://MEDIA.test/a.png", declared), true);
  assert.equal(isDeclaredAttachment("https://media.test/a-small.png", declared), true);
  // The icon is declared media, but not an attachment the body may point at.
  assert.equal(isDeclaredAttachment("https://media.test/icon.png", declared), false);
  assert.equal(isDeclaredAttachment("https://tracker.test/pixel.gif", declared), false);
  assert.equal(isDeclaredAttachment("not a url", declared), false);
});

test("a language re-read applies only to the document and choice it was made for", () => {
  const doc = (raw: string, name: string, item: unknown = null) =>
    ({raw, tombstone: false, item, view: {id: "urn:" + raw, name}} as unknown as CollectionResource);
  const alice = doc("alice", "Alice"), bob = doc("bob", "Bob");
  const aliceJa = {params: {raw: "alice", id: "urn:alice", language: "ja"}, result: doc("alice", "アリス", {name: "アリス"})};

  assert.equal(applyLocalized(alice, aliceJa, "ja")?.view.name, "アリス");
  // The profile is an Actor's (item null): the re-read's item is not attached.
  assert.equal(applyLocalized(alice, aliceJa, "ja")?.item, null);
  // Switched to Bob while Alice's Japanese was still arriving: Bob is shown as read, not with Alice's name.
  assert.equal(applyLocalized(bob, aliceJa, "ja"), bob);
  // Back to Automatic (or another language) before the result arrived: the stale result is ignored.
  assert.equal(applyLocalized(alice, aliceJa, "auto"), alice);
  assert.equal(applyLocalized(alice, aliceJa, "en"), alice);
});
