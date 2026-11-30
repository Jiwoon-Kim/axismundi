// WordPress media (wp/v2/media) for the GUI: the shapes the wp_* commands return and the rules that
// turn them into words. Angular-free so `node --test` checks them against media.fixture.json.
// Kept apart from JMAP Files: only the upload queue and file picking are shared
// (docs/BRIEF-WP-REST-FIRST-SLICE.md).
import type { QueueState } from "../../shell/upload-queue";

/** A WordPress REST error, or a local one (`local_request`, `transport`, `invalid_pagination`). */
export interface WpError {code: string; message: string; status: number | null; wpStatus?: number}

/** wp_me: `uploadFiles` is null when it could not be read, which is not a refusal. */
export interface Me {user: {id?: number; name?: string} | null; uploadFiles: boolean | null; error: WpError | null}

/** One attachment as WordPress sends it; only the fields this screen reads are typed. */
export interface MediaItem {
  id: number;
  date?: string;
  title?: {rendered?: string; raw?: string};
  mime_type?: string;
  media_type?: string;
  source_url?: string;
  alt_text?: string;
  author?: number;
  media_details?: {
    file?: string;
    filesize?: number;
    width?: number;
    height?: number;
    sizes?: Record<string, {file?: string; width?: number; height?: number; mime_type?: string; source_url?: string; filesize?: number}>;
  };
}

export interface MediaPage {items: MediaItem[]; total: number; totalPages: number; page: number; perPage: number}

export type Upload =
  | {kind: "ready"; item: MediaItem}
  | ({kind: "failed"} & WpError)
  | {kind: "unknown"; status?: number; attachmentId?: number}
  | {kind: "unconfirmed"; attachmentId: number; error: WpError};

/** The fields a list page asks for (`_fields`), so a page of 100 does not carry every plugin's extras. */
export const LIST_FIELDS = "id,date,title,mime_type,media_type,source_url,alt_text,author,media_details";

/** WordPress's own media_type values, for the filter. */
export const MEDIA_TYPES = [
  {value: "", label: "All media", icon: "perm_media"},
  {value: "image", label: "Images", icon: "image"},
  {value: "video", label: "Video", icon: "movie"},
  {value: "audio", label: "Audio", icon: "music_note"},
  {value: "application", label: "Documents", icon: "description"},
] as const;

/** Whether the upload button is on: only an explicit false turns it off (the server decides the rest). */
export function uploadAllowed(me: Me | null): boolean {
  return me?.uploadFiles !== false;
}

/** An error from the commands, as a sentence; invoke rejects with the WpError object itself. */
export function errorText(error: unknown): string {
  if (error && typeof error === "object" && "message" in error) {
    const {message, code} = error as WpError;
    switch (code) {
      case "invalid_pagination": return "WordPress did not say how many items there are, so the list cannot be paged.";
      case "transport": return "Could not reach WordPress.";
      // A bare http_error says nothing of what happened; the status does (429 too many, 5xx the server).
      case "http_error": return `${message} (HTTP ${(error as WpError).status ?? "?"})`;
      default: return code && code !== "local_request" ? `${message} (${code})` : message;
    }
  }
  return String(error);
}

/** What the upload queue shows for a result. Unknown is never offered a retry: it may have been saved. */
export function uploadOutcome(upload: Upload): {state: QueueState; message: string | null} {
  switch (upload.kind) {
    case "ready": return {state: "done", message: null};
    case "failed":
      if (upload.code === "rest_cannot_create") return {state: "failed", message: "This account cannot upload media."};
      if (upload.status === 413) return {state: "failed", message: "The server refused the file as too large."};
      return {state: "failed", message: errorText(upload)};
    case "unknown":
      return {state: "unknown", message: `No answer from WordPress${upload.status ? ` (HTTP ${upload.status})` : ""}. `
        + "It may have been saved — check the media list before trying again."};
    case "unconfirmed":
      return {state: "unconfirmed", message: `Saved as #${upload.attachmentId}, but it could not be read back yet. Refresh the list.`};
  }
}

const NAMED: Record<string, string> = {amp: "&", lt: "<", gt: ">", quot: "\"", apos: "'", nbsp: " ", hellip: "…",
  ndash: "–", mdash: "—", lsquo: "‘", rsquo: "’", ldquo: "“", rdquo: "”"};
/** title.rendered is HTML (texturized, entity-escaped); this shows it as text, tags dropped. */
export function plainText(html: string): string {
  return html.replace(/<[^>]*>/g, "").replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (whole, entity: string) => {
    if (entity[0] === "#") {
      const code = entity[1] === "x" || entity[1] === "X" ? parseInt(entity.slice(2), 16) : parseInt(entity.slice(1), 10);
      return Number.isFinite(code) && code > 0 && code <= 0x10ffff ? String.fromCodePoint(code) : whole;
    }
    return NAMED[entity.toLowerCase()] ?? whole;
  });
}

/** The stored file's name: media_details.file's last segment, else the source URL's. */
export function fileName(item: MediaItem): string {
  const path = item.media_details?.file ?? item.source_url ?? "";
  const last = path.split(/[\\/]/).pop() ?? "";
  try { return decodeURIComponent(last.split(/[?#]/)[0]); } catch { return last; }
}

export function title(item: MediaItem): string {
  const text = plainText(item.title?.rendered ?? item.title?.raw ?? "").trim();
  return text || fileName(item) || `#${item.id}`;
}

/** Only URLs WordPress gave, and only http(s): the webview loads them directly (owner decision). */
function webUrl(value: string | undefined): string | null {
  if (!value) return null;
  try { return /^https?:$/.test(new URL(value).protocol) ? value : null; } catch { return null; }
}

/** A small rendition for the list and the sheet; null means show the kind icon. Never built by hand. */
export function thumbnailUrl(item: MediaItem, prefer: readonly string[] = ["thumbnail", "medium"]): string | null {
  const sizes = item.media_details?.sizes ?? {};
  for (const name of prefer) {
    const url = webUrl(sizes[name]?.source_url);
    if (url) return url;
  }
  return null;
}

export function sourceUrl(item: MediaItem): string | null {
  return webUrl(item.source_url);
}

/** The renditions WordPress made, smallest first; "full" is the original. */
export function renditions(item: MediaItem): {name: string; width?: number; height?: number; url: string | null}[] {
  return Object.entries(item.media_details?.sizes ?? {})
    .map(([name, size]) => ({name, width: size.width, height: size.height, url: webUrl(size.source_url)}))
    .sort((a, b) => (a.width ?? 0) * (a.height ?? 0) - (b.width ?? 0) * (b.height ?? 0));
}
