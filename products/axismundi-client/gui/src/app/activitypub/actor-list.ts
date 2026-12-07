import type { Languages, MediaRef } from "./collection-resource";
import type { ObjectResult } from "./object-list";

/** Mirrors core `reader::ItemView`: a list projection, never the raw document. */
export type ItemView = {
  id: string | null; types: string[];
  name: string | null; nameLang: string | null; nameMap: Record<string, string> | null;
  summary: string | null; summaryLang: string | null; summaryMap: Record<string, string> | null;
  preferredUsername: string | null;
  content: string | null; contentLang: string | null; contentMediaType: string | null;
  languages: Languages;
  published: string | null; mediaRefs: MediaRef[];
  url: unknown;
  /** Activity fields: resolved Actor ids, and the object as reference, embedded view, list or unreadable. */
  actor: string[] | null; object: ActivityObject | null;
  attributedTo: string[] | null; inReplyTo: string[] | null; updated: string | null;
  /** A Tombstone's deleted time; absent from an older backend. */
  deleted?: string | null;
  /** Addressing as given. bto/bcc are present only when the server sent them to this reader. */
  to: string[]; cc: string[]; bto: string[]; bcc: string[]; audience: string[];
  tags: TagView[];
  /** `url` as links, in document order. */
  urls?: string[];
  /** Collections the Object points at; `totalItems` only when it embeds them (the server's claim). */
  replies?: CollectionRef | null; likes?: CollectionRef | null; shares?: CollectionRef | null;
  /** Standard AS2 type properties (Event, Question, Place, Video/Audio); absent from an older backend. */
  startTime?: string | null; endTime?: string | null; duration?: string | null;
  location?: LocationView[]; latitude?: number | null; longitude?: number | null;
  oneOf?: ChoiceView[]; anyOf?: ChoiceView[]; closed?: boolean; closedAt?: string | null;
};
export type LocationView = {id: string | null; types: string[]; name: string | null; latitude: number | null; longitude: number | null};
/** A Question choice; the count is its `replies.totalItems`, the server's claim. */
export type ChoiceView = {name: string | null; totalItems: number | null};
export type CollectionRef = {id: string | null; totalItems: number | null};
export type ActivityObject =
  | {form: "reference"; id: string}
  | {form: "embedded"; view: ItemView; identified: boolean}
  | {form: "list"; items: ActivityObject[]}
  | {form: "unreadable"};
/** One `tag` entry (Mention, Hashtag, Emoji, …); attachments are media refs, not tags. */
export type TagView = {types: string[]; name: string | null; href: string | null; id: string | null; icon: string | null};
export type MemberView =
  | {form: "reference"; id: string}
  | {form: "link"; href: string; name: string | null; mediaType: string | null}
  | {form: "embedded"; partial: boolean; view: ItemView};
export type CollectionPage = {
  id: string | null;
  /** By the document's own type: a Collection root, or one of its pages. */
  kind: "collection" | "page";
  members: MemberView[];
  first: string | null; next: string | null; prev: string | null; partOf: string | null;
  totalItems: number | null;
};
export type IdentityResult =
  | {state: "available"; id: string; host: string | null; view: ItemView}
  | {state: "unavailable"; id: string; status: number | null};

export type Presentation = "list" | "grid";

/**
 * Display profiles. The property set a profile declares is the collection request's
 * itemProperties; layouts only arrange the result. Kept as data so a user layout can replace it.
 */
export const ACTOR_PROFILES: Record<Presentation, readonly string[]> = {
  list: ["id", "type", "icon", "name", "nameMap", "preferredUsername"],
  grid: ["id", "type", "icon", "image", "name", "nameMap", "preferredUsername"],
};

/**
 * One row per collection member. In an Actor collection the member is the Actor (`key` = `id`); in an Activity
 * collection (likes, shares) it is the Activity, shown by its `actor`, so `key` is the Activity id and the same
 * Actor can appear on several rows. Identity is the id alone; labels never merge rows.
 */
export type ActorRow = {
  key: string;
  /** The Actor id; until an Activity is read, the Activity id. */
  id: string;
  host: string | null;
  view: ItemView | null;
  /** Why there is no view yet: waiting for R2, or R2 said it is unavailable. */
  state: "ready" | "pending" | "unavailable";
  status: number | null;
};

export function memberId(member: MemberView): string | null {
  switch (member.form) {
    case "reference": return member.id;
    case "link": return member.href;
    case "embedded": return member.view.id;
  }
}

export function hostOf(id: string): string | null {
  return URL.parse(id)?.host ?? null;
}

