// Remote Objects, WordPress route (docs/BRIEF-WP-OBJECTS.md §5). Angular-free so `node --test` checks it.
// The remote object cache as server operations data (manage_options only), on axismundi/activitypub/v1 — not an AP
// collection: these ids are other servers'. A cached object has one attributed Actor (the cache accepts single
// attribution only). Remote collections are never stored (the proxy relays them), so they are not listed here.

// Types only: erased at run time, so this model stays loadable by `node --test` without importing a sibling module.
import type { ObjectActor, ObjectMedia } from "./local-objects-model";

/** An http(s) URL as given, or "" (same rule as the local model's). */
function actorUri(value: string | null): string {
  const url = value ? URL.parse(value) : null;
  return url && (url.protocol === "https:" || url.protocol === "http:") ? value! : "";
}

export interface RemoteObjectCache {
  fetched_at?: string | null;
  last_success_at?: string | null;
  next_refresh_at?: string | null;
  expires_at?: string | null;
  last_accessed_at?: string | null;
  failure_count: number;
  last_error_code?: string | null;
  etag?: string | null;
  last_modified?: string | null;
}

/** ax_remote_objects_list / ax_remote_object_get: the server's item, passed through. */
export interface WpRemoteObject {
  uuid: string;
  id: string;
  origin: "remote";
  type: string;
  status: string;
  /** Null when the cached document names no Actor the cache could keep (a Tombstone, a malformed attribution). */
  attributed_to: ObjectActor | null;
  name?: string | null;
  summary?: string | null;
  excerpt?: string | null;
  media?: ObjectMedia | null;
  sensitive: boolean;
  published?: string | null;
  updated?: string | null;
  url?: string | null;
  host: string;
  /** Edit only. */
  cache?: RemoteObjectCache;
  in_reply_to?: string | null;
  created_at?: string | null;
  updated_at?: string | null;
  /** Detail in edit only: the cached payload as it is. */
  document?: unknown;
}

export interface RemoteObjectPage {items: WpRemoteObject[]; total: number; totalPages: number; page: number; perPage: number; edit: boolean}
export interface RemoteObjectDetail {object: WpRemoteObject; edit: boolean}

export const REMOTE_OBJECT_TYPES = ["Note", "Article", "Question", "Image", "Video", "Audio", "Page", "Event"] as const;
export type CacheState = "fresh" | "stale" | "failed";
export const CACHE_STATES: readonly CacheState[] = ["fresh", "stale", "failed"];
export const MAX_REMOTE_TYPES = 10;

export interface RemoteObjectsView {
  search: string;
  host: string;
  attributedTo: string;
  types: string[];
  state: CacheState | "";
  page: number;
  perPage: number;
}

export interface RemoteObjectQuery {types?: string[]; search?: string; host?: string; attributedTo?: string; state?: CacheState}

/** A bare host name (letters, digits, dots, hyphens, an optional port), lowercased; anything else is "". */
export function hostName(value: string | null): string {
  const host = (value ?? "").trim().toLowerCase();
  return /^[a-z0-9.-]+(:\d{1,5})?$/.test(host) && !host.startsWith(".") ? host : "";
}

export function readRemoteObjectsView(get: (key: string) => string | null, perPage = 25): RemoteObjectsView {
  const types = (get("type") ?? "").split(",");
  const state = get("state") ?? "";
  const page = Number(get("page"));
  return {
    search: (get("search") ?? "").trim().slice(0, 200),
    host: hostName(get("host")),
    attributedTo: actorUri(get("attributedTo")),
    types: REMOTE_OBJECT_TYPES.filter(type => types.includes(type)).slice(0, MAX_REMOTE_TYPES),
    state: (CACHE_STATES as readonly string[]).includes(state) ? state as CacheState : "",
    page: Number.isSafeInteger(page) && page >= 1 ? page : 1,
    perPage,
  };
}

export function sameRemoteObjectsView(a: RemoteObjectsView, b: RemoteObjectsView): boolean {
  return a.search === b.search && a.host === b.host && a.attributedTo === b.attributedTo && a.types.join() === b.types.join()
    && a.state === b.state && a.page === b.page && a.perPage === b.perPage;
}

export function remoteObjectsViewParams(change: Partial<Omit<RemoteObjectsView, "perPage">>): Record<string, string | null> {
  const params: Record<string, string | null> = {};
  if (change.search !== undefined) params["search"] = change.search.trim() || null;
  if (change.host !== undefined) params["host"] = hostName(change.host) || null;
  if (change.attributedTo !== undefined) params["attributedTo"] = actorUri(change.attributedTo) || null;
  if (change.types !== undefined) {
    const types = REMOTE_OBJECT_TYPES.filter(type => change.types!.includes(type)).slice(0, MAX_REMOTE_TYPES);
    params["type"] = types.length ? types.join(",") : null;
  }
  if (change.state !== undefined) params["state"] = change.state || null;
  if (change.page !== undefined) params["page"] = change.page > 1 ? String(change.page) : null;
  return params;
}

export function remoteObjectsRequest(view: RemoteObjectsView, fresh = false):
  {page: number; perPage: number; query: RemoteObjectQuery; fresh: boolean} {
  const query: RemoteObjectQuery = {};
  if (view.search) query.search = view.search;
  if (view.host) query.host = view.host;
  if (view.attributedTo) query.attributedTo = view.attributedTo;
  if (view.types.length) query.types = [...view.types];
  if (view.state) query.state = view.state;
  return {page: view.page, perPage: view.perPage, query, fresh};
}

/**
 * The cache entry's state, by the same rule the server's `state` filter uses (BRIEF §5): failed once a refresh has
 * failed, stale once the refresh time (or, without one, the expiry) has passed, fresh otherwise. Null without a cache
 * record (view context carries none).
 */
export function cacheState(cache: RemoteObjectCache | undefined, now: Date): CacheState | null {
  if (!cache) return null;
  if (cache.failure_count > 0) return "failed";
  const due = cache.next_refresh_at ?? cache.expires_at;
  const at = due ? Date.parse(due) : NaN;
  return Number.isFinite(at) && at <= now.getTime() ? "stale" : "fresh";
}

export function cacheStateLabel(state: CacheState): string {
  return state === "fresh" ? "Fresh" : state === "stale" ? "Stale" : "Failed";
}
