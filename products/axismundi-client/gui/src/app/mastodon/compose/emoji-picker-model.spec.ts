import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import {
  type MastodonCustomEmoji, RECENT_KEPT, customGroups, insertGlyph, insertShortcode, readRecent, rememberRecent, searchEmojis,
} from "./emoji-picker-model.ts";

const ipc = JSON.parse(readFileSync(new URL("../mastodon-timeline.fixture.json", import.meta.url), "utf8"));
const emoji = (shortcode: string, category: string | null = null): MastodonCustomEmoji =>
  ({shortcode, url: `https://f.example/${shortcode}.png`, staticUrl: `https://f.example/${shortcode}.png`, category});

test("the IPC answer is the picker's list", () => {
  const listed: MastodonCustomEmoji[] = ipc.customEmojis;
  assert.deepEqual(listed, [{shortcode: "blobcat", url: "https://files.example.org/blobcat.gif",
    staticUrl: "https://files.example.org/blobcat.png", category: "Blobs"}]);
});

test("the server's categories go inside the one Custom section: Uncategorized first, then by name", () => {
  const all = [emoji("zeta", "Zoo"), emoji("plain"), emoji("cat", "Animals"), emoji("dog", "Animals")];
  assert.deepEqual(customGroups(all).map(g => [g.id, g.title, g.emojis.map(e => e.shortcode)]), [
    ["custom:", "Uncategorized", ["plain"]],
    ["custom:Animals", "Animals", ["cat", "dog"]],
    ["custom:Zoo", "Zoo", ["zeta"]],
  ]);
  assert.deepEqual(customGroups([emoji("cat", "Animals")]).map(g => g.id), ["custom:Animals"]);
  assert.deepEqual(customGroups([]), []);
});

test("the search: a shortcode starting with the query, then one containing it, colons ignored", () => {
  const all = [emoji("blobcat"), emoji("catjam"), emoji("dog"), emoji("cat")];
  assert.deepEqual(searchEmojis(all, ":cat").map(e => e.shortcode), ["catjam", "cat", "blobcat"]);
  assert.deepEqual(searchEmojis(all, "CAT:").map(e => e.shortcode), ["catjam", "cat", "blobcat"]);
  assert.deepEqual(searchEmojis(all, "  "), []);
  assert.deepEqual(searchEmojis(all, "zzz"), []);
});

test("inserting: a space after, a space before only when the character before would join the shortcode", () => {
  assert.deepEqual(insertShortcode("", 0, "cat"), {text: ":cat: ", caret: 6});
  assert.deepEqual(insertShortcode("hi", 2, "cat"), {text: "hi :cat: ", caret: 9});
  assert.deepEqual(insertShortcode("hi ", 3, "cat"), {text: "hi :cat: ", caret: 9});
  assert.deepEqual(insertShortcode("a\nb", 2, "cat"), {text: "a\n:cat: b", caret: 8});
  assert.deepEqual(insertShortcode("<p>", 3, "cat"), {text: "<p>:cat: ", caret: 9});
  assert.deepEqual(insertShortcode("ab", 1, "cat"), {text: "a :cat: b", caret: 8}, "in the middle of a word");
  assert.deepEqual(insertShortcode("ab", 99, "cat"), {text: "ab :cat: ", caret: 9}, "a caret past the end is the end");
});

test("a Unicode emoji goes in whole with a space after it", () => {
  const family = "\u{1F468}\u200D\u{1F469}\u200D\u{1F467}";
  assert.deepEqual(insertGlyph("hi", 2, family), {text: `hi${family} `, caret: 2 + family.length + 1});
  assert.deepEqual(insertGlyph("ab", 1, "X"), {text: "aX b", caret: 3});
});

test("recent: newest first, once each, at most what is kept, and read back only when sound", () => {
  let recent: string[] = [];
  for (const value of [":a1:", "X", ":b2:", "X"]) recent = rememberRecent(recent, value);
  assert.deepEqual(recent, ["X", ":b2:", ":a1:"]);
  for (let i = 0; i < 40; i++) recent = rememberRecent(recent, `:e${i}:`);
  assert.equal(recent.length, RECENT_KEPT);
  assert.equal(recent[0], ":e39:");
  assert.deepEqual(readRecent(JSON.stringify([":ok:", 3, "", "Y"])), [":ok:", "Y"]);
  assert.deepEqual(readRecent("{"), []);
  assert.deepEqual(readRecent('{"a":1}'), []);
});
