// Misskey notes as the Tauri side serializes them (core/src/misskey_notes.rs), and what Misskey web
// (2026.12.1, packages/frontend) decides from them. Angular-free so `node --test` checks it against the
// fixture. Misskey's own rules and words; nothing here is shared with the Mastodon reader.

/** A picture worn over the avatar; the server leaves out (null here) what is zero or false. */
export interface MisskeyAvatarDecoration {
  id: string;
  url: string;
  /** In turns. */
  angle: number | null;
  flipH: boolean | null;
  /** Shares of the decoration's own size. */
  offsetX: number | null;
  offsetY: number | null;
}

export interface MisskeyUser {
  id: string;
  name: string | null;
  username: string;
  host: string | null;
  avatarUrl: string | null;
  avatarBlurhash: string | null;
  avatarDecorations: MisskeyAvatarDecoration[];
  onlineStatus: string | null;
  isBot: boolean;
  isCat: boolean;
  emojis: Record<string, string>;
}

export interface MisskeyFileProperties {
  width: number | null;
  height: number | null;
  orientation: number | null;
  avgColor: string | null;
}

/** A Drive file as a note carries it; the Drive screens read the same shape. */
export interface MisskeyDriveFile {
  id: string;
  createdAt: string;
  name: string;
  type: string;
  md5: string;
  size: number;
  isSensitive: boolean;
  blurhash: string | null;
  properties: MisskeyFileProperties;
  url: string;
  thumbnailUrl: string | null;
  comment: string | null;
  folderId: string | null;
  userId: string | null;
}

export interface MisskeyPoll {
  multiple: boolean;
  expiresAt: string | null;
  choices: {text: string; votes: number; isVoted: boolean}[];
}

export interface MisskeyNote {
  id: string;
  createdAt: string;
  userId: string;
  user: MisskeyUser;
  text: string | null;
  cw: string | null;
  visibility: "public" | "home" | "followers" | "specified" | string;
  localOnly: boolean;
  reactionAcceptance: string | null;
  repliesCount: number;
  renoteCount: number;
  reactionCount: number;
  reactions: Record<string, number>;
  reactionEmojis: Record<string, string>;
  emojis: Record<string, string>;
  myReaction: string | null;
  fileIds: string[];
  files: MisskeyDriveFile[];
  replyId: string | null;
  renoteId: string | null;
  reply: MisskeyNote | null;
  renote: MisskeyNote | null;
  poll: MisskeyPoll | null;
  isHidden: boolean;
  uri: string | null;
  url: string | null;
}

/** misskey-js `isPureRenote`: a renote that adds nothing of its own. */
export function isPureRenote(note: MisskeyNote): boolean {
  return note.renoteId != null && note.replyId == null && note.text == null && note.cw == null
    && note.fileIds.length === 0 && note.poll == null;
}

/** The note a row shows (MkNote's `appearNote`): the renoted one for a pure renote, else the note itself. */
export function appearNote(note: MisskeyNote): MisskeyNote {
  return isPureRenote(note) && note.renote ? note.renote : note;
}

/** MkUserName: the display name, or the username when none is set. */
export function userName(user: MisskeyUser): string {
  return user.name || user.username;
}

/** MkAcct: `@username`, with `@host` only for an account on another server. */
export function acct(user: MisskeyUser): string {
  return user.host ? `@${user.username}@${user.host}` : `@${user.username}`;
}

/** MkAvatar: how a decoration is turned, flipped and moved, as CSS properties; null where nothing is to be done. */
export function decorationStyle(decoration: MisskeyAvatarDecoration): {rotate: string | null; scale: string | null; translate: string | null} {
  const {angle, flipH, offsetX, offsetY} = decoration;
  return {
    rotate: angle ? `${angle * 360}deg` : null,
    scale: flipH ? "-1 1" : null,
    translate: offsetX || offsetY ? `${(offsetX ?? 0) * 100}% ${(offsetY ?? 0) * 100}%` : null,
  };
}

/**
 * MkUserOnlineIndicator's word for an account's last activity. `unknown` (the account hides it, or the server has no
 * activity of it) is a word of its own, not "Offline"; null only when the server sent no state this app knows.
 */
export function onlineLabel(user: MisskeyUser): string | null {
  switch (user.onlineStatus) {
    case "online": return "Online";
    case "active": return "Active";
    case "offline": return "Offline";
    case "unknown": return "Unknown";
    default: return null;
  }
}

/** MkTime's relative mode, with Misskey's English words (`_ago`). */
export function relativeTime(createdAt: string, now: number): string {
  const ago = (now - new Date(createdAt).getTime()) / 1000;
  if (Number.isNaN(ago)) return "None";
  if (ago < -1) return "Future";
  const steps: [number, string][] = [[31536000, "y"], [2592000, "mo"], [604800, "w"], [86400, "d"], [3600, "h"], [60, "m"]];
  for (const [seconds, unit] of steps) if (ago >= seconds) return `${Math.floor(ago / seconds)}${unit} ago`;
  return ago >= 10 ? `${Math.floor(ago)}s ago` : "Just now";
}

/** MkCwButton's label beside "Show content": what the warning hides. */
export function cwLabel(note: MisskeyNote): string {
  return [
    ...(note.text ? [`${note.text.length} characters`] : []),
    ...(note.renoteId ? ["Quote"] : []),
    ...(note.files.length ? [`${note.files.length} file(s)`] : []),
    ...(note.poll ? ["Poll"] : []),
  ].join(" / ");
}

/** The icon and word for a visibility other than public (MkNoteHeader). Material Symbols stand in for Tabler's. */
export function visibilityMark(note: MisskeyNote): {icon: string; label: string} | null {
  switch (note.visibility) {
    case "home": return {icon: "home", label: "Home"};
    case "followers": return {icon: "lock", label: "Followers"};
    case "specified": return {icon: "mail", label: "Direct"};
    default: return null;
  }
}

