import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { type Me, type MediaItem, type MediaPage, type Upload, errorText, fileName, plainText, renditions, thumbnailUrl,
  title, uploadAllowed, uploadOutcome } from "./media-model.ts";

const fixture: {me: Record<"allowed" | "denied" | "unknown", Me>; list: MediaPage; get: MediaItem;
  upload: Record<"ready" | "failed" | "unknown" | "unconfirmed", Upload>} =
  JSON.parse(readFileSync(new URL("media.fixture.json", import.meta.url), "utf8"));

test("the Rust fixture reads as the GUI types it", () => {
  assert.equal(fixture.list.items[0].id, 42);
  assert.equal(fixture.list.totalPages, 1);
  assert.equal(fixture.get.mime_type, "image/png");
  assert.equal(fixture.upload.unconfirmed.kind === "unconfirmed" && fixture.upload.unconfirmed.attachmentId, 42);
});

test("only an explicit false turns uploading off; not knowing leaves it to the server", () => {
  assert.equal(uploadAllowed(fixture.me.allowed), true);
  assert.equal(uploadAllowed(fixture.me.denied), false);
  assert.equal(uploadAllowed(fixture.me.unknown), true);
  assert.equal(uploadAllowed(null), true);
});

test("each upload result lands in its own queue state, and only a refusal offers a retry", () => {
  const states = Object.fromEntries(Object.entries(fixture.upload).map(([key, upload]) => [key, uploadOutcome(upload)]));
  assert.deepEqual(states, {
    ready: {state: "done", message: null},
    failed: {state: "failed", message: "This account cannot upload media."},
    unknown: {state: "unknown", message: "No answer from WordPress (HTTP 504). It may have been saved — check the media list before trying again."},
    unconfirmed: {state: "unconfirmed", message: "Saved as #42, but it could not be read back yet. Refresh the list."},
  });
  assert.equal(uploadOutcome({kind: "failed", code: "x", message: "Too big", status: 413}).message, "The server refused the file as too large.");
  assert.equal(uploadOutcome({kind: "unknown"}).message?.startsWith("No answer from WordPress. "), true);
});

test("errors read as sentences with their WordPress code", () => {
  assert.equal(errorText({code: "rest_forbidden", message: "Sorry, you are not allowed.", status: 403}), "Sorry, you are not allowed. (rest_forbidden)");
  assert.equal(errorText({code: "http_error", message: "WordPress returned an HTTP error.", status: 429}),
    "WordPress returned an HTTP error. (HTTP 429)");
  assert.equal(errorText({code: "local_request", message: "WordPress is not available on this connection.", status: null}),
    "WordPress is not available on this connection.");
  assert.match(errorText({code: "invalid_pagination", message: "x", status: null}), /cannot be paged/);
  assert.equal(errorText("boom"), "boom");
});

test("titles are text, names come from the stored file, and only given http(s) renditions are used", () => {
  assert.equal(plainText("Tom&#8217;s <em>cat</em> &amp; &quot;dog&quot; &#x1F600; &bogus;"), "Tom’s cat & \"dog\" 😀 &bogus;");
  const item: MediaItem = {id: 7, title: {rendered: ""}, source_url: "https://site.test/wp-content/uploads/2026/11/%ED%95%9C.png",
    media_details: {file: "2026/11/한글.png", sizes: {
      medium: {width: 300, height: 200, source_url: "https://cdn.test/m.png"},
      thumbnail: {width: 150, height: 150, source_url: "javascript:alert(1)"},
      full: {width: 1200, height: 800, source_url: "https://site.test/full.png"},
    }}};
  assert.equal(fileName(item), "한글.png");
  assert.equal(title(item), "한글.png");
  assert.equal(thumbnailUrl(item), "https://cdn.test/m.png");
  assert.deepEqual(renditions(item).map(size => [size.name, size.url]),
    [["thumbnail", null], ["medium", "https://cdn.test/m.png"], ["full", "https://site.test/full.png"]]);
  assert.equal(fileName({id: 1, source_url: "https://site.test/a/b%20c.jpg?x=1"}), "b c.jpg");
  assert.equal(title({id: 9}), "#9");
});
