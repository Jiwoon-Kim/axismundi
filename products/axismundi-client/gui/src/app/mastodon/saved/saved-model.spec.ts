import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import type { MastodonSavedPage } from "./saved-model.ts";

const fixture: {saved: MastodonSavedPage} =
  JSON.parse(readFileSync(new URL("../mastodon-timeline.fixture.json", import.meta.url), "utf8"));

test("a saved page comes as the timeline's statuses with the server's own cursor", async () => {
  const {SAVED_TEXT} = await import("./saved-model.ts");
  const row = fixture.saved.items[0]!;
  assert.equal(typeof row.id, "string");
  assert.equal(typeof row.account.acct, "string");
  assert.equal(fixture.saved.next, "77");
  assert.equal(SAVED_TEXT.bookmarks.title, "Saved Posts");
  assert.equal(SAVED_TEXT.favourites.title, "Liked Posts");
});
