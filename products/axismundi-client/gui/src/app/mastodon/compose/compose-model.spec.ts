import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import {
  type MastodonComposeSetup, changed, chooseVisibility, composeErrors, composeTitle, countedLength, newDraft, newStatus,
  languageList, localLanguageName, publishLabel, replyDraft, searchLanguages, replyMentions, replyVisibility, visibilityOf,
} from "./compose-model.ts";
import type { MastodonStatus } from "../timeline/timeline-model.ts";

const ipc = JSON.parse(readFileSync(new URL("../mastodon-timeline.fixture.json", import.meta.url), "utf8"));

test("the setup the IPC answers is what the composer reads", () => {
  const setup: MastodonComposeSetup = ipc.composeSetup;
  assert.equal(setup.maxCharacters, 500);
  assert.equal(setup.charactersReservedPerUrl, 23);
  assert.deepEqual(setup.languages, [{code: "ko", name: "Korean"}]);
});

const status = (over: Partial<MastodonStatus>): MastodonStatus => ({
  ...ipc.thread.status, account: {...ipc.thread.status.account, id: "1", acct: "bob@example.org"},
  mentions: [], spoilerText: "", visibility: "public", language: null, ...over,
});

test("a reply mentions the author and everyone mentioned, once each, but not the signed-in account", () => {
  const replied = status({mentions: [{id: "9", acct: "me", url: ""}, {id: "2", acct: "carol", url: ""}, {id: "1", acct: "bob@example.org", url: ""}]});
  assert.equal(replyMentions(replied, "9"), "@bob@example.org @carol ");
  assert.equal(replyMentions(status({account: {...replied.account, id: "9", acct: "me"}}), "9"), "");
});

test("a reply is no more open than its post or the account's default, and keeps its warning and language", () => {
  assert.equal(replyVisibility("private", "public"), "private");
  assert.equal(replyVisibility("public", "unlisted"), "unlisted");
  assert.equal(replyVisibility("direct", "public"), "direct");
  assert.equal(replyVisibility("unknown", "public"), "public");
  const draft = replyDraft(status({spoilerText: "spoilers", language: "ja", visibility: "unlisted"}), "9", "public", "ko");
  assert.deepEqual([draft.text, draft.spoilerText, draft.visibility, draft.language], ["@bob@example.org ", "spoilers", "unlisted", "ja"]);
  assert.equal(replyDraft(status({}), "9", "public", "ko").language, "ko", "the account's language when the post has none");
  assert.equal(newStatus(draft).inReplyToId, draft.replyTo!.id);
});

test("the visibility menu turns public, unlisted and followers-only as Mastodon web's", () => {
  assert.equal(chooseVisibility("public", "unlisted", "public"), "unlisted");
  assert.equal(chooseVisibility("unlisted", "unlisted", "public"), "public");
  assert.equal(chooseVisibility("private", "unlisted", "public"), "private", "the box is off for followers-only");
  assert.equal(chooseVisibility("public", "private", "public"), "private");
  assert.equal(chooseVisibility("private", "public", "public"), "public");
  assert.equal(chooseVisibility("private", "public", "unlisted"), "unlisted", "back to the account's unlisted default");
  assert.equal(chooseVisibility("unlisted", "public", "public"), "unlisted", "Public keeps a hidden-from-search choice");
  assert.equal(visibilityOf("private"), "private");
  assert.equal(visibilityOf(null), "public");
});

test("titles and the submit label follow the kind of post", () => {
  const replied = status({});
  assert.equal(composeTitle({visibility: "public", replyTo: null}), "New post");
  assert.equal(composeTitle({visibility: "direct", replyTo: null}), "New message");
  assert.equal(composeTitle({visibility: "private", replyTo: replied}), "New reply");
  assert.equal(composeTitle({visibility: "direct", replyTo: replied}), "New private reply");
  assert.equal(publishLabel({visibility: "direct"}), "Send");
  assert.equal(publishLabel({visibility: "unlisted"}), "Publish");
});

test("the count is graphemes, a link counts as the server's URL length and a mention without its domain", () => {
  assert.equal(countedLength("🇰🇷 👨‍👩‍👧 é", "", 23), 5, "a flag, a family and an accented letter are one each");
  assert.equal(countedLength("see https://example.org/a/very/long/path?query=1.", "", 23), "see ".length + 23 + 1);
  assert.equal(countedLength("hi @alice@mastodon.example", "", 23), "hi @alice".length);
  assert.equal(countedLength("mail me@example.org", "", 23), "mail me@example.org".length, "an address is no mention");
  assert.equal(countedLength("body", "cw", 23), 6, "the warning counts");
});

test("a draft is changed by text other than it started with or a warning, and checked before sending", () => {
  const draft = newDraft("public", "ko");
  assert.equal(changed(draft, ""), false);
  assert.equal(changed({...draft, text: "@bob "}, "@bob "), false, "a reply's mentions alone are no draft");
  assert.equal(changed({...draft, spoilerText: "cw"}, ""), true);
  assert.deepEqual(composeErrors({text: "  ", spoilerText: ""}, 500, 23), ["empty"]);
  assert.deepEqual(composeErrors({text: "x".repeat(6), spoilerText: ""}, 5, 23), ["too-long"]);
  assert.deepEqual(composeErrors({text: "", spoilerText: "only a warning"}, 500, 23), []);
});

test("the language menu: the current language first, the server's order, and a search over three names", () => {
  const all = [{code: "aa", name: "Afar"}, {code: "en", name: "English"}, {code: "de", name: "German"},
    {code: "ko", name: "Korean"}, {code: "ja", name: "Japanese"}];
  const list = languageList(all, "ko", "en");
  assert.deepEqual(list.map(l => l.code), ["ko", "en", "aa", "de", "ja"]);
  assert.equal(list[0]!.localName, "한국어");
  assert.equal(list.find(l => l.code === "de")!.localName, "Deutsch");
  assert.equal(localLanguageName("zz", "Unknown"), "Unknown", "a code Intl does not know keeps the English name");
  assert.deepEqual(searchLanguages(list, "").map(l => l.code), ["ko", "en", "aa", "de", "ja"]);
  assert.deepEqual(searchLanguages(list, "de").map(l => l.code), ["de"], "the code, then the own name Deutsch");
  assert.deepEqual(searchLanguages(list, "한").map(l => l.code), ["ko"], "the own name");
  assert.deepEqual(searchLanguages(list, "an").map(l => l.code), ["ko", "de", "ja"], "anywhere, in the list's order");
  assert.deepEqual(searchLanguages(list, "e", 2).map(l => l.code), ["en", "ko"], "at most the limit");
  assert.deepEqual(searchLanguages(list, "xyz"), []);
});
