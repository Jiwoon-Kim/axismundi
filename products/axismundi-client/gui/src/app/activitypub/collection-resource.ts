import { computed, resource } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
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
  /**
   * Set when this is the viewer's disk copy of an Actor, not an answer read just now: `fetchedAt` (Unix seconds) is
   * when it was read, `stale` that the server was just asked and could not answer, so the old copy stands in.
   */
  cached?: {fetchedAt: number; stale: boolean} | null;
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
    languages: Languages;
  };
};

/**
 * Mirrors core `view::Languages`: what name, summary and content can be switched between (map tags, and whether a
 * value without a map exists), and which of them did not have the language chosen.
 */
export type Languages = {tags: string[]; default: boolean; fallback: ("name" | "summary" | "content")[]};
/** "auto" (the reader's locales), "default" (the value without a map) or a language tag. */
export type LanguageChoice = string;

/**
 * A shown document with the reader's language choice applied. The translations are already in its text, so another
 * choice reads that text again in Rust (`ap_localize`) and never goes back to the server. Only `view` and `item`
 * change; a collection, a tombstone or a document without text stays as it was read. Call in an injection context.
 */
export function localizedDocument(source: () => CollectionResource | undefined, language: () => LanguageChoice) {
  const localized = resource({
    params: () => {
      const doc = source(), choice = language();
      return doc?.raw != null && !doc.tombstone && !doc.collection && choice !== "auto"
        ? {raw: doc.raw, id: doc.view.id, language: choice} : undefined;
    },
    loader: async ({params}) => ({params, result: await invoke<CollectionResource>("ap_localize", {...params, locales: navigator.languages})}),
  });
  return computed(() => applyLocalized(source(), localized.hasValue() ? localized.value() : undefined, language()));
}

export type Localized = {params: {raw: string; id: string; language: LanguageChoice}; result: CollectionResource};

/**
 * The shown document with a re-read applied, only when that re-read is of this very text and this choice. A result
 * still arriving for the previous document or the previous choice (the reader moved on meanwhile) is ignored.
 */
export function applyLocalized(doc: CollectionResource | undefined, value: Localized | undefined, language: LanguageChoice) {
  if (!doc || !value || value.params.raw !== doc.raw || value.params.language !== language) return doc;
  return {...doc, view: value.result.view, item: doc.item ? value.result.item : doc.item};
}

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
