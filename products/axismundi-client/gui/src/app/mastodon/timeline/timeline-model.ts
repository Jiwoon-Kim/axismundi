import type { MastodonEmoji } from "./mastodon-content-model";
/**
 * The Mastodon REST reading model as `mastodon_home` / `mastodon_thread` / `mastodon_reading` return it (core
 * `mastodon_timeline`). Mastodon's own entities and hiding rules, not ActivityStreams: `spoiler_text` folds the text,
 * `sensitive` hides the media, and the account's `reading:expand:*` preferences decide what starts open.
 */

export type MastodonAuthor = {
  id: string;
  acct: string;
  username: string;
  displayName: string;
  avatar: string | null;
  url: string | null;
  bot: boolean;
  followersCount: number;
  /** What the follow button reads: a locked account is asked, a suspended one cannot be followed, a moved one no more. */
  locked: boolean;
  suspended: boolean;
  moved: boolean;
  /** The custom emoji in `displayName`. */
  emojis: MastodonEmoji[];
};

export type MastodonMedia = {
  id: string;
  kind: "image" | "gifv" | "video" | "audio" | "unknown" | string;
  /** The connected server's copy (or its media proxy): what opens. */
  url: string | null;
  /** The connected server's small copy: what the feed shows. */
  previewUrl: string | null;
  /** The origin's address; never loaded by default. */
  remoteUrl: string | null;
  description: string | null;
  width: number | null;
  height: number | null;
  /** A blurred stand-in for the image, before it arrives and while it stays hidden. */
  blurhash: string | null;
  /** `meta.focus`: the point to keep in view when cropped, -1..1 each way, y pointing up. */
  focus: {x: number; y: number} | null;
  /** Seconds, for audio and video (`meta.original.duration`). */
  duration: number | null;
  /** An audio player's colours, as the server picked them from its cover (`meta.colors`). */
  colors: {background: string | null; foreground: string | null; accent: string | null} | null;
};

/** `object-position` for a cropped image, from Mastodon's focus (web: `x/2+0.5`, `-y/2+0.5`); centre without one. */
export function focusPosition(media: Pick<MastodonMedia, "focus">): string {
  if (!media.focus) return "50% 50%";
  const percent = (value: number) => `${Math.round((value / 2 + 0.5) * 1000) / 10}%`;
  return `${percent(media.focus.x)} ${percent(-media.focus.y)}`;
}

export type MastodonMention = {id: string; acct: string; url: string};

export type MastodonProfile = {
  id: string;
  acct: string;
  username: string;
  displayName: string;
  /** HTML; shown through the sanitizing body. */
  note: string;
  url: string | null;
  avatar: string | null;
  header: string | null;
  locked: boolean;
  bot: boolean;
  group: boolean;
  createdAt: string | null;
  statusesCount: number;
  followersCount: number;
  followingCount: number;
  fields: {name: string; value: string; verifiedAt: string | null}[];
  /** The custom emoji in the display name, the bio and the fields. */
  emojis: MastodonEmoji[];
  moved: MastodonAuthor | null;
  suspended: boolean;
  limited: boolean;
  hideCollections: boolean;
  lastStatusAt: string | null;
};

export type ProfileTab = "activity" | "media";
/** Activity's two switches (Mastodon web's "Show replies", "Show boosts"); the server applies them. */
export type ProfileFilter = {replies: boolean; boosts: boolean};
/** One list a profile keeps: a combination of Activity's switches, or Media. Its posts and cursor belong to it alone. */
export type ProfileListKey = "all" | "posts-and-replies" | "posts-and-boosts" | "posts" | "media";

/** The combination's key and name, as the WordPress feed filters and Mastodon web name the four. */
export function filterKey(filter: ProfileFilter): Exclude<ProfileListKey, "media"> {
  return filter.replies ? (filter.boosts ? "all" : "posts-and-replies") : (filter.boosts ? "posts-and-boosts" : "posts");
}

