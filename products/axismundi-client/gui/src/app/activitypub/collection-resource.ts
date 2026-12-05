export type MediaCandidate = {
  href: string; mediaType: string | null; width: number | null; height: number | null;
  rel: string[]; name: string | null; hreflang: string | null;
};
export type MediaRef = {
  role: "icon" | "image" | "attachment" | "preview";
  form: "iri" | "link" | "object";
  candidates: MediaCandidate[];
};
export type DisplayImage = {url: string; alt: string; role: MediaRef["role"]};

export type CollectionResource = {
  raw: string | null;
  tombstone: boolean;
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

export type ImagePermission = "site" | "blocked" | "allowed";

export function automaticallyAllowedImages(
  images: {url: string}[], documentId: string, site: URL | null,
  isSiteImage: (url: string, site: URL) => boolean,
): {url: string}[] {
  if (!site || URL.parse(documentId)?.origin !== site.origin) return [];
  return images.filter(({url}) => isSiteImage(url, site));
}

const raster = new Set(["image/png", "image/jpeg", "image/gif", "image/webp", "image/avif", "image/bmp"]);

export function displayImages(refs: readonly MediaRef[]): DisplayImage[] {
  return refs.flatMap(({role, candidates}) => {
    if (role === "preview") return [];
    const width = role === "icon" ? 64 : 640;
    const distance = (c: MediaCandidate) => c.width === null ? Infinity : Math.abs(c.width - width);
    const candidate = candidates.filter(c => {
      const mime = c.mediaType?.split(";", 1)[0].trim().toLowerCase();
      return imageRequestAllowed(c.href, "allowed", () => false) && (!mime || raster.has(mime));
    }).sort((a, b) => (distance(a) - distance(b)) || (a.href < b.href ? -1 : a.href > b.href ? 1 : 0))[0];
    return candidate ? [{url: candidate.href, alt: candidate.name ?? "", role}] : [];
  });
}

export function imageRequestAllowed(url: string, permission: ImagePermission, ownImage: () => boolean): boolean {
  const address = URL.parse(url);
  if (address?.protocol !== "https:" || address.username || address.password || address.hash) return false;
  return permission === "allowed" || (permission === "site" && ownImage());
}

export function readStatus(error: unknown): string {
  const cause = error instanceof Error ? (error.cause ?? error.message) : error;
  const message = String(cause);
  return /HTTP (401|403|404)\b/.test(message) ? "Resource unavailable or access denied." : message;
}
