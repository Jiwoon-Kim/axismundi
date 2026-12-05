// Users, read-only (docs/BRIEF-WP-REST-USERS-COMMENTS.md). Angular-free so `node --test` checks what a row and the
// reader show. A User is identified by its WordPress user id only: a matching name is never an ActivityPub Actor.

/**
 * wp_users_list / wp_user_get (core/src/wordpress.rs). Core asks for context=edit and falls back to view only when
 * WordPress refuses that context, so which fields arrive is WordPress's decision for the signed-in account: `roles`
 * and `username` are there when it allowed edit, absent otherwise. The app never judges capabilities itself.
 */
export interface WpUser {
  id: number;
  name?: string;
  slug?: string;
  description?: string;
  url?: string;
  link?: string;
  avatar_urls?: Record<string, string>;
  username?: string;
  first_name?: string;
  last_name?: string;
  nickname?: string;
  email?: string;
  locale?: string;
  roles?: string[];
  capabilities?: Record<string, boolean>;
  registered_date?: string;
}

export interface UserPage {
  items: WpUser[];
  total: number;
  totalPages: number;
  page: number;
  perPage: number;
}

/** wp_users_role_totals: X-WP-Total per role, in the order asked. */
export interface RoleTotal {role: string; total: number}

export interface UsersView {search: string; role: string; page: number; perPage: number}

const MAX_PAGE = 1000;
const ROLE = /^[a-z0-9_-]{1,64}$/i;

/** WordPress's own roles. Core REST lists no roles, so these and the roles seen in rows are what the filter asks about. */
export const DEFAULT_ROLES = ["administrator", "editor", "author", "contributor", "subscriber"] as const;

/** The list's state from the URL: `search`, `role` and `page` (defaults are left out of the URL). */
export function readUsersView(get: (key: string) => string | null, perPage = 25): UsersView {
  const page = Number(get("page"));
  const role = (get("role") ?? "").trim();
  return {
    search: (get("search") ?? "").trim(),
    role: ROLE.test(role) ? role : "",
    page: Number.isInteger(page) && page >= 1 && page <= MAX_PAGE ? page : 1,
    perPage,
  };
}

export function sameUsersView(a: UsersView, b: UsersView): boolean {
  return a.search === b.search && a.role === b.role && a.page === b.page && a.perPage === b.perPage;
}

export function usersViewParams(change: Partial<Pick<UsersView, "search" | "role" | "page">>): Record<string, string | null> {
  const params: Record<string, string | null> = {};
  if (change.search !== undefined) params["search"] = change.search.trim() || null;
  if (change.role !== undefined) params["role"] = change.role || null;
  if (change.page !== undefined) params["page"] = change.page > 1 ? String(change.page) : null;
  return params;
}

/**
 * The wp_users_list arguments for a view. A role filter is sent as asked: when WordPress refuses it for this account,
 * that refusal is the answer (never retried without the filter and shown as if it had worked).
 */
export function usersRequest(view: UsersView, fresh = false):
  {page: number; perPage: number; query: {search?: string; roles?: string[]}; fresh: boolean} {
  const query: {search?: string; roles?: string[]} = {};
  if (view.search) query.search = view.search;
  if (view.role) query.roles = [view.role];
  return {page: view.page, perPage: view.perPage, query, fresh};
}

/** Whether WordPress sent roles with the rows (it allowed edit): only then is there a role filter to offer. */
export function rowsCarryRoles(page: Pick<UserPage, "items">): boolean {
  return page.items.some(user => Array.isArray(user.roles));
}

/** The roles to count: WordPress's own, then any other seen in rows, at most 20 (the command's limit). */
export function roleCandidates(seen: Iterable<string>): string[] {
  const roles = new Set<string>(DEFAULT_ROLES);
  for (const role of seen) if (ROLE.test(role)) roles.add(role);
  return [...roles].slice(0, 20);
}

/**
 * The chips: roles that have users, in the order counted; the chosen role stays even at 0. A chosen role the counts
 * do not cover (not read yet, or the count failed) shows its name with no number: an unknown count is not 0.
 */
export function roleChips(totals: readonly RoleTotal[] | null, chosen = ""):
  {role: string; label: string; total: number | null}[] {
  const chips: {role: string; label: string; total: number | null}[] = (totals ?? [])
    .filter(item => item.total > 0 || item.role === chosen)
    .map(item => ({role: item.role, label: roleName(item.role), total: item.total}));
  if (chosen && !chips.some(chip => chip.role === chosen)) chips.push({role: chosen, label: roleName(chosen), total: null});
  return chips;
}

/** A role as people read it. Core REST gives no role names, so the slug is made readable. */
export function roleName(role: string): string {
  return role.charAt(0).toUpperCase() + role.slice(1).replace(/[_-]/g, " ");
}

/** The name a row and the reader show: name, then slug, then the id. */
export function userName(user: Pick<WpUser, "id" | "name" | "slug">): string {
  return user.name?.trim() || user.slug?.trim() || `User #${user.id}`;
}

/** The login name under the display name, unless it only repeats it. */
export function userLogin(user: Pick<WpUser, "id" | "name" | "slug" | "username">): string | null {
  const login = user.username?.trim() || user.slug?.trim() || "";
  return login && login !== userName(user) ? login : null;
}

/** Roles as WordPress names them, title-cased; null when the answer did not carry roles. */
export function userRoles(user: Pick<WpUser, "roles">): string | null {
  if (!user.roles) return null;
  return user.roles.length ? user.roles.map(roleName).join(", ") : "No role";
}

/**
 * One URL from `avatar_urls`, which holds one picture at several sizes (24, 48, 96 by default; the site may change
 * them): the smallest at least `size`, else the largest. Only http(s) URLs count.
 */
export function avatarFor(urls: Record<string, string> | undefined, size: number): string | null {
  const sized = Object.entries(urls ?? {})
    .map(([key, url]) => [Number(key), url] as const)
    .filter(([key, url]) => Number.isFinite(key) && key > 0 && /^https?:\/\//i.test(url))
    .sort(([a], [b]) => a - b);
  return (sized.find(([key]) => key >= size) ?? sized.at(-1))?.[1] ?? null;
}

/** Capabilities split as WordPress reports them: granted (true) and explicitly denied (false), each sorted. */
export function capabilityLists(user: Pick<WpUser, "capabilities">): {granted: string[]; denied: string[]} | null {
  if (!user.capabilities || typeof user.capabilities !== "object") return null;
  const entries = Object.entries(user.capabilities).sort(([a], [b]) => a.localeCompare(b));
  return {granted: entries.filter(([, on]) => on === true).map(([name]) => name),
    denied: entries.filter(([, on]) => on === false).map(([name]) => name)};
}

/** A WordPress locale (ko_KR) as a language name, with the code kept; the code alone when the name is unknown. */
export function localeName(locale: string | undefined, display = "en"): string | null {
  const code = locale?.trim();
  if (!code) return null;
  try {
    const name = new Intl.DisplayNames([display], {type: "language"}).of(code.replace(/_/g, "-"));
    return name && name !== code.replace(/_/g, "-") ? `${name} (${code})` : code;
  } catch { return code; }
}
