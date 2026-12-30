import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import type { MastodonStatus } from "../timeline/timeline-model.ts";
import { hashtagOf, tagName } from "./hashtag-model.ts";

const fixture: {home: {items: MastodonStatus[]}; hashtag: {items: MastodonStatus[]; next: string | null}} =
  JSON.parse(readFileSync(new URL("../mastodon-timeline.fixture.json", import.meta.url), "utf8"));

test("a link is a hashtag as Mastodon web reads it", () => {
  assert.equal(hashtagOf("#WordPress", null), "WordPress");
  assert.equal(hashtagOf("＃日本", null), "日本", "the full-width mark");
  assert.equal(hashtagOf("WordPress", "see #"), "WordPress", "a # just before the link");
  assert.equal(hashtagOf("#100%", null), null, "a % is not a tag");
  assert.equal(hashtagOf("@alice", null), null);
  assert.equal(hashtagOf("example.org", "see "), null);
  assert.equal(hashtagOf("#", null), null, "no name");
});

test("the server's spelling wins over the text's", () => {
  const tags = [{name: "wordpress", url: "https://mastodon.social/tags/wordpress"}, {name: "café", url: ""}];
  assert.equal(tagName("WordPress", tags), "wordpress", "case folds");
  assert.equal(tagName("cafe", tags), "café", "accents fold, as the server folds them");
  assert.equal(tagName("Startup", tags), "Startup", "not among the status's tags: the text's own");
  assert.equal(tagName("x", []), "x", "a bio has no tags");
});

test("the IPC carries a status's tags and a hashtag page", () => {
  const status = fixture.home.items[0].reblog!;
  assert.deepEqual(status.tags, [{name: "x", url: "https://example.org/tags/x"}]);
  assert.equal(tagName("X", status.tags), "x");
  assert.equal(fixture.hashtag.items[0].id, fixture.home.items[0].id);
  assert.equal(fixture.hashtag.next, "88");
});

test("the followed list after an answer: an unfollow leaves at once, a follow waits for the list", async () => {
  const {afterFollow, tagKey} = await import("./hashtag-model.ts");
  const tag = (id: string, name: string, following: boolean) => ({id, name, url: "", following});
  const list = [tag("1", "wordpress", true), tag("2", "pokemongo", true)];
  assert.deepEqual(afterFollow(list, tag("1", "WordPress", false)).map(t => t.id), ["2"]);
  assert.deepEqual(afterFollow(list, tag("9", "rust", true)).map(t => t.id), ["1", "2"], "Mastodon web reads the list again");
  assert.equal(tagKey("#WordPress"), "wordpress");
  assert.equal(tagKey("＃ｗｏｒｄ"), "word", "full-width forms fold");
});

test("the IPC carries a tag and the followed list", () => {
  const ipc = JSON.parse(readFileSync(new URL("../mastodon-timeline.fixture.json", import.meta.url), "utf8"));
  assert.deepEqual(ipc.tag, {id: "7", name: "WordPress", url: "https://example.org/tags/wordpress", following: true});
  assert.equal(ipc.followedTags.items[0].name, "WordPress");
  assert.equal(ipc.followedTags.next, "12");
});