export const FILTER_LABEL: Record<Exclude<ProfileListKey, "media">, string> = {
  "all": "All activity",
  "posts-and-replies": "Posts and replies",
  "posts-and-boosts": "Posts and boosts",
  "posts": "Posts",
};

/** Mastodon web's default (useAccountContext: boosts on, replies off): a profile opens on what the person posted and
 *  chose to share, not on fragments of other people's threads. Kept per device, for every profile. */
export const DEFAULT_FILTER: ProfileFilter = {replies: false, boosts: true};
export type MastodonProfilePage = {pinned: MastodonStatus[]; pinnedError: string | null; items: MastodonStatus[]; next: string | null};

export type MastodonCard = {url: string; title: string; description: string; providerName: string; image: string | null;
  blurhash: string | null};
export type MastodonPoll = {
  options: {title: string; votesCount: number | null}[];
  expired: boolean;
  expiresAt: string | null;
  votesCount: number;
  multiple: boolean;
  emojis: MastodonEmoji[];
};

/** A matched filter (`FilterResult`), its filter without the keywords. */
export type MastodonFilterResult = {
  filter: {id: string; title: string; context: string[]; expiresAt: string | null; filterAction: string};
  keywordMatches: string[];
  statusMatches: string[];
};

/** A status's quote: REST's `quote.state`, and the quoted post when the server gives it (quote-model.ts). */
export type MastodonStatusQuote = {state: string; status: MastodonStatus | null};

export type MastodonStatus = {
  id: string;
  createdAt: string;
  editedAt: string | null;
  url: string | null;
  uri: string;
  account: MastodonAuthor;
  content: string;
  spoilerText: string;
  sensitive: boolean;
  visibility: "public" | "unlisted" | "private" | "direct" | string;
  language: string | null;
  inReplyToId: string | null;
  inReplyToAccountId: string | null;
  repliesCount: number;
  reblogsCount: number;
  favouritesCount: number;
  quotesCount: number;
  favourited: boolean;
  reblogged: boolean;
  bookmarked: boolean;
  media: MastodonMedia[];
  mentions: MastodonMention[];
  /** The hashtags the server recorded for the status, in its spelling. */
  tags: MastodonTag[];
  /** The custom emoji in `content` and `spoilerText`. */
  emojis: MastodonEmoji[];
  card: MastodonCard | null;
  poll: MastodonPoll | null;
  quote: MastodonStatusQuote | null;
  reblog: MastodonStatus | null;
  /** The signed-in account's filters this status matches; the server only reports them (filter-model.ts). */
  filtered: MastodonFilterResult[];
};

export type MastodonPage<T> = {items: T[]; next: string | null};
/** A home timeline page; `partial` is a 206: the server is still building the feed. */
export type MastodonHomePage = MastodonPage<MastodonStatus> & {partial: boolean};
export type MastodonThread = {status: MastodonStatus; context: {ancestors: MastodonStatus[]; descendants: MastodonStatus[]}};
export type MastodonReading = {expandMedia: "default" | "show_all" | "hide_all" | string; expandSpoilers: boolean};

/** Mastodon's own defaults when the preferences could not be read. */
export const DEFAULT_READING: MastodonReading = {expandMedia: "default", expandSpoilers: false};

/** What a row shows: the boosted status for a boost, else the row itself. */
export function shown(row: MastodonStatus): MastodonStatus {
  return row.reblog ?? row;
}

/** The text starts folded: it has a content warning and the account does not open them. */
export function textFolded(status: MastodonStatus, reading: MastodonReading): boolean {
  return status.spoilerText.trim() !== "" && !reading.expandSpoilers;
}

/**
 * What the media area draws: nothing while the text is folded behind a content warning (the warning covers the whole
 * post, attachments and card included), else hidden or shown by `sensitive` and the reader's choice.
 */
export function mediaState(status: MastodonStatus, folded: boolean, hidden: boolean): "none" | "hidden" | "shown" {
  if (folded || !status.media.length) return "none";
  return hidden ? "hidden" : "shown";
}

