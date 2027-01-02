import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { quoteNotice } from "./quote-model.ts";
import type { MastodonStatus } from "./timeline-model.ts";

const fixture = readFileSync(new URL("../mastodon-timeline.fixture.json", import.meta.url), "utf8");
const post = {account: {acct: "b@example.org"}} as MastodonStatus;
const open = {action: null, names: ""}, warn = {action: "warn", names: "Food"} as const, hide = {action: "hide", names: "Food"} as const;
const text = (...args: Parameters<typeof quoteNotice>) => quoteNotice(...args)?.text ?? null;

test("a quote the server does not show is not the same as no quote", () => {
  assert.match(fixture, /"quote": \{\s*"state": "pending",\s*"status": null\s*\}/);
  assert.deepEqual(quoteNotice("pending", null, open, false), {text: "Post pending", reveal: false, pending: true});
  assert.equal(text("revoked", null, open, false), "Post removed by author");
  for (const state of ["deleted", "rejected", "unauthorized", "accepted", "some_new_state"]) {
    assert.equal(text(state, null, open, false), "Post unavailable", state);
  }
});

test("a post that came is shown, unless its author is blocked or muted", () => {
  assert.equal(quoteNotice("accepted", post, open, false), null);
  assert.equal(quoteNotice("some_new_state", post, open, false), null);
  assert.equal(text("muted_account", post, open, false), "This post is hidden because you've muted @b@example.org.");
  assert.equal(text("blocked_account", post, open, false), "This post is hidden because you've blocked @b@example.org.");
  assert.equal(text("blocked_domain", post, open, false), "This post is hidden because you've blocked example.org.");
  assert.equal(quoteNotice("muted_account", post, open, false)?.reveal, true);
  assert.equal(quoteNotice("muted_account", post, open, true), null, "Show anyway");
});

test("filters cover a quote, and only a warning one can be passed", () => {
  assert.deepEqual(quoteNotice("accepted", post, warn, false), {text: "Hidden due to your filter “Food”", reveal: true, pending: false});
  assert.equal(quoteNotice("accepted", post, warn, true), null);
  assert.equal(quoteNotice("accepted", post, hide, true)?.reveal, false);
});
