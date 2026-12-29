import assert from "node:assert/strict";
import { test } from "node:test";
import { emojiParts, keptClasses, type MastodonEmoji } from "./mastodon-content-model.ts";

const blob: MastodonEmoji = {shortcode: "blobcat", url: "https://files.example/b.gif", staticUrl: "https://files.example/b.png"};
const soup: MastodonEmoji = {shortcode: "soup_2", url: "https://files.example/s.png", staticUrl: "https://files.example/s.png"};

test("only the shortcodes the entity declared become emoji", () => {
  assert.deepEqual(emojiParts("hi :blobcat: and :other:", [blob]), [{text: "hi "}, {emoji: blob}, {text: " and :other:"}]);
  assert.deepEqual(emojiParts(":blobcat:", []), [{text: ":blobcat:"}], "no declared emoji: the text as it is");
  assert.deepEqual(emojiParts("", [blob]), []);
});

test("emoji next to each other and after an unknown colon run are all found", () => {
  assert.deepEqual(emojiParts(":blobcat::soup_2:", [blob, soup]), [{emoji: blob}, {emoji: soup}]);
  assert.deepEqual(emojiParts("x:nope:blobcat:", [blob]), [{text: "x:nope"}, {emoji: blob}]);
  assert.deepEqual(emojiParts("a :b: c", [blob]), [{text: "a :b: c"}], "a one-letter name is not a shortcode");
});

test("only Mastodon's reading classes are kept", () => {
  assert.equal(keptClasses("u-url mention"), "u-url mention");
  assert.equal(keptClasses("invisible"), "invisible");
  assert.equal(keptClasses("quote-inline h-card"), "quote-inline h-card");
  assert.equal(keptClasses("status-link unhandled-link"), "");
});
