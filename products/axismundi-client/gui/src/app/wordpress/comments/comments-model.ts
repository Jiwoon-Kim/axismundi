// Comments, read-only (docs/BRIEF-WP-REST-USERS-COMMENTS.md). Angular-free so `node --test` checks the feed's cards,
// its filter and the thread under a post. These are WordPress comments (Post.comments): never ActivityPub replies,
// which are another relation; nothing here reads, merges or counts those.

/** wp_comments_list / wp_comment_get: WordPress's answer, passed through. `author` 0 is a guest. */
export interface WpComment {
  id: number;
  post?: number;
  parent?: number;
  author?: number;
  author_name?: string;
  author_url?: string;
  date?: string;
  date_gmt?: string;
  content?: {rendered?: string};
  link?: string;
  /** approved · hold · spam · trash (the response's words; the request says approve, not approved). */
  status?: string;
  type?: string;
  author_avatar_urls?: Record<string, string>;
  /** Edit context only (moderate_comments for a list, edit_comment for one): personal data, shown folded. */
  author_ip?: string;
  author_user_agent?: string;
  _embedded?: {up?: unknown[]};
}

export interface CommentPage {items: WpComment[]; total: number; totalPages: number; page: number; perPage: number}

/** wp_comments_totals: X-WP-Total per status, in the order asked. */
export interface StatusTotal {status: string; total: number}

/** The feed's filter: a status as the request names it, or "mine" (all statuses, written by users/me). "" = the default. */
export type CommentFilter = "" | "all" | "mine" | "hold" | "approve" | "spam" | "trash";
const FILTERS: readonly CommentFilter[] = ["all", "mine", "hold", "approve", "spam", "trash"];
/** The statuses counted for the chips; Mine is counted apart with the user's id. */
export const COUNTED_STATUSES = ["all", "hold", "approve", "spam", "trash"] as const;
const FILTER_NAMES: Record<Exclude<CommentFilter, "">, string> = {
  all: "All", mine: "Mine", hold: "Pending", approve: "Approved", spam: "Spam", trash: "Trash",
};

export interface CommentsView {filter: CommentFilter; search: string; page: number; perPage: number}
const MAX_PAGE = 1000;

/** The feed's state from the URL: `status`, `search` and `page` (defaults are left out). */
export function readCommentsView(get: (key: string) => string | null, perPage = 25): CommentsView {
  const status = (get("status") ?? "") as CommentFilter;
  const page = Number(get("page"));
  return {
    filter: FILTERS.includes(status) ? status : "",
    search: (get("search") ?? "").trim(),
    page: Number.isInteger(page) && page >= 1 && page <= MAX_PAGE ? page : 1,
    perPage,
  };
}

export function sameCommentsView(a: CommentsView, b: CommentsView): boolean {
  return a.filter === b.filter && a.search === b.search && a.page === b.page && a.perPage === b.perPage;
}

export function commentsViewParams(change: Partial<Pick<CommentsView, "filter" | "search" | "page">>):
  Record<string, string | null> {
  const params: Record<string, string | null> = {};
  if (change.filter !== undefined) params["status"] = change.filter || null;
  if (change.search !== undefined) params["search"] = change.search.trim() || null;
  if (change.page !== undefined) params["page"] = change.page > 1 ? String(change.page) : null;
  return params;
}

export interface CommentQuery {status?: string; search?: string; author?: number[]; post?: number; order?: "asc" | "desc"}

/**
 * The wp_comments_list arguments for a view. A status is sent as chosen; when WordPress refuses it for this account
 * that refusal is the answer, never retried without the status. Mine without a known user cannot be asked: null.
 */
export function commentsRequest(view: CommentsView, me: number | null):
  {page: number; perPage: number; query: CommentQuery} | null {
  const query: CommentQuery = {};
  if (view.filter === "mine") {
    if (me === null) return null;
    query.status = "all";
    query.author = [me];
  } else if (view.filter) query.status = view.filter;
  if (view.search) query.search = view.search;
  return {page: view.page, perPage: view.perPage, query};
}

/** The chips, in wp-admin's order: All, Mine, then each status; null counts (Mine before users/me) show no number. */
export function filterChips(totals: readonly StatusTotal[], mine: number | null):
  {filter: Exclude<CommentFilter, "">; label: string; total: number | null}[] {
  const count = (status: string) => totals.find(item => item.status === status)?.total ?? null;
  return (["all", "mine", "hold", "approve", "spam", "trash"] as const)
    .map(filter => ({filter, label: FILTER_NAMES[filter], total: filter === "mine" ? mine : count(filter)}));
}

