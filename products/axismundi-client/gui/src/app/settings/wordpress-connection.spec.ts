import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { type WordPressMe, avatarUrl, capabilityReport, capabilityRows, foundByLabel, namespaceGroups, reportedCapabilities, roleLabel } from "./wordpress-connection.ts";

const fixture: {me: WordPressMe} =
  JSON.parse(readFileSync(new URL("../wordpress/posts/posts.fixture.json", import.meta.url), "utf8"));

test("capabilities read as yes, no or not known, never a guess", () => {
  assert.deepEqual(capabilityRows(fixture.me).map(row => [row.capability, row.answer]),
    [["upload_files", "unknown"], ["edit_posts", "yes"], ["publish_posts", "no"]]);
  assert.deepEqual(capabilityRows(null).map(row => row.answer), ["unknown", "unknown", "unknown"]);
  assert.equal(roleLabel(fixture.me.user?.roles), "Editor");
  assert.equal(roleLabel(["shop_manager", "author"]), "Shop manager, Author");
  assert.equal(roleLabel([]), "Not reported");
});

test("the avatar is the largest size the site offered, wherever the site points it", () => {
  assert.equal(avatarUrl({"24": "https://secure.gravatar.com/avatar/x?s=24", "96": "https://secure.gravatar.com/avatar/x?s=96",
    "48": "https://secure.gravatar.com/avatar/x?s=48"}), "https://secure.gravatar.com/avatar/x?s=96");
  assert.equal(avatarUrl({"96": "https://example.org/wp-content/uploads/me-96x96.jpg"}),
    "https://example.org/wp-content/uploads/me-96x96.jpg");
  assert.equal(avatarUrl({"96": "javascript:alert(1)"}), null);
  assert.equal(avatarUrl({}), null);
  assert.equal(avatarUrl(undefined), null);
});

test("wp/v2 is the core namespace; the others are listed as advertised, not as plugins", () => {
  assert.deepEqual(namespaceGroups(["axismundi/v1", "wp/v2", "oembed/1.0", "wp-site-health/v1", "wp/v2", "jetpack/v4"]),
    {core: true, others: ["axismundi/v1", "jetpack/v4", "oembed/1.0", "wp-site-health/v1"]});
  assert.equal(namespaceGroups(["oembed/1.0"]).core, false);
  assert.equal(foundByLabel("link_header"), "Link header on the home page");
});

test("a failed or field-less answer is 'not reported', apart from an empty list", () => {
  const me = (user: WordPressMe["user"], error: WordPressMe["error"] = null): WordPressMe =>
    ({user, uploadFiles: null, editPosts: null, publishPosts: null, error});
  assert.equal(capabilityReport(null), "unanswered");
  assert.equal(capabilityReport(me(null, {code: "rest_forbidden", message: "No", status: 403})), "unanswered");
  assert.equal(capabilityReport(me({id: 1, name: "A"})), "not_reported");
  assert.equal(capabilityReport(me({id: 1, capabilities: {}})), "reported");
  assert.equal(capabilityReport(fixture.me), "reported");
});

test("reported capabilities are split by value; what is missing is listed nowhere", () => {
  assert.deepEqual(reportedCapabilities(fixture.me), {granted: ["edit_posts"], denied: ["publish_posts"]});
  assert.deepEqual(reportedCapabilities(null), {granted: [], denied: []});
});