/** Appends a page's members in server order, skipping ids already shown. */
export function appendRows(rows: readonly ActorRow[], members: readonly MemberView[]): ActorRow[] {
  const seen = new Set(rows.map(row => row.id));
  const next = [...rows];
  for (const member of members) {
    const id = memberId(member);
    if (!id || seen.has(id)) continue;
    seen.add(id);
    const view = member.form === "embedded" ? member.view : null;
    next.push({key: id, id, host: hostOf(id), view, state: view ? "ready" : "pending", status: null});
  }
  return next;
}

export function applyIdentities(rows: readonly ActorRow[], results: readonly IdentityResult[]): ActorRow[] {
  const byId = new Map(results.map(result => [result.id, result]));
  return rows.map(row => {
    const result = row.state === "pending" ? byId.get(row.id) : undefined;
    if (!result) return row;
    return result.state === "available"
      ? {...row, host: result.host ?? row.host, view: result.view, state: "ready"}
      : {...row, state: "unavailable", status: result.status};
  });
}

export function pendingIds(rows: readonly ActorRow[], limit = 40): string[] {
  return [...new Set(rows.filter(row => row.state === "pending").map(row => row.id))].slice(0, limit);
}

/**
 * Activity collection members (likes, shares) as Actor rows, in server order, one per Activity. An embedded Activity
 * names its actor; a referenced one is read first (`activities`). The Activity's object is the card the collection
 * was opened from, so it is never shown or read again here.
 */
export function activityActorRows(members: readonly MemberView[], activities: ReadonlyMap<string, ObjectResult>,
  identities: ReadonlyMap<string, IdentityResult>): ActorRow[] {
  const seen = new Set<string>();
  const rows: ActorRow[] = [];
  for (const member of members) {
    const key = memberId(member);
    if (!key || seen.has(key)) continue;
    seen.add(key);
    const result = member.form === "embedded" ? null : activities.get(key);
    const activity = member.form === "embedded" ? member.view : result?.state === "available" ? result.view : null;
    if (!activity) {
      const status = result?.state === "unavailable" ? result.status : null;
      const state = !result && member.form !== "link" ? "pending" : "unavailable";
      rows.push({key, id: key, host: hostOf(key), view: null, state, status});
      continue;
    }
    const actor = activity.actor?.[0] ?? null;
    if (!actor) { rows.push({key, id: key, host: hostOf(key), view: null, state: "unavailable", status: null}); continue; }
    const identity = identities.get(actor);
    rows.push(identity?.state === "available"
      ? {key, id: actor, host: identity.host ?? hostOf(actor), view: identity.view, state: "ready", status: null}
      : {key, id: actor, host: hostOf(actor), view: null, state: identity ? "unavailable" : "pending",
        status: identity?.state === "unavailable" ? identity.status : null});
  }
  return rows;
}

/** Referenced Activities not read yet, for one resolve call. */
export function pendingActivityIds(members: readonly MemberView[], activities: ReadonlyMap<string, ObjectResult>, limit = 20): string[] {
  return [...new Set(members.filter(member => member.form === "reference").map(member => member.id))]
    .filter(id => !activities.has(id)).slice(0, limit);
}

/** Actors of read Activities whose identity is not resolved yet. */
export function pendingActorIds(rows: readonly ActorRow[], limit = 40): string[] {
  return [...new Set(rows.filter(row => row.state === "pending" && row.id !== row.key).map(row => row.id))].slice(0, limit);
}

export function handle(row: ActorRow): string | null {
  const name = row.view?.preferredUsername;
  return name && row.host ? `@${name}@${row.host}` : name ? `@${name}` : null;
}

/**
 * Handles are not unique (AP §4.1). When two rows show the same handle, each gets the tail of its
 * id so the reader can tell them apart; the rows themselves stay separate.
 */
export function disambiguators(rows: readonly ActorRow[]): Map<string, string> {
  const groups = new Map<string, ActorRow[]>();
  for (const row of rows) {
    const label = handle(row);
    if (label) groups.set(label, [...(groups.get(label) ?? []), row]);
  }
  const result = new Map<string, string>();
  for (const group of groups.values()) {
    // The same Actor on several rows (an Activity collection) is one identity, not an ambiguity.
    if (new Set(group.map(row => row.id)).size < 2) continue;
    for (const row of group) {
      const url = URL.parse(row.id);
      result.set(row.id, url ? url.host + url.pathname : row.id);
    }
  }
  return result;
}

const KINDS: Record<string, string> = {
  Person: "Person", Group: "Group", Service: "Service", Application: "Application", Organization: "Organization",
};
export function actorKind(view: ItemView | null): string | null {
  return view?.types.map(type => KINDS[type]).find(Boolean) ?? view?.types[0] ?? null;
}

export function totalLabel(total: number | null, shown: number): string {
  return total === null ? `${shown} shown, total unknown` : `${shown} of ${total}`;
}
