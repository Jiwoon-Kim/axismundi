import type { MediaRef } from "./collection-resource";

/** Mirrors core `reader::ItemView`: a list projection, never the raw document. */
export type ItemView = {
  id: string | null; types: string[];
  name: string | null; nameLang: string | null; nameMap: Record<string, string> | null;
  summary: string | null; summaryLang: string | null; summaryMap: Record<string, string> | null;
  preferredUsername: string | null;
  content: string | null; contentLang: string | null; contentMediaType: string | null;
  published: string | null; mediaRefs: MediaRef[];
  url: unknown;
  /** Activity fields: resolved Actor ids, and the object as reference, embedded view, list or unreadable. */
  actor: string[] | null; object: ActivityObject | null;
  attributedTo: string[] | null; inReplyTo: string[] | null; updated: string | null;
  /** A Tombstone's deleted time; absent from an older backend. */
  deleted?: string | null;
  /** Addressing as given; bto/bcc never reach a list row. */
  to: string[]; cc: string[]; audience: string[];
  tags: TagView[];
  /** `url` as links, in document order. */
  urls?: string[];
  /** Collections the Object points at; `totalItems` only when it embeds them (the server's claim). */
  replies?: CollectionRef | null; likes?: CollectionRef | null; shares?: CollectionRef | null;
};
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
  id: string | null; members: MemberView[];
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

/** One row per Actor id. Identity is the id alone; labels never merge rows. */
export type ActorRow = {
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
    next.push({id, host: hostOf(id), view, state: view ? "ready" : "pending", status: null});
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
  return rows.filter(row => row.state === "pending").slice(0, limit).map(row => row.id);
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
    if (group.length < 2) continue;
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
