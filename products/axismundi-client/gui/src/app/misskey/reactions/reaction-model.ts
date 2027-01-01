// Misskey web 2026.12.1's reaction rules: frontend-shared/js/emoji-name.ts and emojilist.ts, MkReactionsViewer.vue,
// MkReactionsViewer.reaction.vue, use-note-capture.ts (onReacted, onUnreacted), check-reaction-permissions.ts.
// Angular-free for `node --test`.

import type { MisskeyNote } from "../notes/note-model.ts";

/** mfm-model's `httpUrl`, the same rule: http or https, with no credentials. Kept here so the models stay separate. */
function httpUrl(value: string): URL | null {
  const url = URL.parse(value);
  return url && ["http:", "https:"].includes(url.protocol) && !url.username && !url.password ? url : null;
}

/** What Misskey writes as the permission for adding and removing reactions. */
export const WRITE_REACTIONS = "write:reactions";

/** MkNote shows this many chips; the detailed note shows all. */
export const TIMELINE_CHIPS = 16;

/** A reaction's emoji name: `:name@.:` → `name`, `:name@host:` → `name@host`, a Unicode emoji as it is. */
export function reactionName(reaction: string): string {
  return reaction.replace(/:/g, "").replace(/@\./, "");
}

export function isCustomReaction(reaction: string): boolean {
  return reaction.startsWith(":");
}

/** One of this server's custom emoji: the key keeps the local mark, `:name@.:`. */
export function isLocalCustomReaction(reaction: string): boolean {
  return reaction.startsWith(":") && reaction.includes("@.");
}

/** How a note's `reactions` names what was sent: `:name:` gains the local mark; VS16 goes unless in a ZWJ sequence. */
export function normalizedReaction(reaction: string): string {
  const named = reaction.replace(/^:(\w+):$/, ":$1@.:");
  return named.includes("\u200d") ? named : named.replace(/\ufe0f/g, "");
}

/** emojilist's forceColorizeEmoji: VS16 after the first code point, unless one is there. */
function colorized(char: string): string {
  const chars = Array.from(char);
  if (chars.includes("\ufe0f")) return char;
  chars.splice(1, 0, "\ufe0f");
  return chars.join("");
}

/** emojilist's isSupportedEmoji, against the emoji in Misskey's list. */
export function isSupportedUnicode(char: string, list: ReadonlySet<string>): boolean {
  return list.has(colorized(char)) || list.has(char);
}

/** Misskey's emoji list (`@misskey-dev/emoji-data`, the version mfm-js pins), read when first needed. */
export async function readUnicodeList(): Promise<ReadonlySet<string>> {
  const list = await import("@misskey-dev/emoji-data/emojilist.json", {with: {type: "json"}});
  return new Set(list.default.map(([char]) => char));
}

/**
 * The image of a custom reaction: this server's by its list, another server's by the note's `reactionEmojis`
 * (MkReactionIcon). Null for a Unicode reaction, or an image that is not http or https.
 */
export function reactionImage(reaction: string, reactionEmojis: Record<string, string>, local: ReadonlyMap<string, string>): string | null {
  if (!isCustomReaction(reaction)) return null;
  const name = reactionName(reaction);
  const url = isLocalCustomReaction(reaction) ? local.get(name) : reactionEmojis[name];
  return url && httpUrl(url) ? url : null;
}

/**
 * The chip's canToggle: this account can react with it, so a click adds it (or changes or removes its own). Another
 * server's custom emoji cannot be used here; a local one must still be on the server; a Unicode one must be known.
 */
export function canToggle(reaction: string, local: ReadonlyMap<string, string>, unicode: ReadonlySet<string>): boolean {
  if (isLocalCustomReaction(reaction)) return local.has(reactionName(reaction));
  return !isCustomReaction(reaction) && isSupportedUnicode(reaction, unicode);
}

/**
 * A chip this account may click on this note: canToggle, and for one of this server's custom emoji the picker's
 * checkReactionPermissions too (Misskey leaves that check as a TODO on chips; without it a click the server turns
 * into a heart would look like the custom emoji counting up).
 */
export function canUseChip(reaction: string, emojis: readonly PickableEmoji[], note: Pick<MisskeyNote, "user" | "renote" | "reactionAcceptance">,
  myRoles: readonly string[], unicode: ReadonlySet<string>): boolean {
  if (!isLocalCustomReaction(reaction)) return canToggle(reaction, new Map(), unicode);
  const emoji = emojis.find(item => item.name === reactionName(reaction));
  return !!emoji && canPick(emoji, note, myRoles);
}

/**
 * Postgres `jsonb` keeps object keys shorter first, then by bytes; Misskey's `reactions` arrive in that order, and
 * equal counts keep it. The key order is not kept on the way here, so it is put back.
 */
