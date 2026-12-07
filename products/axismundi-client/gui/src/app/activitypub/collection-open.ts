import type { ActivityObject, MemberView } from "./actor-list";

/**
 * The property a collection was reached through. It, not the collection's `type` (structure only) nor its `partOf`
 * (the parent only), says what the members are. Null: opened by IRI with no property, so rows stay generic; a URL path
 * ending in /likes or a parent named /outbox is no reason to assume.
 */
export type CollectionRole =
  | "followers" | "following" | "liked" | "outbox" | "inbox" | "sharedInbox"
  | "replies" | "likes" | "shares";
/** Where it was opened: the acting Actor's own space, another Actor's profile, an Object's counter, or a bare IRI. */
export type EntryPoint = "own" | "profile" | "object" | "document";
/** How an Activity collection is read: posts (what an Actor published or shared) or every Activity as sent. */
export type ViewMode = "feed" | "activity";
export type CollectionOpening = {role: CollectionRole | null; entryPoint: EntryPoint};

const roles: readonly string[] = ["followers", "following", "liked", "outbox", "inbox", "sharedInbox", "replies", "likes", "shares"];
export const isCollectionRole = (value: string | null | undefined): value is CollectionRole => !!value && roles.includes(value);

/** What one row is for a role. Paging (first, next, prev) never changes it: the role belongs to the entry point. */
export function rowKind(role: CollectionRole | null): "actors" | "objects" | "activity-actors" | "activities" | "generic" {
  switch (role) {
    case "followers": case "following": return "actors";
    case "liked": case "replies": return "objects";
    // The parent card already shows the Object; a Like or Announce row is who did it.
    case "likes": case "shares": return "activity-actors";
    case "outbox": case "inbox": return "activities";
    default: return "generic";
  }
}

/**
 * The view an Activity collection starts in, or null where there is only one. A profile's Outbox reads as what the
 * Actor posted; the acting Actor's own Outbox as what it sent. An Inbox is what arrived, Activity by Activity.
 */
export function defaultViewMode({role, entryPoint}: CollectionOpening): ViewMode | null {
  if (role === "outbox") return entryPoint === "own" ? "activity" : "feed";
  if (role === "inbox") return "activity";
  return null;
}

export type ActivityRow = {
  /** Activity id, else the object's, else null; keys the row with its position. */
  id: string | null;
  type: string | null;
  actor: string | null;
  object: {id: string | null; label: string | null; type: string | null} | null;
  published: string | null;
  /** The member was a bare reference: its type is unknown until read, so the feed keeps it rather than dropping it. */
  unread: boolean;
};

function objectSummary(object: ActivityObject | null): ActivityRow["object"] {
  if (!object) return null;
  switch (object.form) {
    case "reference": return {id: object.id, label: null, type: null};
    case "embedded": {
      const view = object.view;
      const text = view.name || view.summary || view.content?.replace(/<[^>]*>/g, " ").replace(/\s+/g, " ").trim() || null;
      return {id: object.identified ? view.id : null, label: text, type: view.types[0] ?? null};
    }
    case "list": return {id: null, label: `${object.items.length} objects`, type: null};
    case "unreadable": return {id: null, label: null, type: null};
  }
}

export function activityRow(member: MemberView): ActivityRow {
  switch (member.form) {
    case "reference": return {id: member.id, type: null, actor: null, object: null, published: null, unread: true};
    case "link": return {id: member.href, type: "Link", actor: null, object: null, published: null, unread: false};
    case "embedded": {
      const view = member.view;
      return {id: view.id, type: view.types[0] ?? null, actor: view.actor?.[0] ?? null, object: objectSummary(view.object),
        published: view.published, unread: false};
    }
  }
}

/** Activity types a feed shows: what an Actor published or shared. Everything else is in the Activity view. */
const feedTypes = new Set(["Create", "Announce"]);

/**
 * Rows for a view. The feed hides Activities it does not show as posts, in server order, and never drops a member it
 * could not classify. Hiding rows changes neither the collection's count nor its paging: the caller keeps `next`.
 */
export function viewRows(members: readonly MemberView[], mode: ViewMode): ActivityRow[] {
  const rows = members.map(activityRow);
  return mode === "activity" ? rows : rows.filter(row => row.unread || (row.type !== null && feedTypes.has(row.type)));
}
