/**
 * The collection registry, WordPress route (axismundi-activities docs/BRIEF-COLLECTIONS-CMS.md). Edit context only:
 * the server answers site- and Actor-owned collections by default; Post and Object collections need an owner.
 * role, advertised_as and status are independent: a collection can have no role, or be unadvertised, and keep its IRI.
 */
export type CollectionOwnerType = "site" | "actor" | "object" | "post";
export type CollectionStatus = "active" | "closed" | "tombstone";

export interface CollectionOwner {
  type: CollectionOwnerType;
  id?: string;
  uuid?: string;
  post_id?: number;
}

export interface WpCollection {
  uuid: string;
  id: string;
  role: string | null;
  owner: CollectionOwner;
  advertised_as: string | null;
  status: CollectionStatus;
  total_items?: number;
}

export interface CollectionPage {
  items: WpCollection[];
  total: number;
  totalPages: number;
  page: number;
  perPage: number;
}

export interface CollectionGroup {
  key: string;
  owner: CollectionOwner;
  items: WpCollection[];
}

const ROLE_LABELS: Record<string, string> = {
  shared_inbox: "Shared inbox", inbox: "Inbox", outbox: "Outbox", followers: "Followers", following: "Following",
  liked: "Liked", sent: "Sent", featured: "Featured", moderators: "Moderators", replies: "Replies", likes: "Likes", shares: "Shares",
};

/** A role the GUI does not know keeps its name; no role is a user collection, not an error. */
export function roleLabel(role: string | null): string {
  return role === null ? "No role" : ROLE_LABELS[role] ?? role;
}

export function statusLabel(status: CollectionStatus): string | null {
  return status === "closed" ? "Closed" : status === "tombstone" ? "Deleted" : null;
}

/** One group per owner on this page, in the order owners first appear: the server sorts by registry row, not owner. */
export function groupByOwner(items: readonly WpCollection[]): CollectionGroup[] {
  const groups = new Map<string, CollectionGroup>();
  for (const item of items) {
    const key = `${item.owner.type} ${item.owner.uuid ?? item.owner.id ?? item.owner.post_id ?? ""}`;
    const group = groups.get(key);
    if (group) group.items.push(item);
    else groups.set(key, {key, owner: item.owner, items: [item]});
  }
  return [...groups.values()];
}

/** The owner's display name: the site, an Actor's name when the Actors ledger has it, else its id. */
export function ownerLabel(owner: CollectionOwner, actorNames: ReadonlyMap<string, string>): string {
  if (owner.type === "site") return "Site";
  if (owner.type === "actor" && owner.uuid && actorNames.has(owner.uuid)) return actorNames.get(owner.uuid)!;
  if (owner.type === "post" && owner.post_id !== undefined) return `Post ${owner.post_id}`;
  return owner.id ?? owner.uuid ?? owner.type;
}
