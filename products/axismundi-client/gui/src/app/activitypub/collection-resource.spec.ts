import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { type CollectionResource, permittedImageMarkup, readStatus } from "./collection-resource.ts";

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
