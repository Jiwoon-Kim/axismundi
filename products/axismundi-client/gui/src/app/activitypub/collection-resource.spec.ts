import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { type CollectionResource, automaticallyAllowedImages, permittedImageMarkup, readStatus } from "./collection-resource.ts";
import { decideImage } from "../wordpress/wordpress-images.ts";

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

test("remote images require consent and their URLs are escaped", () => {
  const images = [
    {url: 'https://example.test/icon?a=1&b="2"'},
  ];
  assert.equal(permittedImageMarkup(images, "blocked"), "");
  assert.match(permittedImageMarkup(images, "allowed"), /a=1&amp;b=&quot;2&quot;/);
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
