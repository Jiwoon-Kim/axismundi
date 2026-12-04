import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { type CollectionResource, type MediaCandidate, automaticallyAllowedImages, displayImages, imageRequestAllowed, readStatus } from "./collection-resource.ts";
import { decideImage } from "../wordpress/wordpress-images.ts";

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
});

test("denied and missing resources are distinct from other failures", () => {
  assert.equal(readStatus(new Error("loader", {cause: "ActivityPub proxy: HTTP 404."})),
    "Resource unavailable or access denied.");
  assert.equal(readStatus("ActivityPub proxy: HTTP 502."), "ActivityPub proxy: HTTP 502.");
});

test("image requests require HTTPS and per-document consent", () => {
  assert.equal(imageRequestAllowed("https://example.test/image", "blocked", () => true), false);
  assert.equal(imageRequestAllowed("https://example.test/image", "site", () => false), false);
  assert.equal(imageRequestAllowed("https://example.test/image", "allowed", () => false), true);
  assert.equal(imageRequestAllowed("https://admin:secret@example.test/image", "allowed", () => true), false);
  assert.equal(imageRequestAllowed("http://localhost/image", "allowed", () => true), false);
});

test("only same-origin documents may autoload site and matching Photon images", () => {
  const site = "https://example.test";
  const images = [
    {url: site + "/image.png"},
    {url: "https://i0.wp.com/example.test/image.png"},
    {url: "https://i0.wp.com/remote.test/image.png"},
    {url: "https://remote.test/image.png"},
  ];
  const filter = (id: string, trusted: URL | null = new URL(site)) =>
    automaticallyAllowedImages(images, id, trusted, (url, origin) => {
      const decision = decideImage(url, origin, false, false);
      return decision.action === "load" && !decision.external;
    });
  for (const id of [site + "/actors/another-actor", site + "/objects/another-actors-note"]) {
    assert.deepEqual(filter(id), images.slice(0, 2));
  }
  assert.deepEqual(filter("https://remote.test/objects/note"), []);
  assert.deepEqual(filter("https://example.test:8443/objects/note"), []);
  assert.deepEqual(filter(site + "/objects/note", null), []);
});
