// Local Objects, WordPress route (docs/BRIEF-WP-OBJECTS.md). Angular-free so `node --test` checks it.
// The local object ledger seen as a CMS sees it: rows exist whatever Activities carried them ("unpublished" is not a
// state). Who may read a row is decided by its addressing and attribution, for the WordPress user's Actors; the list
// never carries the document. The authority (the outbox Actor) is one; attributedTo is an unordered set holding it.

/** An Actor as the Actors ledger names it; only `id` when the ledger has no row. */
export interface ObjectActor {
  uuid?: string;
  id: string;
  name?: string | null;
  preferred_username?: string | null;
  icon?: string | null;
}

export interface ObjectMedia {url: string; media_type?: string | null; width?: number | null; height?: number | null; duration?: string | null}

/** public: Public in to/cc. followers: the authority's followers addressed, no Public. direct: named recipients or none. */
export type ObjectAudience = "public" | "followers" | "direct";

/** ax_local_objects_list / ax_local_object_get: the server's item, passed through. Edit-only fields are absent in view. */
export interface WpLocalObject {
  uuid: string;
  id: string;
  origin: "local";
  type: string;
  /** active · deleted */
  status: string;
  public: boolean;
  /** Who may Update or Delete it: the outbox Actor. */
  authority: ObjectActor;
  /** Every attributed Actor, the authority included; order means nothing. */
  attributed_to: ObjectActor[];
  audience: ObjectAudience;
  name?: string | null;
  summary?: string | null;
  excerpt?: string | null;
  media?: ObjectMedia | null;
  published?: string | null;
  link?: string | null;
  /** How many local Activities carry this object: a record, not a visibility. */
  activity_counts?: {create: number; update: number; delete: number};
  version?: number;
  created_at?: string | null;
  updated_at?: string | null;
  deleted_at?: string | null;
  /** Detail in edit only: the stored JSON as it is. */
  document?: unknown;
}

export interface LocalObjectPage {items: WpLocalObject[]; total: number; totalPages: number; page: number; perPage: number; edit: boolean}
export interface LocalObjectDetail {object: WpLocalObject; edit: boolean}

/** The type chips: what C2S makes (Note, then the media uploadMedia makes) and the rest of the vocabulary in use. */
export const LOCAL_OBJECT_TYPES = ["Note", "Article", "Image", "Video", "Audio", "Document", "Page", "Question", "Event"] as const;
export const LOCAL_OBJECT_STATUSES = ["active", "deleted", "any"] as const;
export const OBJECT_AUDIENCES: readonly ObjectAudience[] = ["public", "followers", "direct"];
/** The server takes at most this many types in one request. */
export const MAX_OBJECT_TYPES = 10;

export interface LocalObjectsView {
  /** An Actor URI: objects attributed to it (co-authored ones too). */
  attributedTo: string;
  types: string[];
  /** "" = the server's default (active). */
  status: string;
  /** "" = every audience this session may read. */
  audience: ObjectAudience | "";
  page: number;
  perPage: number;
}

export interface LocalObjectQuery {types?: string[]; attributedTo?: string; status?: string; audience?: ObjectAudience}

/** An http(s) URL as given, or "" — an Actor id, never a handle or a ledger uuid. */
export function actorUri(value: string | null): string {
  const url = value ? URL.parse(value) : null;
  return url && (url.protocol === "https:" || url.protocol === "http:") ? value! : "";
}

function page(value: string | null): number {
  const number = Number(value);
  // No upper bound: the server and core page as far as the ledger goes.
  return Number.isSafeInteger(number) && number >= 1 ? number : 1;
}

/** The screen's state from the URL: attributedTo, type (comma), status, audience, page. Defaults are left out. */
export function readLocalObjectsView(get: (key: string) => string | null, perPage = 25): LocalObjectsView {
  const types = (get("type") ?? "").split(",");
  const status = get("status") ?? "";
  const audience = get("audience") ?? "";
  return {
    attributedTo: actorUri(get("attributedTo")),
    types: LOCAL_OBJECT_TYPES.filter(type => types.includes(type)).slice(0, MAX_OBJECT_TYPES),
    status: (LOCAL_OBJECT_STATUSES as readonly string[]).includes(status) && status !== "active" ? status : "",
    audience: (OBJECT_AUDIENCES as readonly string[]).includes(audience) ? audience as ObjectAudience : "",
    page: page(get("page")),
    perPage,
  };
}