/**
 * The media gallery's shape, as Mastodon web sets it (media_gallery.jsx, status/attachments.tsx): one image, video or
 * GIFV at its own ratio (3:2 without a size), audio 16:9, and two to four media together 3:2, divided inside. The
 * sizes this client has are the small copy's (`meta.small`, which media_gallery.jsx reads for a single image too).
 */
export function galleryRatio(media: readonly Pick<MastodonMedia, "kind" | "width" | "height">[]): number {
  if (media.length !== 1) return 3 / 2;
  const [one] = media;
  if (one!.kind === "audio") return 16 / 9;
  return one!.width && one!.height ? one!.width / one!.height : 3 / 2;
}

/** The media start hidden: hide_all always, show_all never, otherwise when the status is sensitive. */
export function mediaHidden(status: MastodonStatus, reading: MastodonReading): boolean {
  if (!status.media.length) return false;
  if (reading.expandMedia === "hide_all") return true;
  if (reading.expandMedia === "show_all") return false;
  return status.sensitive;
}

/** The app's address for a profile. */
/** A hashtag of a status: the name `GET /api/v1/timelines/tag/:name` takes, and its page on the user's server. */
export type MastodonTag = {name: string; url: string};

export function profileLink(accountId: string): string[] {
  return ["/mastodon/accounts", accountId];
}

/** The display name, or the username when it is empty, as Mastodon web (`createAccountFromServerJSON`). */
export function authorName(author: {displayName: string; acct: string; username?: string}): string {
  return author.displayName.trim() || author.username || author.acct.split("@")[0]!;
}

/** `@user@domain`, with the connected server's domain added to a local account. */
export function handle(author: {acct: string}, domain: string): string {
  return author.acct.includes("@") || !domain ? `@${author.acct}` : `@${author.acct}@${domain}`;
}

/** "now", "5m", "3h", "2d", then a date: the feed's short time. */
export function shortTime(iso: string, now: number): string {
  const then = Date.parse(iso);
  if (Number.isNaN(then)) return "";
  const seconds = Math.max(0, Math.round((now - then) / 1000));
  if (seconds < 60) return "now";
  if (seconds < 3600) return `${Math.floor(seconds / 60)}m`;
  if (seconds < 86400) return `${Math.floor(seconds / 3600)}h`;
  if (seconds < 7 * 86400) return `${Math.floor(seconds / 86400)}d`;
  const date = new Date(then);
  const sameYear = date.getFullYear() === new Date(now).getFullYear();
  return date.toLocaleDateString(undefined, sameYear ? {month: "short", day: "numeric"} : {year: "numeric", month: "short", day: "numeric"});
}

export const VISIBILITY: Record<string, {icon: string; label: string}> = {
  public: {icon: "public", label: "Public"},
  unlisted: {icon: "lock_open", label: "Quiet public"},
  private: {icon: "lock", label: "Followers only"},
  direct: {icon: "alternate_email", label: "Private mention"},
};

/** "1 reply", "3 replies": Mastodon web's counted words (`status.replies_count` and the like). */
export function counted(count: number, one: string, other: string): string {
  return `${count} ${count === 1 ? one : other}`;
}

/** A poll option's share of the votes, in whole percent; null while the server hides counts. */
export function pollShare(poll: MastodonPoll, votes: number | null): number | null {
  if (votes === null) return null;
  return poll.votesCount ? Math.round((votes / poll.votesCount) * 100) : 0;
}

/** Mastodon ids are digit strings that grow with time: longer is newer, then by digits. */
export function compareIds(a: string, b: string): number {
  return a.length - b.length || (a < b ? -1 : a > b ? 1 : 0);
}

const TOP = Symbol("above the listed top");

/**
 * A page merged into the list. The page is complete for the ids it spans: from its last row up to `high` (exclusive;
 * null for a first page, which reaches the newest post). So every row it carries goes in, in id order, a row sent
 * again replaces its listed copy (an edit, a new warning, new counts), and each gap it covers closes, or shrinks to
 * below the page when the page ends inside it. A first page that does not reach the listed top opens a gap under
 * itself. A gap is the id of the row above it.
 */
