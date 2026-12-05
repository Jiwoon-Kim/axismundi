// Settings › Connections › <connection> › WordPress: what the site advertised when this connection was
// made, and who the connection is signed in as. Angular-free so `node --test` checks the wording.
// docs/BRIEF-WP-REST-POSTS.md "연결 상세": the REST API and the current user are separate sections, and an
// advertised API, this user's capabilities and what this app has screens for are three different facts.

/** What the connection kept from discovery (connection.rs WordPressRest); null for an older saved sign-in. */
export interface WordPressRest {
  index_url: string;
  found_by: string;
  namespaces: string[];
  application_passwords: string | null;
}

/** wp_me (gui/src-tauri/src/wordpress.rs Me). */
export interface WordPressMe {
  user: {id?: number; name?: string; avatar_urls?: Record<string, string>; roles?: string[];
    capabilities?: Record<string, boolean>} | null;
  uploadFiles: boolean | null;
  editPosts: boolean | null;
  publishPosts: boolean | null;
  error: {code: string; message: string; status: number | null} | null;
}

export type Answer = "yes" | "no" | "unknown";
export const answer = (value: boolean | null | undefined): Answer => value === true ? "yes" : value === false ? "no" : "unknown";

export function foundByLabel(foundBy: string): string {
  return foundBy === "link_header" ? "Link header on the home page" : foundBy === "html_link" ? "Link in the home page HTML" : foundBy;
}

/**
 * wp/v2 is the core namespace this app supports; every other advertised namespace is listed as such. They are
 * not all "plugins" (wp-site-health/v1 comes with core), and who installed one is not known from the index.
 */
export function namespaceGroups(namespaces: readonly string[]): {core: boolean; others: string[]} {
  const sorted = [...new Set(namespaces)].sort((a, b) => a.localeCompare(b));
  return {core: sorted.includes("wp/v2"), others: sorted.filter(name => name !== "wp/v2")};
}

/**
 * Every capability users/me reported (WordPress allcaps), split by value. What is absent is not "no": runtime
 * grants (user_has_cap) and multisite super admins are not in allcaps.
 */
export function reportedCapabilities(me: WordPressMe | null): {granted: string[]; denied: string[]} {
  const all = Object.entries(me?.user?.capabilities ?? {}).sort(([a], [b]) => a.localeCompare(b));
  return {granted: all.filter(([, value]) => value === true).map(([name]) => name),
    denied: all.filter(([, value]) => value === false).map(([name]) => name)};
}

/**
 * Whether there is a capability list to show at all: no answer (failed or not asked), an answer without the
 * field, or a list — possibly empty. Only the last can say "none"; the other two are "not reported".
 */
export function capabilityReport(me: WordPressMe | null): "unanswered" | "not_reported" | "reported" {
  if (!me?.user || me.error) return "unanswered";
  const capabilities = me.user.capabilities;
  return capabilities && typeof capabilities === "object" && !Array.isArray(capabilities) ? "reported" : "not_reported";
}

/** Key capabilities for the WordPress features this app has or is building, in the order the user meets them. */
export function capabilityRows(me: WordPressMe | null): {label: string; capability: string; answer: Answer}[] {
  return [
    {label: "Upload media", capability: "upload_files", answer: answer(me?.uploadFiles)},
    {label: "Edit posts", capability: "edit_posts", answer: answer(me?.editPosts)},
    {label: "Publish posts", capability: "publish_posts", answer: answer(me?.publishPosts)},
  ];
}

/**
 * The largest avatar the site offered (avatar_urls is keyed by pixel size: 24, 48, 96 in core). Where it
 * points is the site's choice — Gravatar by default, the site itself when a local-avatar plugin filters it.
 */
export function avatarUrl(urls: Record<string, string> | undefined): string | null {
  const sized = Object.entries(urls ?? {})
    .filter(([size, url]) => Number.isFinite(Number(size)) && /^https?:\/\//i.test(url))
    .sort(([a], [b]) => Number(b) - Number(a));
  return sized[0]?.[1] ?? null;
}

export function roleLabel(roles: readonly string[] | undefined): string {
  if (!roles?.length) return "Not reported";
  return roles.map(role => role.charAt(0).toUpperCase() + role.slice(1).replace(/_/g, " ")).join(", ");
}
export interface NamespaceRoute {path: string; methods: string[]; args: string[]}
export interface NamespaceIndex {namespace: string; routes: NamespaceRoute[]; raw: string}

// Display names only. A wp/v2 route does not identify who registered it.
const resourceNames = new Map(Object.entries({
  posts: "Posts", pages: "Pages", media: "Media", comments: "Comments", categories: "Categories",
  tags: "Tags", users: "Users", types: "Post types", taxonomies: "Taxonomies", statuses: "Post statuses",
  settings: "Settings", search: "Search", blocks: "Synced patterns", "block-types": "Block types",
  "block-renderer": "Block renderer", plugins: "Plugins", themes: "Themes", templates: "Templates",
  "template-parts": "Template parts", "global-styles": "Global styles", navigation: "Navigation",
  menus: "Menus", "menu-items": "Menu items", "menu-locations": "Menu locations", sidebars: "Sidebars",
  widgets: "Widgets", "widget-types": "Widget types", "font-families": "Font families",
  "font-collections": "Font collections", "pattern-directory": "Pattern directory",
  "block-patterns": "Block patterns",
  wp_pattern_category: "Pattern categories", icons: "Icons", "icon-collections": "Icon collections",
}));

/** wp/v2 resources with their own read-only screen here, beside the post types (docs/BRIEF-WP-REST-USERS-COMMENTS.md). */
const READ_ONLY_RESOURCES = new Set(["users", "comments"]);

/**
 * `readable` is the wp/v2 bases of the post types this app reads, as wp_types reported them for this connection
 * (the server names each type's route; it is not guessed from the slug). Media is its own screen.
 */
export function namespaceResources(routes: readonly NamespaceRoute[], readable: readonly string[]) {
  return routes.flatMap(route => {
    const base = /^\/wp\/v2\/([\w.-]+)$/.exec(route.path)?.[1];
    if (!base) return [];
    const status = base === "media" ? "In this app" : readable.includes(base) || READ_ONLY_RESOURCES.has(base)
      ? "In this app · Read-only" : "Advertised · Not in this app";
    return [{...route, name: resourceNames.get(base) ?? base, status}];
  }).sort((a, b) => a.name.localeCompare(b.name) || a.path.localeCompare(b.path));
}

export function formatNamespaceJson(raw: string): string {
  return JSON.stringify(JSON.parse(raw), null, 2);
}
