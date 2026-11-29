// Posts and Portfolio, read-only (docs/BRIEF-WP-REST-POSTS.md "타입" and "화면"). Angular-free so `node --test`
// checks what a row shows. One list–detail screen for every post type the app reads; which types those are is
// the app's decision, where each one lives on the server is the server's (wp_types). Text and image rules that
// come from media-model and wordpress-images are applied in the page (posts-row.ts), so this file imports types only.

import type { MediaItem } from "../media/media-model";

/** wp_types (core/src/wordpress.rs WpType). */
export interface WpType {
  slug: string;
  name: string;
  rest_namespace: string;
  rest_base: string;
  taxonomies: string[];
  hierarchical: boolean;
}

/**
 * The post types this app has a reading screen for, in navigation order, with the app's own label. Not a
 * judgement of which types are core: it is what this app can show (attachment is the Media screen).
 */
export const READABLE_TYPES: readonly {slug: string; label: string; icon: string}[] = [
  {slug: "post", label: "Posts", icon: "article"},
  {slug: "jetpack-portfolio", label: "Portfolio", icon: "photo_library"},
];

/** Navigation = advertised by the site ∧ readable here. Capabilities never hide an entry. */
export function readableTypes(advertised: readonly WpType[]): {slug: string; label: string; icon: string}[] {
  const slugs = new Set(advertised.map(type => type.slug));
  return READABLE_TYPES.filter(type => slugs.has(type.slug));
}

/** What a row needs; the body is read only when a post is opened. */
export const LIST_FIELDS = "id,type,title,excerpt,featured_media,status,date,link";

export interface PostItem {
  id: number;
  type?: string;
  date?: string;
  status?: string;
  link?: string;
  featured_media?: number;
  title?: {rendered?: string};
  excerpt?: {rendered?: string; protected?: boolean};
  content?: {rendered?: string; protected?: boolean};
}

export interface PostPage {items: PostItem[]; total: number; totalPages: number; page: number; perPage: number}

/** wp_featured_media: id, source_url and media_details.sizes only. */
export type FeaturedMedia = Pick<MediaItem, "id" | "source_url" | "media_details">;

/** Status filters, in WordPress's admin order. Names are core's (wp_statuses is not read yet). */
export const STATUSES: readonly {value: string; label: string}[] = [
  {value: "publish", label: "Published"},
  {value: "draft", label: "Drafts"},
  {value: "future", label: "Scheduled"},
  {value: "pending", label: "Pending"},
  {value: "private", label: "Private"},
  {value: "trash", label: "Trash"},
];

/** Only an explicit false narrows the chips; not knowing leaves the request to WordPress's answer. */
export function statusChoices(editPosts: boolean | null | undefined): readonly {value: string; label: string}[] {
  return editPosts === false ? STATUSES.slice(0, 1) : STATUSES;
}

export function statusLabel(status: string | undefined): string {
  return STATUSES.find(entry => entry.value === status)?.label.replace(/s$/, "") ?? status ?? "";
}

/** Unique positive featured_media ids on a page, for one wp_featured_media request. */
export function featuredIds(items: readonly PostItem[]): number[] {
  return [...new Set(items.map(item => item.featured_media ?? 0).filter(id => Number.isInteger(id) && id > 0))];
}

/** Only http(s) links leave the app, to the system browser. */
export function webLink(value: string | undefined): string | null {
  if (!value) return null;
  try { return /^https?:$/.test(new URL(value).protocol) ? value : null; } catch { return null; }
}
