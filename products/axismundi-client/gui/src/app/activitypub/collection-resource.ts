export type CollectionResource = {
  raw: string | null;
  tombstone: boolean;
  view: {
    id: string; name: string | null; summary: string | null; content: string | null;
    collections: ["inbox" | "outbox" | "liked", string][];
    first: string | null; next: string | null; items: string[];
    object: string | null; media: string[];
    images: {url: string}[];
  };
};

export type ImagePermission = "blocked" | "allowed";

export function permittedImageMarkup(images: CollectionResource["view"]["images"], permission: ImagePermission): string {
  if (permission === "blocked") return "";
  return images
    .map(({url}) => `<p><img src="${url.replaceAll("&", "&amp;").replaceAll('"', "&quot;").replaceAll("<", "&lt;")}" alt="ActivityPub image"></p>`)
    .join("");
}

export function readStatus(error: unknown): string {
  const cause = error instanceof Error ? (error.cause ?? error.message) : error;
  const message = String(cause);
  return /HTTP (401|403|404)\b/.test(message) ? "Resource unavailable or access denied." : message;
}
