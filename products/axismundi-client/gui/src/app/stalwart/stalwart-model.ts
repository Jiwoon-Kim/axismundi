// Stalwart's management extension over JMAP: the shapes the Tauri command returns and how they read.
// Angular-free so `node --test` checks them against stalwart.fixture.json.

/**
 * NON-STANDARD: Stalwart's vendor capability. Advertised to every user, so it opens the route, not the
 * sections. The route shows when the connection summary names a management Account (`stalwart_account`,
 * decided in core): a Session offering the capability only on shared Accounts gets no route.
 */
export const STALWART = "urn:stalwart:jmap";

/** The server's answer for one section: refused is a state to show, not an error. */
export type Section<T> =
  | ({kind: "allowed"} & T)
  | {kind: "forbidden"}
  | {kind: "failed"; error: string};

export interface Settings { description: string | null; locale: string | null; timeZone: string | null; encryptionAtRest: string | null }
export interface Permissions { mode: string | null; enabled: string[]; disabled: string[] }
export interface AccountRow {
  id: string; name: string; emailAddress: string | null; kind: string | null; description: string | null;
  roleKind: string | null; roleIds: string[]; permissions: Permissions; quotas: Record<string, number>;
  usedDiskQuota: number | null; memberGroupIds: string[]; aliases: string[]; createdAt: string | null; locale: string | null;
}
export interface RoleRow { id: string; description: string; roleIds: string[]; enabledPermissions: string[]; disabledPermissions: string[] }
/** One page of a list: `more` is true when another page exists, or may (no total and a full page). */
export interface Rows<T> { items: T[]; position: number; total: number | null; more: boolean }
export type Page = Section<Rows<AccountRow>> | Section<Rows<RoleRow>>;
export interface Overview {
  accountId: string;
  settings: Section<Settings>;
  accounts: Section<Rows<AccountRow>>;
  roles: Section<Rows<RoleRow>>;
}

/** The two areas of the route, as Stalwart's own web interface splits them. */
export type Area = "account" | "management";
export type View = "settings" | "accounts" | "roles";

export const views: Record<Area, {view: View; label: string; icon: string}[]> = {
  account: [{view: "settings", label: "Settings", icon: "settings"}],
  management: [
    {view: "accounts", label: "Accounts", icon: "group"},
    {view: "roles", label: "Roles", icon: "admin_panel_settings"},
  ],
};

/** A view is listed unless the server refused it; a failure stays listed so its error shows. */
export function offered(overview: Overview, view: View): boolean {
  return overview[view].kind !== "forbidden";
}

/** Areas with at least one view the user may open: a plain user gets only "account". */
export function areas(overview: Overview): Area[] {
  return (Object.keys(views) as Area[]).filter(area => views[area].some(entry => offered(overview, entry.view)));
}

/** Role names for ids, when the user may read roles; otherwise the id itself. */
export function roleName(overview: Overview, id: string): string {
  const roles = overview.roles;
  return roles.kind === "allowed" ? roles.items.find(role => role.id === id)?.description || id : id;
}

/** How an Account takes its roles, in words; Stalwart's `@type` names are kept beside them. */
export function rolesLabel(overview: Overview, account: AccountRow): string {
  if (account.roleKind === "Custom") return account.roleIds.map(id => roleName(overview, id)).join(", ") || "None";
  return account.roleKind ?? "—";
}

/** "1–100 of 342", or "101–200" when the server gave no total; never a cut page called the whole list. */
export function range(rows: Rows<unknown>): string {
  if (!rows.items.length) return rows.position ? `Nothing after ${rows.position}` : "";
  const span = `${rows.position + 1}–${rows.position + rows.items.length}`;
  if (rows.total !== null) return `${span} of ${rows.total}`;
  return rows.more ? `${span}, more may follow` : span;
}

const units = ["B", "KB", "MB", "GB", "TB"];
export function bytes(value: number | null): string {
  if (value === null) return "—";
  let n = value, unit = 0;
  while (n >= 1024 && unit < units.length - 1) { n /= 1024; unit++; }
  return `${unit ? n.toFixed(1) : n} ${units[unit]}`;
}
