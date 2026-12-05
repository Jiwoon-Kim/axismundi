// Users, read-only (docs/BRIEF-WP-REST-USERS-COMMENTS.md). Angular-free so `node --test` checks what a row and the
// reader show. A User is identified by its WordPress user id only: a matching name is never an ActivityPub Actor.

/** wp_users_list / wp_user_get (core/src/wordpress.rs). Fields after `link` arrive only with context=edit. */
export interface WpUser {
  id: number;
  name?: string;
  slug?: string;
  description?: string;
  url?: string;
  link?: string;
  avatar_urls?: Record<string, string>;
  username?: string;
  email?: string;
  roles?: string[];
  registered_date?: string;
}

/**
 * A page of users and the context it was read with. WordPress lists only authors of published posts unless the
 * signed-in user may list users (`view` then); `edit` is the full list with roles. Reported by Rust, never guessed here.
 */
export interface UserPage {
  items: WpUser[];
  total: number;
  totalPages: number;
  page: number;
  perPage: number;
  context: "view" | "edit";
}

export interface UsersView {search: string; page: number; perPage: number}

const MAX_PAGE = 1000;

/** The list's state from the URL: `search` and `page` (page 1 and an empty search are left out of the URL). */
export function readUsersView(get: (key: string) => string | null, perPage = 25): UsersView {
  const page = Number(get("page"));
  return {
    search: (get("search") ?? "").trim(),
    page: Number.isInteger(page) && page >= 1 && page <= MAX_PAGE ? page : 1,
    perPage,
  };
}

export function sameUsersView(a: UsersView, b: UsersView): boolean {
  return a.search === b.search && a.page === b.page && a.perPage === b.perPage;
}

export function usersViewParams(change: Partial<Pick<UsersView, "search" | "page">>): Record<string, string | null> {
  const params: Record<string, string | null> = {};
  if (change.search !== undefined) params["search"] = change.search.trim() || null;
  if (change.page !== undefined) params["page"] = change.page > 1 ? String(change.page) : null;
  return params;
}

/** The wp_users_list arguments for a view. */
export function usersRequest(view: UsersView): {page: number; perPage: number; query: {search?: string}} {
  return {page: view.page, perPage: view.perPage, query: view.search ? {search: view.search} : {}};
}

/** What the list covers, said once above it; null when it is every user. */
export function usersScopeNote(page: Pick<UserPage, "context"> | null): string | null {
  return page?.context === "view" ? "Only authors with published posts are listed for this account." : null;
}

/** The name a row and the reader show: name, then slug, then the id. */
export function userName(user: Pick<WpUser, "id" | "name" | "slug">): string {
  return user.name?.trim() || user.slug?.trim() || `User #${user.id}`;
}

/** Roles as WordPress names them, title-cased; null when the page did not carry roles (context=view). */
export function userRoles(user: Pick<WpUser, "roles">): string | null {
  if (!user.roles) return null;
  return user.roles.length ? user.roles.map(role => role.charAt(0).toUpperCase() + role.slice(1).replace(/_/g, " ")).join(", ")
    : "No role";
}
