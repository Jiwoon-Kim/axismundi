// Activities ledger, WordPress route (docs/BRIEF-WP-ACTIVITIES.md). Angular-free so `node --test` checks it.
// The CMS view of ActivityPub collections: which rows show depends on the session (manage_options, the Actors it can
// act as, else what public outboxes already publish). Each row is named three ways, as every ledger here: `uuid`
// (this site's row), `id` (the Activity IRI) and `origin` (whose id). How it arrived is not origin: a row can sit in
// an outbox and an inbox at once (local delivery, self-addressing) and is still one row.

/** The Actor as the ledger knows it: `uuid` and the rest only when the Actors ledger has the row. */
export interface ActivityActor {
  uuid?: string;
  id: string;
  origin?: "local" | "remote";
  name?: string | null;
  handle?: string | null;
  icon?: string | null;
}

export interface ActivityCollection {actor: string; kind: "inbox" | "outbox"; received_via?: string}

/** ax_activities_list / ax_activity_get: the server's item, passed through. Edit-only fields are absent in view. */
export interface WpActivity {
  uuid: string;
  id: string;
  origin: "local" | "remote";
  type: string;
  /** active · undone */
  status: string;
  public: boolean;
  actor: ActivityActor;
  object?: string | null;
  object_type?: string | null;
  target?: string | null;
  instrument?: string | null;
  reaction?: string | null;
  published?: string | null;
  received?: string | null;
  link?: string | null;
  /** List: only the filtered Actor's (at most two). Detail (edit): the first twenty. */
  collections?: ActivityCollection[];
  /** How many outboxes and inboxes this session may see the row in: the whole count, however many are listed. */
  collection_counts?: {outbox: number; inbox: number};
  /** bto and bcc come only when this session may act as the Activity's actor (its own hidden recipients). */
  audience?: {to?: string[]; cc?: string[]; bto?: string[]; bcc?: string[]; audience?: string[]};
  payload?: unknown;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface ActivityPage {items: WpActivity[]; total: number; totalPages: number; page: number; perPage: number; edit: boolean}
export interface ActivityDetail {activity: WpActivity; edit: boolean}

/** The type chips: what the ledger holds most (wp-env: Create, Delete, Like, Undo), then the social ones. */
export const ACTIVITY_TYPES = ["Create", "Update", "Delete", "Like", "Announce", "Follow", "Accept", "Reject", "Undo",
  "Block", "Add", "Remove"] as const;
export const ACTIVITY_STATUSES = ["active", "undone", "any"] as const;
export type ActivityOrigin = "" | "local" | "remote";
export type ActivityCollectionKind = "" | "inbox" | "outbox";

export interface ActivitiesView {
  /** An Actor's ledger uuid; with `collection`, one collection of that Actor. */
  actor: string;
  collection: ActivityCollectionKind;
  origin: ActivityOrigin;
  types: string[];
  /** "" = the server's default (active). */
  status: string;
  page: number;
  perPage: number;
}
/** The server takes at most this many types in one request (cms-ledger.php); the URL and the chips keep to it. */
export const MAX_TYPES = 10;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/** The screen's state from the URL: actor, collection, origin, type (comma), status, page. Defaults are left out. */
export function readActivitiesView(get: (key: string) => string | null, perPage = 25): ActivitiesView {
  const actor = (get("actor") ?? "").toLowerCase();
  const validActor = UUID.test(actor);
  const collection = get("collection");
  const origin = get("origin");
  const status = get("status") ?? "";
  const types = (get("type") ?? "").split(",");
  const page = Number(get("page"));
  return {
    actor: validActor ? actor : "",
    // A collection belongs to an Actor: without one it is not asked.
    collection: validActor && (collection === "inbox" || collection === "outbox") ? collection : "",
    origin: origin === "local" || origin === "remote" ? origin : "",
    types: ACTIVITY_TYPES.filter(type => types.includes(type)).slice(0, MAX_TYPES),
    status: (ACTIVITY_STATUSES as readonly string[]).includes(status) && status !== "active" ? status : "",
    // No upper bound here: the server and core page as far as the ledger goes (25,000+ rows is page 1001+).
    page: Number.isSafeInteger(page) && page >= 1 ? page : 1,
    perPage,
  };
}

export function sameActivitiesView(a: ActivitiesView, b: ActivitiesView): boolean {
  return a.actor === b.actor && a.collection === b.collection && a.origin === b.origin && a.types.join() === b.types.join()
    && a.status === b.status && a.page === b.page && a.perPage === b.perPage;
}

export function activitiesViewParams(change: Partial<Omit<ActivitiesView, "perPage">>): Record<string, string | null> {
  const params: Record<string, string | null> = {};
  if (change.actor !== undefined) {
    params["actor"] = change.actor || null;
    // Another Actor (or none) drops the collection unless one is given with it.
    if (change.collection === undefined) params["collection"] = null;
  }
  if (change.collection !== undefined) params["collection"] = change.collection || null;
  if (change.origin !== undefined) params["origin"] = change.origin || null;
  if (change.types !== undefined) params["type"] = change.types.length ? ACTIVITY_TYPES.filter(type => change.types!.includes(type)).slice(0, MAX_TYPES).join(",") : null;
  if (change.status !== undefined) params["status"] = change.status && change.status !== "active" ? change.status : null;
  if (change.page !== undefined) params["page"] = change.page > 1 ? String(change.page) : null;
  return params;
}

export interface ActivityQuery {actor?: string; collection?: "inbox" | "outbox"; origin?: "local" | "remote"; types?: string[]; status?: string}

/** The ax_activities_list arguments; origin and actor/collection are independent filters, sent as chosen. */
export function activitiesRequest(view: ActivitiesView, fresh = false):
  {page: number; perPage: number; query: ActivityQuery; fresh: boolean} {
  const query: ActivityQuery = {};
  if (view.actor) query.actor = view.actor;
  if (view.actor && view.collection) query.collection = view.collection;
  if (view.origin) query.origin = view.origin;
  if (view.types.length) query.types = [...view.types];
  if (view.status) query.status = view.status;
  return {page: view.page, perPage: view.perPage, query, fresh};
}

const VERBS: Record<string, string> = {
  Create: "created", Update: "updated", Delete: "deleted", Like: "liked", Announce: "shared", Follow: "followed",
  Accept: "accepted", Reject: "rejected", Undo: "undid", Block: "blocked", Add: "added", Remove: "removed",
  EmojiReact: "reacted to", Question: "asked", Move: "moved", Flag: "reported",
};
/** The sentence's verb: "liked", "created"; an unknown type is shown as its name. */
export function activityVerb(type: string): string {
  return VERBS[type] ?? type;
}

/** The Actor's name: its ledger name, else @handle, else the IRI's host and path. */
export function activityActorName(actor: ActivityActor): string {
  const name = actor.name?.trim();
  if (name) return name;
  const handle = actor.handle?.trim();
  if (handle) return `@${handle.replace(/^@/, "")}`;
  const url = URL.parse(actor.id);
  return url ? `${url.host}${url.pathname === "/" ? "" : url.pathname}` : actor.id;
}

/** The object, short: "Note · social.example/…/2", or the type alone, or the IRI's host and path, or null. */
export function objectLabel(activity: Pick<WpActivity, "object" | "object_type">): string | null {
  const url = activity.object ? URL.parse(activity.object) : null;
  const where = url ? `${url.host}${shortPath(url.pathname)}` : activity.object ?? null;
  if (activity.object_type && where) return `${activity.object_type} · ${where}`;
  return activity.object_type ?? where;
}
function shortPath(path: string): string {
  const parts = path.split("/").filter(Boolean);
  return parts.length <= 2 ? (parts.length ? `/${parts.join("/")}` : "") : `/…/${parts.at(-1)}`;
}

/** When it happened for the reader: published, else when it was received, else when the row was written. */
export function activityTime(activity: Pick<WpActivity, "published" | "received" | "created_at">): string | null {
  return activity.published ?? activity.received ?? activity.created_at ?? null;
}

/** A status chip on a row: only for what is not plainly active. */
export function statusLabel(status: string | undefined): string | null {
  return !status || status === "active" ? null : status === "undone" ? "Undone" : status;
}

/**
 * Where a row sits for this session, as a summary that stays short at any scale (edit only; view carries no
 * collections). One remote Create through a shared inbox sits in every local follower's inbox, so a row may be in
 * thousands: the list never names them. With an Actor in focus, only that Actor's collections; otherwise "Outbox" when
 * a local Actor sent it and "Inbox" or "N inboxes" for where it arrived.
 */
export function collectionSummary(activity: Pick<WpActivity, "collections" | "collection_counts">, focus = ""): string[] {
  const outboxes = new Set<string>(), inboxes = new Set<string>();
  for (const entry of activity.collections ?? []) {
    if (focus && entry.actor !== focus) continue;
    (entry.kind === "inbox" ? inboxes : outboxes).add(entry.actor);
  }
  // Without a focus the server's counts are the whole truth; the listed collections may be a slice or absent.
  const counts = !focus && activity.collection_counts ? activity.collection_counts : {outbox: outboxes.size, inbox: inboxes.size};
  const labels: string[] = [];
  if (counts.outbox) labels.push(counts.outbox === 1 ? "Outbox" : `${counts.outbox} outboxes`);
  if (counts.inbox) labels.push(counts.inbox === 1 ? "Inbox" : `${counts.inbox} inboxes`);
  return labels;
}

