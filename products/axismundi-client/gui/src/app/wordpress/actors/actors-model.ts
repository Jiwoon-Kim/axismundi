// Actors ledger, WordPress route (docs/BRIEF-WP-ACTORS-DIRECTORY.md). Angular-free so `node --test` checks it.
// One ledger: local and remote Actors are rows of the same table; origin is a filter, never two screens. Each row is
// named three ways: `uuid` (the ledger row, this site's), `id` (the ActivityPub IRI) and `origin` (whose id it is).

/** ax_actors_list / ax_actor_get: the server's item, passed through. Edit-only fields are absent in view. */
export interface WpActor {
  uuid: string;
  id: string;
  origin: "local" | "remote";
  type: string;
  preferred_username?: string | null;
  name?: string | null;
  summary?: string | null;
  icon?: string | null;
  image?: string | null;
  url?: string | null;
  inbox?: string | null;
  handle?: string | null;
  followers_total?: number | null;
  following_total?: number | null;
  published?: string | null;
  /** This site's human page for the Actor (/@tester, /@user@host): local and remote alike. */
  link?: string | null;
  identity_id?: number;
  status?: string;
  created_at?: string | null;
  updated_at?: string | null;
  local_user_id?: number | null;
  personal_owner_user_id?: number | null;
  discoverable?: boolean | null;
  indexable?: boolean | null;
  manually_approves_followers?: boolean | null;
  fetch?: {fetched_at: string | null; last_success_at: string | null; next_refresh_at: string | null;
    failure_count: number; last_error_code: string | null} | null;
  instance?: {host: string; software_name: string | null; software_version: string | null} | null;
}

export interface ActorPage {items: WpActor[]; total: number; totalPages: number; page: number; perPage: number; edit: boolean}
export interface ActorDetail {actor: WpActor; edit: boolean}
export interface ActorImport {actor: WpActor; created: boolean}

export const ACTOR_TYPES = ["Person", "Group", "Organization", "Service", "Application"] as const;
export type ActorOrigin = "" | "local" | "remote";
/** Edit only. "" = the server's default (public and disabled). */
export const ACTOR_STATUSES = ["public", "disabled", "tombstone", "any"] as const;
export type ActorLayout = "list" | "grid";

export interface ActorsView {
  origin: ActorOrigin;
  types: string[];
  search: string;
  status: string;
  /** A registry collection's UUID: only its members, sorted by type then name by the server. "" = the whole ledger. */
  collection: string;
  page: number;
  perPage: number;
  layout: ActorLayout;
}
const MAX_PAGE = 1000;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

/** The screen's state from the URL: origin, type (comma list), search, status, collection, page, view=grid. Defaults are left out. */
export function readActorsView(get: (key: string) => string | null, perPage = 24): ActorsView {
  const origin = get("origin");
  const page = Number(get("page"));
  const status = get("status") ?? "";
  const types = (get("type") ?? "").split(",").filter(type => (ACTOR_TYPES as readonly string[]).includes(type));
  return {
    origin: origin === "local" || origin === "remote" ? origin : "",
    types: ACTOR_TYPES.filter(type => types.includes(type)),
    search: (get("search") ?? "").trim(),
    status: (ACTOR_STATUSES as readonly string[]).includes(status) ? status : "",
    collection: UUID.test(get("collection") ?? "") ? get("collection")! : "",
    page: Number.isInteger(page) && page >= 1 && page <= MAX_PAGE ? page : 1,
    perPage,
    layout: get("view") === "grid" ? "grid" : "list",
  };
}

export function sameActorsView(a: ActorsView, b: ActorsView): boolean {
  return a.origin === b.origin && a.types.join() === b.types.join() && a.search === b.search && a.status === b.status
    && a.collection === b.collection && a.page === b.page && a.perPage === b.perPage && a.layout === b.layout;
}

