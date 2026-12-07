import { type ItemView, type MemberView, type TagView, hostOf, memberId } from "./actor-list";
import { displayImages } from "./collection-resource";

/** Mirrors the `ap_resolve_objects` result in `src-tauri` (`ObjectResult`). */
export type ObjectResult =
  | {state: "available"; id: string; view: ItemView}
  | {state: "tombstone"; id: string; deleted: string | null}
  | {state: "unavailable"; id: string; status: number | null};

/**
 * One row per Object id, in server order. An embedded member is the collection's list preview (our server embeds
 * only Objects it issued); a URI is read by id through the viewer's proxy. Neither is treated as the full Object:
 * opening a row reads it again.
 */
export type ObjectRow = {
  id: string;
  host: string | null;
  view: ItemView | null;
  /** `failed`: the resolve call itself failed (the component sets it); `unavailable`: the Object's read did. */
  state: "ready" | "pending" | "failed" | "tombstone" | "unavailable";
  status: number | null;
  deleted: string | null;
};

function isTombstone(view: ItemView): boolean {
  return view.types.includes("Tombstone");
}

/** Appends a page's members in server order, skipping ids already shown. */
export function appendObjectRows(rows: readonly ObjectRow[], members: readonly MemberView[]): ObjectRow[] {
  const seen = new Set(rows.map(row => row.id));
  const next = [...rows];
  for (const member of members) {
    const id = memberId(member);
    if (!id || seen.has(id)) continue;
    seen.add(id);
    const view = member.form === "embedded" ? member.view : null;
    const row: ObjectRow = {id, host: hostOf(id), view, state: view ? "ready" : "pending", status: null, deleted: null};
    if (view && isTombstone(view)) { row.state = "tombstone"; row.view = null; row.deleted = view.deleted ?? null; }
    next.push(row);
  }
  return next;
}

export function applyObjects(rows: readonly ObjectRow[], results: readonly ObjectResult[]): ObjectRow[] {
  const byId = new Map(results.map(result => [result.id, result]));
  return rows.map(row => {
    const result = row.state === "pending" ? byId.get(row.id) : undefined;
    if (!result) return row;
    switch (result.state) {
      case "available": return isTombstone(result.view)
        ? {...row, state: "tombstone", deleted: result.view.deleted ?? null}
        : {...row, view: result.view, state: "ready"};
      case "tombstone": return {...row, state: "tombstone", deleted: result.deleted};
      case "unavailable": return {...row, state: "unavailable", status: result.status};
    }
  });
}

/** The brief's request budget: one page of Objects at most per resolve call. */
export function pendingObjectIds(rows: readonly ObjectRow[], limit = 20): string[] {
  return rows.filter(row => row.state === "pending").slice(0, limit).map(row => row.id);
}

const KINDS = ["Article", "Note", "Question", "Page", "Event", "Image", "Video", "Audio", "Document"];
export function objectKind(view: ItemView | null): string | null {
  return view?.types.find(type => KINDS.includes(type)) ?? view?.types[0] ?? null;
}

/**
 * How a row shows its text. An Article's summary is its abstract and its body is never excerpted; on other Objects the
 * summary is shown as text above the body. Nothing is hidden behind it: whether a summary or `sensitive` gates a
 * card (a content warning) is a separate decision, not made yet.
 */
export type TextMode = "article" | "plain";
export function textMode(view: ItemView): TextMode {
  return view.types.includes("Article") ? "article" : "plain";
}

/** Characters past which a body starts clamped (the clamp itself is CSS; this only decides whether to offer it). */
export const CLAMP_AT = 480;

export const PUBLIC = "https://www.w3.org/ns/activitystreams#Public";

/**
 * One attachment as a card shows it before and after its bytes arrive. Size and media type come from the Object,
 * so the placeholder holds its final shape (no layout jump); only raster images load in a card.
 * Layout across several attachments (grid gallery, carousel) is still open: cards stack them for now.
 */
export type AttachmentView = {
  href: string; load: string | null; mediaType: string | null; name: string | null;
  width: number | null; height: number | null; kind: "image" | "video" | "audio" | "other";
};
export function attachmentsOf(view: ItemView | null): AttachmentView[] {
  const loadable = new Set(displayImages(view?.mediaRefs ?? []).filter(image => image.role === "attachment").map(image => image.url));
  return (view?.mediaRefs ?? []).filter(ref => ref.role === "attachment").flatMap(ref => {
    // Several urls are one attachment's renditions (a later srcset); the loadable one is shown.
    const candidate = ref.candidates.find(c => loadable.has(c.href)) ?? ref.candidates[0];
    if (!candidate) return [];
    const mime = candidate.mediaType?.split(";", 1)[0].trim().toLowerCase() ?? null;
    const kind = mime?.startsWith("image/") ? "image" : mime?.startsWith("video/") ? "video"
      : mime?.startsWith("audio/") ? "audio" : loadable.has(candidate.href) ? "image" : "other";
    return [{href: candidate.href, load: loadable.has(candidate.href) ? candidate.href : null, mediaType: mime,
      name: candidate.name, width: candidate.width, height: candidate.height, kind}];
  });
}

/**
 * `tag` split by what the reader does with it. Only types the context defines arrive (core drops undefined terms),
 * and of those only Mention is interpreted; every other tag is a plain Link: its name, linked to its href.
 * Custom emoji and hashtags get their meaning when their extension context is pinned, not by spelling.
 */
export type TagGroups = {mentions: TagView[]; links: TagView[]};
export function tagGroups(view: ItemView | null): TagGroups {
  const groups: TagGroups = {mentions: [], links: []};
  for (const tag of view?.tags ?? []) (tag.types.includes("Mention") ? groups.mentions : groups.links).push(tag);
  return groups;
}