/** Misskey's FILE_TYPE_BROWSERSAFE (frontend-shared/js/const.ts). */
const BROWSER_SAFE = new Set([
  "image/png", "image/gif", "image/jpeg", "image/webp", "image/avif", "image/apng", "image/bmp", "image/tiff", "image/x-icon",
  "audio/opus", "video/ogg", "audio/ogg", "application/ogg",
  "video/quicktime", "video/mp4", "audio/mp4", "video/x-m4v", "audio/x-m4a", "video/3gpp", "video/3gpp2",
  "video/mpeg", "audio/mpeg", "video/webm", "audio/webm", "audio/aac", "audio/flac", "audio/wav", "audio/x-flac", "audio/vnd.wave",
]);

/** lightbox.ts `isPreviewable`: an image, video or sound a browser shows (SVG counts: its thumbnail is a PNG). */
export function isPreviewable(mime: string): boolean {
  if (mime === "image/svg+xml") return true;
  const stripped = mime.split(";")[0]!.trim();
  return /^(image|video|audio)/.test(stripped) && BROWSER_SAFE.has(stripped);
}

export type MediaKind = "image" | "video" | "audio";

/** MkMediaList: previewable files in the grid, in the note's order; the rest as banners above it. */
export function mediaOf(files: readonly MisskeyDriveFile[]): {grid: {file: MisskeyDriveFile; kind: MediaKind}[]; banners: MisskeyDriveFile[]} {
  const grid: {file: MisskeyDriveFile; kind: MediaKind}[] = [], banners: MisskeyDriveFile[] = [];
  for (const file of files) {
    if (!isPreviewable(file.type)) { banners.push(file); continue; }
    grid.push({file, kind: file.type.startsWith("video") ? "video" : file.type.startsWith("audio") ? "audio" : "image"});
  }
  return {grid, banners};
}

/** MkMediaList's grid class by how many it lays out: one, two, three, four, or more. */
export function gridClass(count: number): string {
  return count === 1 ? "n1" : count === 2 ? "n2" : count === 3 ? "n3" : count === 4 ? "n4" : "many";
}

/**
 * MkMediaImage/MkMediaVideo with Misskey web's defaults (`nsfw: 'respect'`, no data saver): a file marked sensitive
 * starts hidden, anything else shown.
 */
export function startsHidden(file: MisskeyDriveFile): boolean {
  return file.isSensitive;
}

/** `bytes()` as Misskey's media banner writes a size. */
export function bytes(size: number): string {
  if (size < 1024) return `${size} B`;
  const units = ["KB", "MB", "GB", "TB"];
  let value = size / 1024, unit = 0;
  while (value >= 1024 && unit < units.length - 1) { value /= 1024; unit++; }
  return `${value.toFixed(1)} ${units[unit]}`;
}

/** The notes a note in detail answers, top down: `notes/conversation` gives the nearest first (MkNoteDetailed reverses it). */
export function conversationOrder(conversation: readonly MisskeyNote[]): MisskeyNote[] {
  return [...conversation].reverse();
}

/** MkNoteDetailed shows "Show conversation" only when the note it answers answers another. */
export function hasConversation(note: MisskeyNote): boolean {
  return !!note.reply?.replyId;
}

/**
 * The note still above what is shown, or null at the thread's first note: the topmost shown one names it. One answer
 * of `notes/conversation` stops at ten notes without saying so, so its length tells nothing.
 */
export function earlierNote(conversation: readonly MisskeyNote[], reply: MisskeyNote | null | undefined): string | null {
  return (conversation[0] ?? reply)?.replyId ?? null;
}

/**
 * One page of `notes/children` or `notes/renotes`: `more` is the server's word that there are others below, not a guess
 * from a count, nor from what is left after sorting the notes.
 */
export type MisskeyNoteList = {notes: MisskeyNote[]; more: boolean};

/** MkNoteSub shows the replies of a reply down to this depth (the note in detail being depth 0). */
export const SUB_DEPTH = 5;

/** New notes from a refresh laid over the list read so far: those not held yet go on top, the rest stay as they are. */
export function laidOver(held: readonly MisskeyNote[], fresh: readonly MisskeyNote[]): {items: MisskeyNote[]; added: number; gap: boolean} {
  const have = new Set(held.map(note => note.id));
  const added = fresh.filter(note => !have.has(note.id));
  // The whole fresh page is new: notes between it and what was held were not loaded.
  const gap = held.length > 0 && added.length === fresh.length && fresh.length > 0;
  return {items: [...added, ...held], added: added.length, gap};
}

/**
 * frontend-shared `shouldCollapsed`: a long note in a timeline starts folded behind "Show more"; `urls` is how many
 * distinct URLs its MFM has (MisskeyMfm's `urlsOf`), four or more folding it too.
 */
export function shouldCollapse(note: MisskeyNote, urls = 0): boolean {
  if (note.cw != null) return false;
  const text = note.text;
  if (text != null && (["$[x2", "$[x3", "$[x4", "$[scale"].some(big => text.includes(big))
    || text.split("\n").length > 9 || text.length > 500)) return true;
  return urls >= 4 || note.files.length >= 5;
}

/** MkPoll: results show once voted or ended; until then "View results" shows them. */
export function pollState(poll: MisskeyPoll, now: number): {total: number; closed: boolean; voted: boolean} {
  return {
    total: poll.choices.reduce((sum, choice) => sum + choice.votes, 0),
    closed: poll.expiresAt != null && new Date(poll.expiresAt).getTime() <= now,
    voted: poll.choices.some(choice => choice.isVoted),
  };
}
