import { test } from "node:test";
import assert from "node:assert/strict";
import { canPick, canUseChip, replayed, canToggle, chipOrder, isSupportedUnicode, normalizedReaction, reactionImage, reactionName, readUnicodeList,
  withReaction, withoutReaction } from "./reaction-model.ts";

test("reaction names and the keys a note counts them under", () => {
  assert.equal(reactionName(":blobcat@.:"), "blobcat");
  assert.equal(reactionName(":party@other.test:"), "party@other.test");
  assert.equal(reactionName("👍"), "👍");
  assert.equal(normalizedReaction(":blobcat:"), ":blobcat@.:", "a local custom emoji gains the local mark");
  assert.equal(normalizedReaction("❤️"), "❤", "VS16 goes");
  assert.equal(normalizedReaction("🏳️‍🌈"), "🏳️‍🌈", "but not from a ZWJ sequence");
});

test("a chip's image: local from this server's list, remote from the note, never a non-http URL", () => {
  const local = new Map([["blobcat", "https://m.test/e/blobcat"]]);
  const remote = {"blobcat@other.test": "https://other.test/e/blobcat", "bad@other.test": "javascript:x"};
  assert.equal(reactionImage(":blobcat@.:", remote, local), "https://m.test/e/blobcat");
  assert.equal(reactionImage(":blobcat@other.test:", remote, local), "https://other.test/e/blobcat", "same name, other server's image");
  assert.equal(reactionImage(":bad@other.test:", remote, local), null);
  assert.equal(reactionImage(":gone@.:", remote, local), null);
  assert.equal(reactionImage("👍", remote, local), null);
});

test("which chips this account can use", async () => {
  const unicode = await readUnicodeList();
  const local = new Map([["blobcat", "https://m.test/e/blobcat"]]);
  assert.ok(isSupportedUnicode("👍", unicode));
  assert.ok(isSupportedUnicode("❤", unicode), "the text-style heart is found as the coloured one");
  assert.equal(canToggle(":blobcat@.:", local, unicode), true);
  assert.equal(canToggle(":gone@.:", local, unicode), false, "removed from the server");
  assert.equal(canToggle(":blobcat@other.test:", local, unicode), false, "another server's emoji");
  assert.equal(canToggle("not an emoji", local, unicode), false);
});

test("MkReactionsViewer order: shown chips stay put, then by count, own reaction always", () => {
  const first = chipOrder([], {"👍": 1, "🎉": 3, ":a@.:": 1}, null);
  assert.deepEqual(first.chips.map(([r]) => r), ["🎉", "👍", ":a@.:"], "equal counts in jsonb order: shorter key first");
  const next = chipOrder(first.chips.map(([r]) => r), {"👍": 5, "🎉": 3, "🙏": 9}, null);
  assert.deepEqual(next.chips, [["🎉", 3], ["👍", 5], ["🙏", 9]], "a gone chip drops, the others keep their places");
  const capped = chipOrder([], {"a": 5, "b": 4, "c": 1}, "c", 2);
  assert.deepEqual(capped, {chips: [["a", 5], ["b", 4], ["c", 1]], more: true});
});

test("this account's own reaction, added and taken off", () => {
  const note = {reactions: {"👍": 1}, reactionEmojis: {}, reactionCount: 1, myReaction: null};
  const added = withReaction(note, ":blobcat:");
  assert.deepEqual(added, {reactions: {"👍": 1, ":blobcat@.:": 1}, reactionEmojis: {}, reactionCount: 2, myReaction: ":blobcat@.:"});
  assert.deepEqual(withoutReaction(added, ":blobcat@.:"), {...note, reactions: {"👍": 1}});
});

test("checkReactionPermissions for the picker", () => {
  const plain = {name: "a", localOnly: false, isSensitive: false, roleIdsThatCanBeUsedThisEmojiAsReaction: []};
  const localNote = {user: {host: null}, renote: null, reactionAcceptance: null} as never;
  const remoteNote = {user: {host: "other.test"}, renote: null, reactionAcceptance: null} as never;
  assert.equal(canPick(plain, remoteNote, []), true);
  assert.equal(canPick({...plain, localOnly: true}, remoteNote, []), false);
  assert.equal(canPick({...plain, localOnly: true}, {user: {host: null}, renote: {user: {host: "other.test"}}, reactionAcceptance: null} as never, []), false,
    "a local renote of a remote note");
  assert.equal(canPick({...plain, isSensitive: true}, {...(localNote as object), reactionAcceptance: "nonSensitiveOnly"} as never, []), false);
  assert.equal(canPick({...plain, roleIdsThatCanBeUsedThisEmojiAsReaction: ["r1"]}, localNote, ["r2"]), false);
  assert.equal(canPick({...plain, roleIdsThatCanBeUsedThisEmojiAsReaction: ["r1"]}, localNote, ["r1"]), true);
});

test("a copy on screen replays only what came after it was shown, on its own connection", () => {
  const note = {id: "n1", reactions: {"👍": 1}, reactionEmojis: {}, reactionCount: 1, myReaction: null};
  const events = [
    {seq: 1, connectionId: 7, noteId: "n1", kind: "reacted" as const, reaction: "🎉"},
    {seq: 2, connectionId: 7, noteId: "n1", kind: "unreacted" as const, reaction: "🎉"},
    {seq: 3, connectionId: 7, noteId: "n1", kind: "reacted" as const, reaction: "👍"},
    {seq: 4, connectionId: 8, noteId: "n1", kind: "reacted" as const, reaction: "🙏"},
    {seq: 5, connectionId: 7, noteId: "n2", kind: "reacted" as const, reaction: "🙏"},
  ];
  assert.deepEqual(replayed(note, events, 0, 7), {...note, reactions: {"👍": 2}, reactionCount: 2, myReaction: "👍"});
  assert.deepEqual(replayed(note, events, 3, 7), note, "fetched after them, it has them already");
});

test("a reading after writing replaces the reactions with what the server stored", () => {
  const note = {id: "n1", reactions: {}, reactionEmojis: {}, reactionCount: 0, myReaction: null};
  const stored = {reactions: {"❤": 1}, reactionEmojis: {}, reactionCount: 1, myReaction: "❤"};
  const events = [
    {seq: 1, connectionId: 7, noteId: "n1", kind: "reacted" as const, reaction: ":blobcat:"},
    {seq: 2, connectionId: 7, noteId: "n1", kind: "read" as const, state: stored},
  ];
  assert.deepEqual(replayed(note, events, 0, 7), {id: "n1", ...stored}, "the heart, not the custom emoji sent");
});

test("a custom chip follows the picker's rules; Unicode ones only need to be known", async () => {
  const unicode = await readUnicodeList();
  const emojis = [{name: "blobcat", localOnly: false, isSensitive: true, roleIdsThatCanBeUsedThisEmojiAsReaction: []}];
  const open = {user: {host: null}, renote: null, reactionAcceptance: null} as never;
  const safe = {user: {host: null}, renote: null, reactionAcceptance: "nonSensitiveOnly"} as never;
  assert.equal(canUseChip(":blobcat@.:", emojis, open, [], unicode), true);
  assert.equal(canUseChip(":blobcat@.:", emojis, safe, [], unicode), false, "a sensitive emoji on a note taking non-sensitive ones");
  assert.equal(canUseChip(":gone@.:", emojis, open, [], unicode), false);
  assert.equal(canUseChip("👍", emojis, safe, [], unicode), true);
  assert.equal(canUseChip(":blobcat@other.test:", emojis, open, [], unicode), false);
});
