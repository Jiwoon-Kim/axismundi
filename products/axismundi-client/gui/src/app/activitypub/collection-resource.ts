export type CollectionResource = {
  raw: string | null;
  tombstone: boolean;
  view: {
    id: string; name: string | null; summary: string | null; content: string | null;
    nameLang: string | null; summaryLang: string | null; contentLang: string | null;
    contentMediaType: string | null; published: string | null;
    collections: ["inbox" | "outbox" | "liked", string][];
    first: string | null; next: string | null; items: string[];
    object: string | null; media: string[];
    images: {url: string}[];
  };
};

export type ImagePermission = "site" | "blocked" | "allowed";

export function automaticallyAllowedImages(
  images: CollectionResource["view"]["images"], documentId: string, site: URL | null,
  isSiteImage: (url: string, site: URL) => boolean,
): CollectionResource["view"]["images"] {
  if (!site || URL.parse(documentId)?.origin !== site.origin) return [];
  return images.filter(({url}) => isSiteImage(url, site));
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