export function filterName(filter: CommentFilter): string {
  return filter ? FILTER_NAMES[filter] : "Approved";
}

/** A status chip on a card: only for what is not plainly approved. */
export function statusLabel(status: string | undefined): string | null {
  switch (status) {
    case undefined: case "approved": return null;
    case "hold": return "Pending";
    case "spam": return "Spam";
    case "trash": return "Trash";
    default: return status;
  }
}

/** Who wrote it: the name WordPress gives, else "Anonymous". */
export function commentAuthor(comment: Pick<WpComment, "author_name">): string {
  return comment.author_name?.trim() || "Anonymous";
}

/**
 * A guest's short address mark beside the name, as Korean boards tell anonymous writers apart ("ㅇㅇ(118.235)"): the
 * first two parts of the IP, IPv4 octets or IPv6 groups. Only guests get it (a registered author is told apart by the
 * account), and only when WordPress sent `author_ip` (edit context, moderators); the full address stays folded.
 */
export function guestIpMark(comment: Pick<WpComment, "author" | "author_ip">): string | null {
  if (registeredAuthor(comment) !== null) return null;
  const ip = comment.author_ip?.trim() ?? "";
  const v4 = /^(\d{1,3})\.(\d{1,3})\.\d{1,3}\.\d{1,3}$/.exec(ip);
  if (v4) return `${v4[1]}.${v4[2]}`;
  if (/^[0-9a-f:]+$/i.test(ip) && ip.includes(":")) {
    const groups = ip.split(":").filter(Boolean);
    return groups.length >= 2 ? `${groups[0]}:${groups[1]}` : null;
  }
  return null;
}

/** A registered author's WordPress user id (for a Users link); null for a guest. */
export function registeredAuthor(comment: Pick<WpComment, "author">): number | null {
  return typeof comment.author === "number" && comment.author > 0 ? comment.author : null;
}

/** The post a comment answers, from `_embed=up`: its type, title and id; null fields when it could not be read. */
export function parentPost(comment: WpComment): {id: number | null; type: string | null; title: string | null} {
  const up = comment._embedded?.up?.[0] as {id?: unknown; type?: unknown; title?: {rendered?: unknown}; code?: unknown}
    | undefined;
  const readable = up && typeof up === "object" && up.code === undefined;
  const id = typeof comment.post === "number" && comment.post > 0 ? comment.post : null;
  return {
    id,
    type: readable && typeof up.type === "string" ? up.type : null,
    title: readable && typeof up.title?.rendered === "string" ? up.title.rendered : null,
  };
}

/** One entry of a post's thread, in reading order. */
export interface ThreadEntry {
  comment: WpComment;
  /** 0 for a top-level comment; capped at `maxDepth`. */
  depth: number;
  /** Set when the depth was capped: the reply says whom it answers instead of indenting further. */
  replyTo: string | null;
  /** A reply whose parent is not among the comments read (trash, not public, another page): kept at the top. */
  orphan: boolean;
}

/**
 * The thread under a post, from `parent`: each comment after its parent, replies oldest first, top level in the order
 * given (WordPress's, oldest first). Deeper than `maxDepth` stays at `maxDepth` and names the parent's author. A reply
 * whose parent is missing is not dropped: it goes to the top level, marked orphan. A cycle cannot hide comments.
 */
export function buildThread(comments: readonly WpComment[], maxDepth = 3): ThreadEntry[] {
  const byId = new Map(comments.map(comment => [comment.id, comment]));
  const children = new Map<number, WpComment[]>();
  const roots: WpComment[] = [];
  for (const comment of comments) {
    const parent = comment.parent ?? 0;
    if (parent > 0 && parent !== comment.id && byId.has(parent)) {
      const list = children.get(parent) ?? [];
      list.push(comment);
      children.set(parent, list);
    } else roots.push(comment);
  }
  const out: ThreadEntry[] = [];
  const placed = new Set<number>();
  const visit = (comment: WpComment, depth: number, parentAuthor: string | null) => {
    if (placed.has(comment.id)) return;
    placed.add(comment.id);
    const capped = depth > maxDepth;
    out.push({comment, depth: Math.min(depth, maxDepth), replyTo: capped ? parentAuthor : null,
      orphan: depth === 0 && (comment.parent ?? 0) > 0});
    for (const child of children.get(comment.id) ?? []) visit(child, depth + 1, commentAuthor(comment));
  };
  for (const root of roots) visit(root, 0, null);
  // Comments only reachable through a cycle (a parent chain that loops) still show, at the top.
  for (const comment of comments) if (!placed.has(comment.id)) visit({...comment}, 0, null);
  return out;
}