export function sameLocalObjectsView(a: LocalObjectsView, b: LocalObjectsView): boolean {
  return a.attributedTo === b.attributedTo && a.types.join() === b.types.join() && a.status === b.status
    && a.audience === b.audience && a.page === b.page && a.perPage === b.perPage;
}

export function localObjectsViewParams(change: Partial<Omit<LocalObjectsView, "perPage">>): Record<string, string | null> {
  const params: Record<string, string | null> = {};
  if (change.attributedTo !== undefined) params["attributedTo"] = actorUri(change.attributedTo) || null;
  if (change.types !== undefined) {
    const types = LOCAL_OBJECT_TYPES.filter(type => change.types!.includes(type)).slice(0, MAX_OBJECT_TYPES);
    params["type"] = types.length ? types.join(",") : null;
  }
  if (change.status !== undefined) params["status"] = change.status && change.status !== "active" ? change.status : null;
  if (change.audience !== undefined) params["audience"] = change.audience || null;
  if (change.page !== undefined) params["page"] = change.page > 1 ? String(change.page) : null;
  return params;
}

export function localObjectsRequest(view: LocalObjectsView, fresh = false):
  {page: number; perPage: number; query: LocalObjectQuery; fresh: boolean} {
  const query: LocalObjectQuery = {};
  if (view.attributedTo) query.attributedTo = view.attributedTo;
  if (view.types.length) query.types = [...view.types];
  if (view.status) query.status = view.status;
  if (view.audience) query.audience = view.audience;
  return {page: view.page, perPage: view.perPage, query, fresh};
}

/** An Actor's display name: name, @username, else the id's host and path. */
export function objectActorName(actor: ObjectActor): string {
  const name = actor.name?.trim();
  if (name) return name;
  const username = actor.preferred_username?.trim();
  if (username) return `@${username}`;
  const url = URL.parse(actor.id);
  return url ? `${url.host}${url.pathname === "/" ? "" : url.pathname}` : actor.id;
}

/** The row's title: its name, else its text, else its type and the id's last segment. */
export function objectTitle(item: Pick<WpLocalObject, "name" | "excerpt" | "type" | "id">): string {
  const name = item.name?.trim();
  if (name) return name;
  const excerpt = item.excerpt?.trim();
  if (excerpt) return excerpt;
  const tail = URL.parse(item.id)?.pathname.split("/").filter(Boolean).at(-1) ?? item.id;
  return `${item.type} · ${tail.length > 12 ? `${tail.slice(0, 8)}…` : tail}`;
}

/**
 * The other attributed Actors, by id: the set minus the authority. Null when the set breaks the ledger's invariant
 * (the authority must be in it): the screen shows that as an error rather than guessing who wrote it.
 */
export function coAuthors(item: Pick<WpLocalObject, "authority" | "attributed_to">): ObjectActor[] | null {
  if (!item.attributed_to.some(actor => actor.id === item.authority.id)) return null;
  const seen = new Set([item.authority.id]);
  return item.attributed_to.filter(actor => !seen.has(actor.id) && seen.add(actor.id));
}

const AUDIENCE: Record<ObjectAudience, {label: string; icon: string}> = {
  public: {label: "Public", icon: "public"},
  followers: {label: "Followers", icon: "group"},
  direct: {label: "Direct", icon: "alternate_email"},
};
export function audienceLabel(audience: ObjectAudience): string { return AUDIENCE[audience]?.label ?? audience; }
export function audienceIcon(audience: ObjectAudience): string { return AUDIENCE[audience]?.icon ?? "help"; }

/** A Material Symbol for the row: the media's kind when it has one, else the object type's. */
export function objectIcon(item: Pick<WpLocalObject, "type" | "media" | "status">): string {
  if (item.status === "deleted" || item.status === "tombstone" || item.type === "Tombstone") return "delete";
  const media = item.media?.media_type ?? "";
  if (media.startsWith("video/") || item.type === "Video") return "movie";
  if (media.startsWith("image/") || item.type === "Image") return "image";
  if (media.startsWith("audio/") || item.type === "Audio") return "graphic_eq";
  return ({Article: "article", Note: "notes", Question: "ballot", Event: "event", Page: "description", Document: "draft"} as
    Record<string, string>)[item.type] ?? "data_object";
}

/** A status chip only for what is not plainly active. */
export function objectStatusLabel(status: string | undefined): string | null {
  return !status || status === "active" ? null : status === "deleted" ? "Deleted" : status === "tombstone" ? "Tombstone" : status;
}