function jsonbOrder(a: string, b: string): number {
  const x = new TextEncoder().encode(a), y = new TextEncoder().encode(b);
  if (x.length !== y.length) return x.length - y.length;
  for (let i = 0; i < x.length; i++) if (x[i] !== y[i]) return x[i] - y[i];
  return 0;
}

/**
 * MkReactionsViewer's list: the chips already shown keep their places while they last; the rest follow by count,
 * most first; at most `max`; the account's own reaction always shows. `more` when there are more than `max`.
 * NON-STANDARD: Misskey can sort the reactions this account can use first (showAvailableReactionsFirstInNote, off
 * by default); there is no such setting here.
 */
export function chipOrder(shown: readonly string[], reactions: Record<string, number>, myReaction: string | null,
  max = Infinity): {chips: [string, number][]; more: boolean} {
  const kept: [string, number][] = shown.filter(reaction => (reactions[reaction] ?? 0) !== 0).map(reaction => [reaction, reactions[reaction]]);
  const keptNames = new Set(kept.map(([reaction]) => reaction));
  const sorted = Object.entries(reactions).sort(([a], [b]) => jsonbOrder(a, b)).sort(([, a], [, b]) => b - a);
  let chips = [...kept, ...sorted.filter(([reaction], i) => i < max && !keptNames.has(reaction))].slice(0, max);
  if (myReaction && !chips.some(([reaction]) => reaction === myReaction) && reactions[myReaction]) {
    chips = [...chips, [myReaction, reactions[myReaction]]];
  }
  return {chips, more: Object.keys(reactions).length > max};
}

export type ReactionState = Pick<MisskeyNote, "reactions" | "reactionEmojis" | "reactionCount" | "myReaction">;

/** onReacted for this account's own reaction, once the server took it. */
export function withReaction(note: ReactionState, reaction: string): ReactionState {
  const name = normalizedReaction(reaction);
  return {
    ...note,
    reactions: {...note.reactions, [name]: (note.reactions[name] ?? 0) + 1},
    reactionCount: note.reactionCount + 1,
    myReaction: name,
  };
}

/** onUnreacted for this account's own reaction. */
export function withoutReaction(note: ReactionState, reaction: string): ReactionState {
  const name = normalizedReaction(reaction);
  const reactions = {...note.reactions, [name]: Math.max(0, (note.reactions[name] ?? 0) - 1)};
  if (reactions[name] === 0) delete reactions[name];
  return {...note, reactions, reactionCount: Math.max(0, note.reactionCount - 1), myReaction: null};
}

export type PickableEmoji = {name: string; localOnly: boolean; isSensitive: boolean; roleIdsThatCanBeUsedThisEmojiAsReaction: string[]};

/**
 * checkReactionPermissions for one of this server's custom emoji and the note the picker was opened on (the note as
 * listed, so a renote's own author counts too): local-only emoji only on this server's notes, sensitive ones not where
 * the note takes non-sensitive reactions only, role-limited ones only with one of those roles.
 */
export function canPick(emoji: PickableEmoji, note: Pick<MisskeyNote, "user" | "renote" | "reactionAcceptance">, myRoles: readonly string[]): boolean {
  const localNote = note.user.host == null && (note.renote?.user.host == null);
  const roles = emoji.roleIdsThatCanBeUsedThisEmojiAsReaction;
  return (!emoji.localOnly || localNote)
    && !(emoji.isSensitive && (note.reactionAcceptance === "nonSensitiveOnly" || note.reactionAcceptance === "nonSensitiveOnlyForLocalLikeOnlyForRemote"))
    && (roles.length === 0 || myRoles.some(role => roles.includes(role)));
}

/**
 * This account's reaction, taken by the server: added or taken off; or `read`, the note's reactions as the server
 * stored them, read back after writing (it may store another reaction than the one sent, such as a heart on a
 * note that takes likes only). `seq` orders them.
 */
export type ReactionEvent = {seq: number; connectionId: number; noteId: string} & (
  | {kind: "reacted" | "unreacted"; reaction: string}
  | {kind: "read"; state: ReactionState});

/**
 * use-note-capture for copies already on screen: each view of a note applies this account's reactions that came after
 * it was first shown (`since`); a copy fetched later already has them from the server. NON-STANDARD: Misskey web also
 * applies other accounts' reactions as they stream in; there is no streaming here, so they show on the next read.
 */
export function replayed<T extends ReactionState & {id: string}>(note: T, events: readonly ReactionEvent[], since: number, connectionId: number | null): T {
  let state: T = note;
  for (const event of events) {
    if (event.seq <= since || event.noteId !== note.id || event.connectionId !== connectionId) continue;
    const next = event.kind === "read" ? event.state
      : event.kind === "reacted" ? withReaction(state, event.reaction) : withoutReaction(state, event.reaction);
    state = {...state, reactions: next.reactions, reactionEmojis: next.reactionEmojis, reactionCount: next.reactionCount, myReaction: next.myReaction};
  }
  return state;
}