export function actorsViewParams(change: Partial<Omit<ActorsView, "perPage">>): Record<string, string | null> {
  const params: Record<string, string | null> = {};
  if (change.origin !== undefined) params["origin"] = change.origin || null;
  if (change.types !== undefined) params["type"] = change.types.length ? ACTOR_TYPES.filter(type => change.types!.includes(type)).join(",") : null;
  if (change.search !== undefined) params["search"] = change.search.trim() || null;
  if (change.status !== undefined) params["status"] = change.status || null;
  if (change.collection !== undefined) params["collection"] = change.collection || null;
  if (change.page !== undefined) params["page"] = change.page > 1 ? String(change.page) : null;
  if (change.layout !== undefined) params["view"] = change.layout === "grid" ? "grid" : null;
  return params;
}

export interface ActorQuery {search?: string; origin?: "local" | "remote"; types?: string[]; status?: string; collection?: string}

/**
 * The ax_actors_list arguments. A status is sent as chosen: it is an edit filter, and when WordPress refuses edit
 * the refusal is the answer (the core never drops it to make view work).
 */
export function actorsRequest(view: ActorsView, fresh = false): {page: number; perPage: number; query: ActorQuery; fresh: boolean} {
  const query: ActorQuery = {};
  if (view.search) query.search = view.search;
  if (view.origin) query.origin = view.origin;
  if (view.types.length) query.types = [...view.types];
  if (view.status) query.status = view.status;
  if (view.collection) query.collection = view.collection;
  return {page: view.page, perPage: view.perPage, query, fresh};
}

/** What to call the Actor: its name, else @preferredUsername, else the IRI's host and path. */
export function actorName(actor: Pick<WpActor, "name" | "preferred_username" | "id">): string {
  const name = actor.name?.trim();
  if (name) return name;
  const username = actor.preferred_username?.trim();
  if (username) return `@${username}`;
  const url = URL.parse(actor.id);
  return url ? `${url.host}${url.pathname === "/" ? "" : url.pathname}` : actor.id;
}

/** "@user@host" from the ledger's acct address; null when the Actor has none (it is then told apart by its id). */
export function actorHandle(actor: Pick<WpActor, "handle">): string | null {
  const handle = actor.handle?.trim();
  return handle ? `@${handle.replace(/^@/, "")}` : null;
}

/** An http(s) URL or null: icon, image and links are shown or opened only when they are web addresses. */
export function webUrl(value: string | null | undefined): string | null {
  const url = value ? URL.parse(value) : null;
  return url && (url.protocol === "https:" || url.protocol === "http:") ? url.href : null;
}

/** The ledger status as a chip on a row: nothing for plain public. */
export function statusLabel(status: string | undefined): string | null {
  switch (status) {
    case undefined: case "public": return null;
    case "disabled": return "Disabled";
    case "tombstone": return "Deleted";
    default: return status;
  }
}

/** Import Actor input: an acct (@user@host, user@host, acct:…) or an https URL, as wp-admin's Fetch Actor takes. */
export function importResource(text: string): string | null {
  const value = text.trim();
  if (!value || value.length > 2048) return null;
  if (/^https:\/\//i.test(value)) return webUrl(value);
  return /^(acct:)?@?[^@\s/]+@[^@\s/]+$/i.test(value) ? value : null;
}

/** The avatar's fallback symbol for an Actor type, in ContactAvatar's kinds (vCard KIND, as JSContact). */
export function actorKind(type: string): string {
  switch (type) {
    case "Person": return "individual";
    case "Group": return "group";
    case "Organization": return "org";
    case "Application": return "application";
    case "Service": return "device";
    default: return "individual";
  }
}

export interface ActorTypeGroup {type: string; items: WpActor[]}

/**
 * Consecutive rows of one type under one heading. A member query comes sorted by type, so each type is one run; a
 * type that crosses a page boundary heads the next page again. Not a sort: rows stay in server order.
 */
export function groupByType(items: readonly WpActor[]): ActorTypeGroup[] {
  const groups: ActorTypeGroup[] = [];
  for (const actor of items) {
    const last = groups.at(-1);
    if (last?.type === actor.type) last.items.push(actor);
    else groups.push({type: actor.type, items: [actor]});
  }
  return groups;
}
