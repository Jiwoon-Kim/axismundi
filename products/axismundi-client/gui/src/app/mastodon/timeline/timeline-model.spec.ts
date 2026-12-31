import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import {
  authorName, focusPosition, filterKey, galleryRatio, FILTER_LABEL, DEFAULT_FILTER,
  DEFAULT_READING, compareIds, type MastodonHomePage, type MastodonPage, type MastodonReading, type MastodonStatus, type MastodonThread, gapFilled, handle,
  laidOver, mediaHidden, mediaState, pollShare, shortTime, shown, textFolded,
} from "./timeline-model.ts";

const fixture: {home: MastodonHomePage; thread: MastodonThread; reading: MastodonReading} =
  JSON.parse(readFileSync(new URL("../mastodon-timeline.fixture.json", import.meta.url), "utf8"));

test("a boost row shows the boosted status, keeping who boosted it", () => {
  const row = fixture.home.items[0];
  assert.equal(row.account.acct, "a");
  assert.equal(shown(row).account.acct, "b@example.org");
  assert.equal(fixture.home.next, "199");
  assert.equal(fixture.home.partial, false);
  assert.equal(fixture.thread.status.id, shown(row).id);
});

test("a content warning folds the text and sensitive hides only the media", () => {
  const status = shown(fixture.home.items[0]);
  assert.equal(textFolded(status, DEFAULT_READING), true);
  assert.equal(mediaHidden(status, DEFAULT_READING), true);
  const plain = {...status, spoilerText: ""};
  assert.equal(textFolded(plain, DEFAULT_READING), false, "sensitive alone does not fold the text");
  assert.equal(mediaHidden(plain, DEFAULT_READING), true);
  assert.equal(mediaHidden({...status, sensitive: false}, DEFAULT_READING), false);
});

test("the account's reading preferences decide what starts open", () => {
  const status = shown(fixture.home.items[0]);
  assert.equal(textFolded(status, {...DEFAULT_READING, expandSpoilers: true}), false);
  assert.equal(mediaHidden(status, {...DEFAULT_READING, expandMedia: "show_all"}), false);
  assert.equal(mediaHidden({...status, sensitive: false}, {...DEFAULT_READING, expandMedia: "hide_all"}), true);
  assert.equal(mediaHidden({...status, media: []}, {...DEFAULT_READING, expandMedia: "hide_all"}), false, "nothing to hide");
});

test("handles name the server for local accounts", () => {
  const author = fixture.home.items[0].account;
  assert.equal(handle(author, "mastodon.social"), "@a@mastodon.social");
  assert.equal(handle(shown(fixture.home.items[0]).account, "mastodon.social"), "@b@example.org");
});

test("short times", () => {
  const now = Date.parse("2026-12-29T12:00:00Z");
  assert.equal(shortTime("2026-12-29T11:59:30Z", now), "now");
  assert.equal(shortTime("2026-12-29T11:15:00Z", now), "45m");
  assert.equal(shortTime("2026-12-29T09:00:00Z", now), "3h");
  assert.equal(shortTime("2026-12-27T12:00:00Z", now), "2d");
});

test("poll shares stay hidden while the server hides counts", () => {
  const poll = {options: [], expired: false, expiresAt: null, votesCount: 4, multiple: false};
  assert.equal(pollShare(poll, 1), 25);
  assert.equal(pollShare(poll, null), null);
  assert.equal(pollShare({...poll, votesCount: 0}, 0), 0);
});

const row = (id: string): MastodonStatus => ({...fixture.home.items[0], id, reblog: null});

test("a refresh puts newer posts above what is being read", () => {
  const current = [row("5"), row("4"), row("3")];
  assert.deepEqual(laidOver(current, [row("7"), row("6"), row("5"), row("4")]).items.map(r => r.id), ["7", "6", "5", "4", "3"]);
  assert.equal(laidOver(current, [row("5")]).items.length, 3, "nothing new");
});

