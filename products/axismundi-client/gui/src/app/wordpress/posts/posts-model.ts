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
export type Taxonomies = Record<string, {name?: string; rest_base?: string; rest_namespace?: string; hierarchical?: boolean}>;

/**
 * The taxonomies a list of this type can be filtered by, as Rust checks them: advertised for the type, in wp/v2, with
 * a plain rest_base (Rust also refuses a rest_base that is one of the list's own parameters). Others are shown, not
 * offered as filters — a term of a plugin's own namespace would end the list in unsupported_taxonomy.
 */
export function filterableTaxonomies(taxonomies: Taxonomies | null): Set<string> {
  return new Set(Object.entries(taxonomies ?? {}).filter(([, entry]) =>
    entry.rest_namespace === "wp/v2" && /^[\w-]+$/.test(entry.rest_base ?? "")).map(([slug]) => slug));
}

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

// --- rows: the list's contract -------------------------------------------------------------------------------------
// The list draws PostRow and nothing else (DataViews' field idea, not its package). How the extras are read — one
// request per field now, one wp_posts_embeds later — ends at assembleRows; the rows, chips and filters do not change.

/** What arrives after the rows, joined to them by id. Term names are keyed "taxonomy id" and already plain text. */
export interface RowExtras {
  media: ReadonlyMap<number, FeaturedMedia>;
  authors: ReadonlyMap<number, string>;
  terms: ReadonlyMap<string, string>;
}
export const NO_EXTRAS: RowExtras = {media: new Map(), authors: new Map(), terms: new Map()};

/** A row's term: taxonomy and id are what a filter uses; the name is null until it is looked up. */
export interface RowTermRef {taxonomy: string; id: number; name: string | null}

export interface PostRow {
  id: number;
  title: string;
  excerpt: string;
  status: string;
  date: string | null;
  /** null: the post names no author; a null name: not looked up yet, or WordPress would not say. */
  author: {id: number; name: string | null} | null;
  terms: RowTermRef[];
  /** null: no featured image; a null media: not looked up yet, or not readable. */
  featured: {id: number; media: FeaturedMedia | null} | null;
}

/**
 * The rows for a page from the list's items and whatever extras have arrived. `text` turns rendered HTML into text
 * (the app's plainText; passed in so this file stays free of other modules for `node --test`).
 */
export function assembleRows(items: readonly PostItem[], taxonomies: Taxonomies | null, extras: RowExtras,
    text: (html: string) => string): PostRow[] {
  return items.map(item => ({
    id: item.id,
    title: text(item.title?.rendered ?? "").trim(),
    excerpt: text(item.excerpt?.rendered ?? "").replace(/\s+/g, " ").trim(),
    status: item.status ?? "",
    date: item.date ?? null,
    author: item.author ? {id: item.author, name: extras.authors.get(item.author) ?? null} : null,
    terms: Object.entries(taxonomies ?? {}).flatMap(([slug, entry]) =>
      ids(item, entry.rest_base).map(id => ({taxonomy: slug, id, name: extras.terms.get(`${slug} ${id}`) ?? null}))),
    featured: item.featured_media ? {id: item.featured_media, media: extras.media.get(item.featured_media) ?? null} : null,
  }));
}

/** wp_posts_embeds: per post, what WordPress embedded (author, terms, featured image), already trimmed by Rust. */
export interface PostEmbeds {
  id: number;
  author: {id: number; name: string} | null;
  terms: {id: number; name: string; taxonomy: string}[];
  featuredMedia: FeaturedMedia | null;
}

/** RowExtras from one wp_posts_embeds answer; names are HTML-escaped as WordPress sends them, `text` unescapes. */
export function extrasFromEmbeds(embeds: readonly PostEmbeds[], text: (html: string) => string): RowExtras {
  const media = new Map<number, FeaturedMedia>(), authors = new Map<number, string>(), terms = new Map<string, string>();
  for (const post of embeds) {
    if (post.featuredMedia) media.set(post.featuredMedia.id, post.featuredMedia);
    if (post.author) authors.set(post.author.id, text(post.author.name));
    for (const term of post.terms) terms.set(`${term.taxonomy} ${term.id}`, text(term.name));
  }
  return {media, authors, terms};
}

