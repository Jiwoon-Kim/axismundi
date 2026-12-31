import type { MastodonStatus } from "./timeline-model";

/**
 * Where a status is read, as Mastodon web's `contextType`: the column it sits in, or `detailed` for the status a thread
 * is about. A filter applies by the server-side context this maps to (utils/filters.ts toServerSideType).
 */
export type StatusContext = "home" | "notifications" | "public" | "thread" | "account" | "detailed" | "bookmarks"
  | "favourites" | "search";

/** The server-side context a filter lists (`CustomFilter::VALID_CONTEXTS`) for a place a status is read. */
export function serverContext(context: StatusContext): "home" | "notifications" | "public" | "thread" | "account" {
  switch (context) {
    case "detailed": return "thread";
    case "bookmarks": case "favourites": return "home";
    case "search": return "public";
    default: return context;
  }
}

/** Places that warn where a hiding filter would hide: the reader went to the status on purpose. */
const WARN_INSTEAD_OF_HIDE: ReadonlySet<StatusContext> = new Set(["detailed", "bookmarks", "favourites", "search"]);

export type FilterVerdict = {
  /** `hide` takes the status out of the list; `warn` folds it behind "Matches filter"; null leaves it. */
  action: "hide" | "warn" | null;
  /** Every matched filter's title, the blurring ones included, as the warning names them. */
  titles: string[];
  /** The blurring filters' titles: the media start hidden behind them. */
  media: string[];
};

const NONE: FilterVerdict = {action: null, titles: [], media: []};

/**
 * Mastodon web's selectStatusFilters (selectors/filters.ts): the results of a boost are the boosted status's, a filter
 * counts only in its contexts and until it expires, `hide` hides (or warns where the reader asked for the status),
 * `warn` warns, `blur` only hides the media.
 *
 * NON-STANDARD: 5.0.4's selector means to leave the reader's own posts alone but compares the author's `acct` with the
 * signed-in account's id, which never match, so its own posts are filtered too. This compares ids, as its older
 * makeGetStatus (selectors/index.js) did, on the author of the status shown.
 */
export function filterVerdict(row: MastodonStatus, context: StatusContext, meId: string | null, now: number): FilterVerdict {
  const shown = row.reblog ?? row;
  if (meId !== null && shown.account.id === meId) return NONE;
  const where = serverContext(context);
  // `?? []`: a status from a backend built before it read `filtered` has no field, and means no match.
  const results = ((row.reblog ? row.reblog.filtered : row.filtered) ?? []).filter(({filter}) =>
    filter.context.includes(where) && (filter.expiresAt === null || Date.parse(filter.expiresAt) > now));
  if (!results.length) return NONE;
  let action: FilterVerdict["action"] = null;
  for (const {filter} of results) {
    if (filter.filterAction === "hide" && !WARN_INSTEAD_OF_HIDE.has(context)) action = "hide";
    else if (filter.filterAction !== "blur") action ??= "warn";
  }
  return {
    action,
    titles: results.map(({filter}) => filter.title),
    media: results.filter(({filter}) => filter.filterAction === "blur").map(({filter}) => filter.title),
  };
}

/**
 * When the verdict next changes by itself: the earliest expiry, still to come, of a filter the status matches.
 * NON-STANDARD: Mastodon web reads the clock only when its store changes, so an expired filter keeps covering an open
 * post until something else re-renders it; a card here wakes at the expiry instead.
 */
export function nextExpiry(row: MastodonStatus, now: number): number | null {
  const times = ((row.reblog ? row.reblog.filtered : row.filtered) ?? [])
    .map(({filter}) => filter.expiresAt === null ? NaN : Date.parse(filter.expiresAt)).filter(time => time > now);
  return times.length ? Math.min(...times) : null;
}

/** Whether a list leaves the status out (Mastodon web's StatusList renders nothing for it). */
export function filterHides(row: MastodonStatus, context: StatusContext, meId: string | null, now = Date.now()): boolean {
  return filterVerdict(row, context, meId, now).action === "hide";
}

/** The warning's and a hidden quote's "“A and B”": Mastodon web joins them with intl.formatList. */
export function filterList(titles: readonly string[]): string {
  return new Intl.ListFormat("en", {type: "conjunction"}).format(titles);
}

/** The media spoiler's "“A, B”": Mastodon web's SpoilerButton joins them with a comma. */
export function filterTitles(titles: readonly string[]): string {
  return titles.join(", ");
}
