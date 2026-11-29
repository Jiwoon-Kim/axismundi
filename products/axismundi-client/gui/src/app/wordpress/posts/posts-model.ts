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
export const LIST_FIELDS = "id,type,title,excerpt,featured_media,status,date,link,author";

export interface PostItem {
  id: number;
  type?: string;
  date?: string;
  status?: string;
  link?: string;
  featured_media?: number;
  author?: number;
  title?: {rendered?: string};
  excerpt?: {rendered?: string; protected?: boolean};
  content?: {rendered?: string; protected?: boolean};
  /** wp_post_get only: the author (null when WordPress would not say) and the terms by taxonomy. */
  _embedded?: {author?: (PostAuthor | null)[]; "wp:term"?: PostTerm[][]};
}

export interface PostAuthor {id: number; name: string; link?: string}
export interface PostTerm {id: number; name: string; taxonomy: string; link?: string}
/** wp_taxonomies(type): slug → the taxonomy; its name labels terms, its rest_base names the post field holding ids. */
export type Taxonomies = Record<string, {name?: string; rest_base?: string}>;

/** A term on a list row: the taxonomy and term id are what a filter will use; the name is only shown. */
export interface RowTerm {taxonomy: string; id: number; name: string}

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

/** Unique positive author ids on a page, for one wp_post_authors request. */
export function authorIds(items: readonly PostItem[]): number[] {
  return [...new Set(items.map(item => item.author ?? 0).filter(id => Number.isInteger(id) && id > 0))];
}

export function postAuthor(post: PostItem | null): PostAuthor | null {
  return post?._embedded?.author?.[0] ?? null;
}

/**
 * The post's terms grouped by taxonomy, in the order WordPress embedded them, named by wp_taxonomies (the slug
 * when the name is not known yet). Empty groups are left out.
 */
export function termGroups(post: PostItem | null, taxonomies: Taxonomies | null): {taxonomy: string; label: string; terms: PostTerm[]}[] {
  const groups = new Map<string, PostTerm[]>();
  for (const term of (post?._embedded?.["wp:term"] ?? []).flat()) {
    if (!term?.taxonomy || !term.name) continue;
    groups.set(term.taxonomy, [...(groups.get(term.taxonomy) ?? []), term]);
  }
  return [...groups].map(([taxonomy, terms]) => ({taxonomy, label: taxonomies?.[taxonomy]?.name || taxonomy, terms}));
}

/** The post fields that hold each taxonomy's term ids (its rest_base), to add to the list's _fields. */
export function termFields(taxonomies: Taxonomies | null): string[] {
  return Object.values(taxonomies ?? {}).map(entry => entry.rest_base ?? "").filter(base => /^[\w-]+$/.test(base));
}

function ids(item: PostItem, base: string | undefined): number[] {
  const value = base ? (item as unknown as Record<string, unknown>)[base] : undefined;
  return Array.isArray(value) ? value.filter((id): id is number => Number.isInteger(id) && id > 0) : [];
}

/** The page's term ids by taxonomy slug, unique, for one wp_terms_lookup per taxonomy. */
export function pageTermIds(items: readonly PostItem[], taxonomies: Taxonomies | null): Map<string, number[]> {
  const found = new Map<string, number[]>();
  for (const [slug, entry] of Object.entries(taxonomies ?? {})) {
    const all = [...new Set(items.flatMap(item => ids(item, entry.rest_base)))];
    if (all.length) found.set(slug, all);
  }
  return found;
}

/**
 * A row's terms in the taxonomies' order, the named ones only (`names` is keyed "taxonomy id"); `more` counts the rest,
 * unnamed included, beyond `limit`, so a row stays one line.
 */
export function rowTerms(item: PostItem, taxonomies: Taxonomies | null, names: ReadonlyMap<string, string>, limit = 3):
    {shown: RowTerm[]; more: number} {
  const all = Object.entries(taxonomies ?? {}).flatMap(([slug, entry]) => ids(item, entry.rest_base).map(id => ({taxonomy: slug, id})));
  const named = all.flatMap(term => { const name = names.get(`${term.taxonomy} ${term.id}`); return name ? [{...term, name}] : []; });
  const shown = named.slice(0, limit);
  return {shown, more: all.length - shown.length};
}

/** Only http(s) links leave the app, to the system browser. */
export function webLink(value: string | undefined): string | null {
  if (!value) return null;
  try { return /^https?:$/.test(new URL(value).protocol) ? value : null; } catch { return null; }
}