/** One line of chips: up to `limit` named terms in the taxonomies' order; `more` counts the rest, unnamed included. */
export function rowChips(row: PostRow, limit = 3): {shown: RowTerm[]; more: number} {
  const shown = row.terms.flatMap(term => term.name ? [{taxonomy: term.taxonomy, id: term.id, name: term.name}] : []).slice(0, limit);
  return {shown, more: row.terms.length - shown.length};
}

// --- view: the list's state, kept in the URL ------------------------------------------------------------------------
// DataViews' view, as much as the list uses: status, search, page, and filters of {field, operator, value} where the
// field is "author" or a taxonomy slug and the value is ids (names are only shown). Sort joins when the list sorts.

/** One filter: the posts whose `field` is any of `value` (term ids for a taxonomy slug, user ids for "author"). */
export interface PostsFilter {field: string; operator: "isAny"; value: number[]}
export interface PostsView {status: string; search: string; page: number; perPage: number; filters: PostsFilter[]}

/** Filters live in the URL as f.<field>=<ids>, e.g. f.category=3,4 or f.author=7. */
const FILTER_PREFIX = "f.";
const FIELD = /^[a-z0-9_-]+$/i;

function filterIds(raw: string | null): number[] {
  const ids = (raw ?? "").split(",").map(Number).filter(id => Number.isInteger(id) && id > 0 && id <= MAX_PAGE);
  return [...new Set(ids)].slice(0, 100);
}

/** Fields that hold one value: wp_posts_list takes one author, so another author replaces it. */
const SINGLE = new Set(["author"]);

/** Adds an id to a field's filter (a new filter when the field had none); for a single-valued field, replaces it. */
export function addFilter(filters: readonly PostsFilter[], field: string, id: number): PostsFilter[] {
  const found = filters.find(filter => filter.field === field);
  if (found?.value.includes(id)) return [...filters];
  if (found && SINGLE.has(field)) return filters.map(filter => filter === found ? {...filter, value: [id]} : filter);
  return found
    ? filters.map(filter => filter === found ? {...filter, value: [...filter.value, id]} : filter)
    : [...filters, {field, operator: "isAny", value: [id]}];
}

/** Removes an id; a filter left with no ids goes. */
export function removeFilter(filters: readonly PostsFilter[], field: string, id: number): PostsFilter[] {
  return filters.flatMap(filter => {
    if (filter.field !== field) return [filter];
    const value = filter.value.filter(other => other !== id);
    return value.length ? [{...filter, value}] : [];
  });
}

/** URL query that replaces the filters: every f.* key now in the URL is cleared, then the new ones are set. */
export function filterParams(current: readonly PostsFilter[], next: readonly PostsFilter[]): Record<string, string | null> {
  const params: Record<string, string | null> = {};
  for (const filter of current) params[FILTER_PREFIX + filter.field] = null;
  for (const filter of next) if (filter.value.length) params[FILTER_PREFIX + filter.field] = filter.value.join(",");
  return params;
}

export function sameFilters(a: readonly PostsFilter[], b: readonly PostsFilter[]): boolean {
  return JSON.stringify(a) === JSON.stringify(b);
}

/** The largest page the command takes (Rust u32). */
const MAX_PAGE = 4_294_967_295;

/**
 * The view from the URL query; an unknown or unavailable status falls back to publish, and a page that is not a whole
 * number from 1 to the command's u32 (Infinity, 1e20, 2.5, "x") to 1.
 */
export function readPostsView(get: (key: string) => string | null, statuses: readonly string[], perPage = 25,
    keys: Iterable<string> = []): PostsView {
  const status = get("status") ?? "publish";
  const page = Number(get("page"));
  const valid = Number.isInteger(page) && page >= 1 && page <= MAX_PAGE;
  // Filters in field order, so the same filters in another key order are the same view.
  const filters = [...keys].filter(key => key.startsWith(FILTER_PREFIX) && FIELD.test(key.slice(FILTER_PREFIX.length))).sort()
    .flatMap(key => {
      const field = key.slice(FILTER_PREFIX.length);
      const ids = filterIds(get(key));
      const value = SINGLE.has(field) ? ids.slice(0, 1) : ids;
      return value.length ? [{field, operator: "isAny" as const, value}] : [];
    });
  return {status: statuses.includes(status) ? status : "publish", search: get("search") ?? "", page: valid ? page : 1, perPage,
    filters};
}

