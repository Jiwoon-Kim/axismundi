import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import {
  acct, appearNote, bytes, conversationOrder, cwLabel, decorationStyle, earlierNote, gridClass, hasConversation, isPreviewable, isPureRenote, laidOver, mediaOf,
  type MisskeyNote, type MisskeyNoteList, onlineLabel, pollState, relativeTime, shouldCollapse, startsHidden, userName, visibilityMark,
} from "./note-model.ts";

const notes: MisskeyNote[] = JSON.parse(readFileSync(new URL("../misskey-timeline.fixture.json", import.meta.url), "utf8"));
const [reply, renote, media] = notes as [MisskeyNote, MisskeyNote, MisskeyNote];

test("a pure renote shows the renoted note; a reply shows itself with its parent", () => {
  assert.equal(isPureRenote(renote), true);
  assert.equal(appearNote(renote).id, "n1");
  assert.equal(appearNote(reply).id, "n3");
  assert.equal(reply.reply?.id, "n2");
  assert.equal(hasConversation(reply), true, "its parent answers another note");
  assert.equal(hasConversation(reply.reply!), false, "the packed parent carries no parent of its own");
  assert.equal(isPureRenote(media), false);
});

test("names and handles as MkUserName and MkAcct write them", () => {
  assert.equal(userName(reply.user), "bob");
  assert.equal(acct(reply.user), "@bob");
  assert.equal(acct({...reply.user, host: "other.test"}), "@bob@other.test");
  assert.equal(userName({...reply.user, name: "Bob B."}), "Bob B.");
});

test("a warning's button says what it hides; files hide by their own flag", () => {
  assert.equal(cwLabel(media), "10 characters / 2 file(s)");
  const {grid, banners} = mediaOf(media.files);
  assert.deepEqual(grid.map(item => item.kind), ["image", "video"]);
  assert.equal(banners.length, 0);
  assert.deepEqual(grid.map(item => startsHidden(item.file)), [true, false]);
  assert.equal(gridClass(2), "n2");
  assert.equal(gridClass(7), "many");
});

test("only browser-safe media is laid out; the rest is a banner", () => {
  assert.equal(isPreviewable("image/png"), true);
  assert.equal(isPreviewable("image/svg+xml"), true);
  assert.equal(isPreviewable("video/x-matroska"), false);
  assert.equal(isPreviewable("application/zip"), false);
  assert.equal(isPreviewable("audio/mpeg; charset=binary"), true);
  assert.equal(bytes(1234), "1.2 KB");
});

test("times with Misskey's words", () => {
  const at = Date.parse("2027-01-01T10:00:00Z");
  assert.equal(relativeTime("2027-01-01T09:59:55Z", at), "Just now");
  assert.equal(relativeTime("2027-01-01T09:59:30Z", at), "30s ago");
  assert.equal(relativeTime("2027-01-01T09:55:00Z", at), "5m ago");
  assert.equal(relativeTime("2026-12-31T10:00:00Z", at), "1d ago");
  assert.equal(relativeTime("2027-01-02T10:00:00Z", at), "Future");
});

test("visibility marks, and a conversation read top down", () => {
  assert.equal(visibilityMark(media), null);
  assert.deepEqual(visibilityMark({...media, visibility: "followers"}), {icon: "lock", label: "Followers"});
  assert.deepEqual(conversationOrder([reply.reply!, reply]).map(note => note.id), ["n3", "n2"]);
});

test("the topmost note shown says whether the thread goes on above", () => {
  const first = {...media, id: "n1", replyId: null}, second = {...media, id: "n2", replyId: "n1"};
  assert.equal(earlierNote([second, reply], reply.reply), "n1", "the top one answers a note not shown");
  assert.equal(earlierNote([first, second], reply.reply), null, "the thread's first note is shown");
  assert.equal(earlierNote([], reply.reply), "n1", "nothing read yet: the note answered is the top one");
  assert.equal(earlierNote([], null), null);
});

test("a refresh lays new notes on top and keeps what was read", () => {
  const over = laidOver([reply, renote], [media, reply]);
  assert.deepEqual(over.items.map(note => note.id), ["n5", "n3", "n4"]);
  assert.equal(over.added, 1);
  assert.equal(over.gap, false);
  assert.equal(laidOver([reply], [media, renote]).gap, true, "nothing in common: notes between may be missing");
  assert.equal(laidOver([], [media]).gap, false);
});

test("a long note folds; one behind a warning does not", () => {
  const long = {...reply, text: "x".repeat(501)};
  assert.equal(shouldCollapse(long), true);
  assert.equal(shouldCollapse({...reply, text: "a\nb\nc\nd\ne\nf\ng\nh\ni\nj"}), true);
  assert.equal(shouldCollapse({...reply, text: "$[x2 big]"}), true);
  assert.equal(shouldCollapse({...long, cw: ""}), false);
  assert.equal(shouldCollapse(reply), false);
  assert.equal(shouldCollapse(reply, 4), true, "four URLs fold it");
  assert.equal(shouldCollapse(reply, 3), false);
});

test("a poll's results show once voted or ended", () => {
  const poll = {multiple: false, expiresAt: "2027-01-01T00:00:00Z", choices: [{text: "a", votes: 2, isVoted: false}, {text: "b", votes: 1, isVoted: false}]};
  assert.deepEqual(pollState(poll, Date.parse("2027-01-02T00:00:00Z")), {total: 3, closed: true, voted: false});
  assert.deepEqual(pollState({...poll, expiresAt: null}, 0), {total: 3, closed: false, voted: false});
});

test("a page of renotes says what each is, and keeps the server's own word on more", () => {
  const page: MisskeyNoteList = JSON.parse(readFileSync(new URL("../misskey-note-page.fixture.json", import.meta.url), "utf8"));
  assert.equal(page.more, true);
  const renote = page.notes.find(note => note.renoteId)!;
  assert.equal(isPureRenote(renote), true);
  // `isPureRenote` in misskey-js: any one of these makes it a note of its own.
  for (const own of [{text: "Look"}, {cw: ""}, {replyId: "n9"}, {fileIds: ["f1"]}, {poll: {multiple: false, expiresAt: null, choices: []}}]) {
    assert.equal(isPureRenote({...renote, ...own}), false, JSON.stringify(own));
  }
  // The renoted note may be gone: still a renote, and nothing else to show in its place.
  assert.equal(isPureRenote({...renote, renote: null}), true);
});

test("an avatar wears its decorations as the server places them", () => {
  const [worn] = reply.user.avatarDecorations;
  assert.deepEqual(decorationStyle(worn!), {rotate: "90deg", scale: "-1 1", translate: "0% -25%"});
  assert.deepEqual(decorationStyle({...worn!, angle: null, flipH: null, offsetY: null}), {rotate: null, scale: null, translate: null});
  assert.deepEqual(renote.user.avatarDecorations, []);
});

test("an unknown activity is said to be unknown, not away", () => {
  assert.equal(onlineLabel(reply.user), "Active");
  assert.equal(onlineLabel(renote.user), "Unknown");
  assert.equal(onlineLabel({...reply.user, onlineStatus: "offline"}), "Offline");
  assert.equal(onlineLabel({...reply.user, onlineStatus: null}), null);
});