test("a refresh that does not reach the old top leaves a gap, filled page by page", () => {
  const current = [row("5"), row("4")];
  const over = laidOver(current, [row("9"), row("8")]);
  assert.deepEqual(over.items.map(r => r.id), ["9", "8", "5", "4"]);
  assert.deepEqual([...over.gaps], ["8"]);
  const half = gapFilled(over.items, over.gaps, "8", [row("7")]);
  assert.deepEqual(half.items.map(r => r.id), ["9", "8", "7", "5", "4"]);
  assert.deepEqual([...half.gaps], ["7"]);
  const done = gapFilled(half.items, half.gaps, "7", [row("6"), row("5")]);
  assert.deepEqual(done.items.map(r => r.id), ["9", "8", "7", "6", "5", "4"]);
  assert.equal(done.gaps.size, 0);
});

test("a second refresh past an unfilled gap keeps both gaps", () => {
  const first = laidOver([row("5"), row("4")], [row("9"), row("8")]);
  const second = laidOver(first.items, [row("20"), row("19")], first.gaps);
  assert.deepEqual(second.items.map(r => r.id), ["20", "19", "9", "8", "5", "4"]);
  assert.deepEqual([...second.gaps].sort(), ["19", "8"]);
  const upper = gapFilled(second.items, second.gaps, "19", [row("18"), row("9")]);
  assert.deepEqual(upper.items.map(r => r.id), ["20", "19", "18", "9", "8", "5", "4"]);
  assert.deepEqual([...upper.gaps], ["8"], "the lower gap is still there to fill");
});

test("a refresh that spans a gap fills it with what it carries", () => {
  const current = [row("10"), row("9"), row("6")];
  const whole = laidOver(current, [row("10"), row("9"), row("8"), row("7"), row("6")], new Set(["9"]));
  assert.deepEqual(whole.items.map(r => r.id), ["10", "9", "8", "7", "6"]);
  assert.equal(whole.gaps.size, 0, "covered to the row under it: closed");
  const part = laidOver(current, [row("11"), row("10"), row("9"), row("8")], new Set(["9"]));
  assert.deepEqual(part.items.map(r => r.id), ["11", "10", "9", "8", "6"]);
  assert.deepEqual([...part.gaps], ["8"], "ends inside it: the gap moves below the page");
});

test("a gap's page that runs past a lower gap fills that one too", () => {
  const current = [row("20"), row("19"), row("9"), row("8"), row("5")];
  const filled = gapFilled(current, new Set(["19", "8"]), "19", [row("18"), row("9"), row("8"), row("7"), row("6")]);
  assert.deepEqual(filled.items.map(r => r.id), ["20", "19", "18", "9", "8", "7", "6", "5"]);
  assert.deepEqual([...filled.gaps], ["6"]);
});

test("ids compare as numbers", () => {
  assert.ok(compareIds("117869072564095551", "99999999999999999") > 0);
  assert.ok(compareIds("8", "19") < 0);
});

test("posts the server sends again replace the listed copy, in place", () => {
  const edited = {...row("4"), content: "<p>edited</p>", spoilerText: "New warning"};
  const over = laidOver([row("5"), row("4"), row("3")], [row("6"), row("5"), edited]);
  assert.deepEqual(over.items.map(r => r.id), ["6", "5", "4", "3"]);
  assert.equal(over.items[2].content, "<p>edited</p>");
  assert.equal(over.items[2].spoilerText, "New warning");
});

test("a content warning covers the media too, sensitive or not", () => {
  const status = {...shown(fixture.home.items[0]), sensitive: false};
  assert.equal(mediaState(status, textFolded(status, DEFAULT_READING), mediaHidden(status, DEFAULT_READING)), "none",
    "warning + not sensitive: nothing drawn, nothing loaded, while folded");
  assert.equal(mediaState(status, false, mediaHidden(status, DEFAULT_READING)), "shown", "opened: the media show");
  const sensitive = {...status, sensitive: true};
  assert.equal(mediaState(sensitive, false, mediaHidden(sensitive, DEFAULT_READING)), "hidden", "opened: sensitive media still hidden");
  assert.equal(mediaState({...status, spoilerText: ""}, false, false), "shown");
});