/** URL query for a change; defaults (publish, empty search, page 1) leave the URL. */
export function viewParams(change: Partial<Pick<PostsView, "status" | "search" | "page">>): Record<string, string | null> {
  const params: Record<string, string | null> = {};
  if (change.status !== undefined) params["status"] = change.status === "publish" ? null : change.status;
  if (change.search !== undefined) params["search"] = change.search.trim() || null;
  if (change.page !== undefined) params["page"] = change.page > 1 ? String(change.page) : null;
  return params;
}

/**
 * The wp_posts_list arguments for a view, with the term fields the rows need. The author filter goes as `author`
 * (one user: the command takes one); taxonomy filters go as terms {slug: ids}, which Rust checks against the type's
 * taxonomies and turns into each taxonomy's rest_base parameter. Within a taxonomy the ids are any-of; across
 * taxonomies all must hold (WordPress's default relation).
 */
export function viewRequest(view: PostsView, taxonomies: Taxonomies | null): {page: number; perPage: number;
    query: {fields: string; status: string[]; search?: string; author?: number; terms?: Record<string, number[]>}} {
  const author = view.filters.find(filter => filter.field === "author")?.value[0];  // one, as readPostsView keeps it
  const terms = Object.fromEntries(view.filters.filter(filter => filter.field !== "author").map(filter => [filter.field, filter.value]));
  return {page: view.page, perPage: view.perPage, query: {fields: [LIST_FIELDS, ...termFields(taxonomies)].join(","),
    status: [view.status], ...(view.search ? {search: view.search} : {}), ...(author ? {author} : {}),
    ...(Object.keys(terms).length ? {terms} : {})}};
}

// --- hierarchical taxonomies: the list's dropdowns -----------------------------------------------------------------
// A taxonomy with parents (categories, a portfolio's project types, places) is a small tree, read once when its
// dropdown first opens; a flat one (tags) can be thousands and is filtered from a post instead.

/** The type's taxonomies that get a dropdown: filterable and hierarchical, in the order WordPress lists them. */
export function treeTaxonomies(taxonomies: Taxonomies | null): {slug: string; label: string}[] {
  const filterable = filterableTaxonomies(taxonomies);
  return Object.entries(taxonomies ?? {}).filter(([slug, entry]) => entry.hierarchical === true && filterable.has(slug))
    .map(([slug, entry]) => ({slug, label: entry.name || slug}));
}

/** wp_terms_list items (fields id,name,parent,count). */
export interface TermItem {id: number; name: string; parent?: number; count?: number}
/** A term in display order with its depth; `count` is WordPress's published count for it (not its children's). */
export interface TermNode {id: number; name: string; depth: number; count: number | null}

/**
 * The terms as a tree flattened depth-first, siblings in the order WordPress sent them (name order by default). A term
 * whose parent is not among the items starts at the root; a parent cycle cannot loop. `text` unescapes names.
 */
export function termTree(items: readonly TermItem[], text: (html: string) => string): TermNode[] {
  const ids = new Set(items.map(item => item.id));
  const children = new Map<number, TermItem[]>();
  for (const item of items) {
    const parent = item.parent && ids.has(item.parent) && item.parent !== item.id ? item.parent : 0;
    children.set(parent, [...(children.get(parent) ?? []), item]);
  }
  const out: TermNode[] = [], seen = new Set<number>();
  const walk = (parent: number, depth: number) => {
    for (const item of children.get(parent) ?? []) {
      if (seen.has(item.id)) continue;
      seen.add(item.id);
      out.push({id: item.id, name: text(item.name), depth, count: Number.isInteger(item.count) ? item.count! : null});
      walk(item.id, depth + 1);
    }
  };
  walk(0, 0);
  // Anything left belongs to a cycle with no way in from the root: show it at the root rather than lose it.
  for (const item of items) if (!seen.has(item.id)) { seen.add(item.id);
    out.push({id: item.id, name: text(item.name), depth: 0, count: Number.isInteger(item.count) ? item.count! : null}); }
  return out;
}

/** Only http(s) links leave the app, to the system browser. */
export function webLink(value: string | undefined): string | null {
  if (!value) return null;
  try { return /^https?:$/.test(new URL(value).protocol) ? value : null; } catch { return null; }
}