function merged(current: MastodonStatus[], gaps: ReadonlySet<string>, page: MastodonStatus[], high: string | null):
  {items: MastodonStatus[]; gaps: Set<string>} {
  if (!current.length) return {items: page, gaps: new Set()};
  const byId = new Map(current.map(row => [row.id, row]));
  for (const row of page) byId.set(row.id, row);
  const items = [...byId.values()].sort((a, b) => compareIds(b.id, a.id));
  const low = page.length ? page[page.length - 1].id : null; // null: the page reached the end of the timeline
  const below = (id: string): string | null => current[current.findIndex(row => row.id === id) + 1]?.id ?? null;
  const next = new Set<string>();
  const candidates: (string | typeof TOP)[] = [...gaps];
  if (high === null) candidates.push(TOP);
  for (const gap of candidates) {
    const top = gap === TOP ? null : gap; // null: above every listed row
    const floor = gap === TOP ? current[0].id : below(gap);
    // The page starts below this gap's top: it says nothing about it.
    if (top !== null && high !== null && compareIds(high, top) < 0) { next.add(top); continue; }
    // The page ends above the gap: nothing of it is covered.
    if (top !== null && low !== null && compareIds(low, top) >= 0) { next.add(top); continue; }
    // The page reaches the row under the gap: closed.
    if (low === null || (floor !== null && compareIds(low, floor) <= 0)) continue;
    next.add(low);
  }
  return {items, gaps: next};
}

/**
 * Whether a post just published goes on top of Home (Mastodon web's insertIfOnline): not a private message, into a
 * timeline loaded and complete, once.
 */
export function homeTakes(status: Pick<MastodonStatus, "id" | "visibility">, items: readonly Pick<MastodonStatus, "id">[],
  complete: boolean): boolean {
  return status.visibility !== "direct" && complete && items.length > 0 && !items.some(row => row.id === status.id);
}

/** A refreshed first page laid over the list already read; what is being read stays where it is (the page keeps it). */
export function laidOver(current: MastodonStatus[], fresh: MastodonStatus[], gaps: ReadonlySet<string> = new Set()):
  {items: MastodonStatus[]; gaps: Set<string>} {
  return merged(current, gaps, fresh, null);
}

/** The page under one gap (`max_id` = the gap's id) merged in. */
export function gapFilled(current: MastodonStatus[], gaps: ReadonlySet<string>, gap: string, page: MastodonStatus[]):
  {items: MastodonStatus[]; gaps: Set<string>} {
  return merged(current, gaps, page, gap);
}

/** The accounts a list already holds (authors, boosters), by id: what a reply line may name without another request. */
export function accountsIn(rows: readonly MastodonStatus[]): ReadonlyMap<string, MastodonAuthor> {
  const known = new Map<string, MastodonAuthor>();
  for (const row of rows) {
    known.set(row.account.id, row.account);
    if (row.reblog) known.set(row.reblog.account.id, row.reblog.account);
  }
  return known;
}

/**
 * Mastodon web's reply line (components/status/prepend.tsx), drawn only where the list asks for it (Home and profile
 * timelines pass `showThread`; notifications and threads do not): "Continuing a thread" for a reply to oneself,
 * "Replying to {name}" when the replied account is already known (linking to the replied post), "Replying to
 * thread" when it is not. Mastodon web looks the account up in what it has loaded and asks for nothing more.
 */
export type ReplyLine = {text: string; name: MastodonAuthor | null; link: string[] | null};

export function replyLine(status: MastodonStatus, known: ReadonlyMap<string, MastodonAuthor>): ReplyLine | null {
  if (!status.inReplyToId || !status.inReplyToAccountId) return null;
  const link = ["/mastodon/statuses", status.inReplyToId];
  // A reply to oneself: the replied account is the post's own, always at hand, so the line links.
  if (status.inReplyToAccountId === status.account.id) return {text: "Continuing a thread", name: null, link};
  const account = known.get(status.inReplyToAccountId) ?? null;
  return account ? {text: "Replying to ", name: account, link} : {text: "Replying to thread", name: null, link: null};
}
