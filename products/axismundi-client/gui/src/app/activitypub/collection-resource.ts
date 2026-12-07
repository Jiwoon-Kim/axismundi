import type { CollectionPage, ItemView } from "./actor-list";
export type MediaCandidate = {
  href: string; mediaType: string | null; width: number | null; height: number | null;
  rel: string[]; name: string | null; hreflang: string | null;
};
export type MediaRef = {
  role: "icon" | "image" | "attachment" | "preview" | "url";
  form: "iri" | "link" | "object";
  candidates: MediaCandidate[];
};
export type DisplayImage = {url: string; alt: string; role: MediaRef["role"]};

export type CollectionResource = {
  raw: string | null;
  tombstone: boolean;
  /** The same response as a collection page, when its type is a Collection or CollectionPage. */
  collection?: CollectionPage | null;
  /** The same document as a card reads a member; null for the acting Actor's own document. */
  item?: ItemView | null;
  view: {
    id: string; name: string | null; summary: string | null; content: string | null;
    nameLang: string | null; summaryLang: string | null; contentLang: string | null;
    contentMediaType: string | null; published: string | null;
    collections: ["inbox" | "outbox" | "following" | "followers" | "liked" | "sharedInbox", string][];
    first: string | null; next: string | null; items: string[];
    object: string | null; media: string[];
    mediaRefs: MediaRef[];
    preferredUsername: string | null;
    mentions: Mention[];
    followers: string | null;
    isActor: boolean;
  };
};

export type Mention = {href: string; name: string};

/**
 * Which images the visual view requests from their own origin. The view does not hide that it
 * hotlinks: blob URLs are only how the bytes are drawn.
 * - `declared`: the document's own media (icon, image, attachment) load, and an `<img>` inside
 *   summary or content loads only when the same object declares that URL as an attachment, the way
 *   mail shows inline parts but not remote images.
 * - `allowed`: every image. `blocked`: none.
 */
export type ImagePermission = "declared" | "blocked" | "allowed";

/** Every candidate URL the object declares as an attachment, normalized for comparison. */
export function declaredAttachmentUrls(refs: readonly MediaRef[]): Set<string> {
  return new Set(refs.filter(ref => ref.role === "attachment")
    .flatMap(ref => ref.candidates.flatMap(candidate => {
      const href = URL.parse(candidate.href)?.href;
      return href ? [href] : [];
    })));
}

/** Whether a body `<img>` source is one of the object's declared attachments. */
export function isDeclaredAttachment(url: string, declared: ReadonlySet<string>): boolean {
  const href = URL.parse(url)?.href;
  return !!href && declared.has(href);
}

const raster = new Set(["image/png", "image/jpeg", "image/gif", "image/webp", "image/avif", "image/bmp"]);

export function displayImages(refs: readonly MediaRef[]): DisplayImage[] {
  return refs.flatMap(({role, candidates}) => {
    // `url` is an Image/Video/Audio/Document's own content, read by the card for those types; on any other
    // Object it is a web page, never an image.
    if (role === "preview" || role === "url") return [];
    const width = role === "icon" ? 64 : 640;
    const distance = (c: MediaCandidate) => c.width === null ? Infinity : Math.abs(c.width - width);
    const candidate = candidates.filter(c => {
      const mime = c.mediaType?.split(";", 1)[0].trim().toLowerCase();
      return imageRequestAllowed(c.href, "allowed", () => false) && (!mime || raster.has(mime));
    }).sort((a, b) => (distance(a) - distance(b)) || (a.href < b.href ? -1 : a.href > b.href ? 1 : 0))[0];
    return candidate ? [{url: candidate.href, alt: candidate.name ?? "", role}] : [];
  });
}

export function imageRequestAllowed(url: string, permission: ImagePermission, declared: () => boolean): boolean {
  const address = URL.parse(url);
  if (address?.protocol !== "https:" || address.username || address.password || address.hash) return false;
  return permission === "allowed" || (permission === "declared" && declared());
}

export function readStatus(error: unknown): string {
  const cause = error instanceof Error ? (error.cause ?? error.message) : error;
  const message = String(cause);
  return /HTTP (401|403|404)\b/.test(message) ? "Resource unavailable or access denied." : message;
}