test("an empty display name shows the username, as Mastodon web, never the whole handle", () => {
  assert.equal(authorName({displayName: "  ", acct: "Fluke@feddit.uk", username: "Fluke"}), "Fluke");
  assert.equal(authorName({displayName: "Github Projects", acct: "githubprojects@threads.net", username: "githubprojects"}), "Github Projects");
  assert.equal(authorName({displayName: "", acct: "old@example.org"}), "old", "an author read before username was carried");
});

test("a focus point becomes object-position as Mastodon web reads it (y up), centre without one", () => {
  assert.equal(focusPosition({focus: null}), "50% 50%");
  assert.equal(focusPosition({focus: {x: -0.5, y: 1}}), "25% 0%", "left of centre, at the top");
  assert.equal(focusPosition({focus: {x: 1, y: -1}}), "100% 100%");
  const boost = fixture.home.items.find(row => row.reblog?.media.length)!.reblog!.media[0]!;
  assert.equal(boost.blurhash, "LEHV6nWB2yk8pyo0adR*.7kCMdnj", "the fixture carries the hash");
  assert.equal(focusPosition(boost), "25% 0%");
});

test("the two profile switches name four lists, and the default is Mastodon web's", () => {
  assert.equal(filterKey({replies: true, boosts: true}), "all");
  assert.equal(filterKey({replies: true, boosts: false}), "posts-and-replies");
  assert.equal(filterKey({replies: false, boosts: true}), "posts-and-boosts");
  assert.equal(filterKey({replies: false, boosts: false}), "posts");
  assert.equal(FILTER_LABEL[filterKey(DEFAULT_FILTER)], "Posts and boosts");
});

test("the reply line reads as Mastodon web's prepend, naming only an account already at hand", async () => {
  const {accountsIn, replyLine} = await import("./timeline-model.ts");
  const row = fixture.home.items[0]!;
  const other = {...row.account, id: "77", displayName: "Other"};
  const known = accountsIn([row, {...row, id: "x", account: other}]);
  const reply = (to: string | null) => ({...row, reblog: null, inReplyToId: to === null ? null : "500", inReplyToAccountId: to});
  assert.equal(replyLine(reply(null), known), null);
  assert.deepEqual(replyLine(reply(row.account.id), known), {text: "Continuing a thread", name: null, link: ["/mastodon/statuses", "500"]});
  assert.deepEqual(replyLine(reply("77"), known), {text: "Replying to ", name: other, link: ["/mastodon/statuses", "500"]});
  assert.deepEqual(replyLine(reply("999"), known), {text: "Replying to thread", name: null, link: null});
});

test("the gallery takes Mastodon web's shape: one at its own ratio, audio 16:9, several 3:2", () => {
  const one = (kind: string, width: number | null, height: number | null) => [{kind, width, height}];
  assert.equal(galleryRatio(one("image", 640, 960)), 640 / 960);
  assert.equal(galleryRatio(one("image", null, null)), 3 / 2);
  assert.equal(galleryRatio(one("gifv", 640, 360)), 640 / 360);
  assert.equal(galleryRatio(one("audio", 640, 640)), 16 / 9);
  assert.equal(galleryRatio([...one("image", 640, 960), ...one("image", 640, 360)]), 3 / 2);
  assert.equal(galleryRatio([...one("image", 1, 1), ...one("image", 1, 1), ...one("image", 1, 1), ...one("image", 1, 1)]), 3 / 2);
});

test("a post just published goes on top of a loaded, complete Home, never a private message, and once", async () => {
  const { homeTakes } = await import("./timeline-model.ts");
  const rows = [{id: "5"}];
  assert.equal(homeTakes({id: "9", visibility: "public"}, rows, true), true);
  assert.equal(homeTakes({id: "9", visibility: "private"}, rows, true), true, "followers-only is in the author's Home");
  assert.equal(homeTakes({id: "9", visibility: "direct"}, rows, true), false, "a private message is not");
  assert.equal(homeTakes({id: "9", visibility: "public"}, rows, false), false, "a partial or unloaded feed takes nothing");
  assert.equal(homeTakes({id: "9", visibility: "public"}, [], true), false);
  assert.equal(homeTakes({id: "5", visibility: "public"}, rows, true), false, "not twice");
});
