// Misskey API shapes as the Tauri side serializes them (src-tauri/src/misskey.rs), and the labels the
// connection screens make from them. Angular-free so `node --test` checks it against the fixture.

export interface MisskeyInstance {
  base: string;
  name: string | null;
  version: string;
  /** `features.miauth` in `/api/meta`. */
  miauth: boolean;
}

export interface MisskeyRole {
  id: string;
  name: string;
  color: string | null;
  isAdministrator: boolean;
  isModerator: boolean;
}

export interface MisskeyMe {
  id: string;
  username: string;
  handle: string;
  name: string | null;
  avatarUrl: string | null;
  isAdmin: boolean;
  isModerator: boolean;
  roles: MisskeyRole[];
  /** What applies to the account after the base policy and its roles are combined. */
  policies: Record<string, unknown> | null;
  /** The permissions the token was made with (MiAuth shows them and offers no way to drop one). */
  permissions: string[];
}

export interface MisskeySummary {
  instance: MisskeyInstance;
  me: MisskeyMe;
  verifiedAgainst: string;
}

/** One name from `/api/endpoints`; `used` when this app calls it. */
export interface MisskeyRoute { name: string; used: boolean }

export function instanceLabel(instance: MisskeyInstance): string {
  return `${instance.name || new URL(instance.base).host} · Misskey ${instance.version}${instance.miauth ? "" : " · no MiAuth, cannot sign in"}`;
}

/**
 * The account flags and its roles, kept apart: an administrator flag with no role is "Administrator
 * (no role)", a role is named as the server names it.
 */
export function accountLabel(me: MisskeyMe): string {
  const flag = me.isAdmin ? "Administrator" : me.isModerator ? "Moderator" : "User";
  const roles = me.roles.map(role => role.name).filter(Boolean);
  return roles.length ? `${flag} · roles ${roles.join(", ")}` : `${flag} (no role)`;
}

export function versionNote(summary: MisskeySummary): string {
  return summary.instance.version === summary.verifiedAgainst
    ? `Checked against Misskey ${summary.verifiedAgainst}`
    : `This app was checked against Misskey ${summary.verifiedAgainst}; this server runs ${summary.instance.version}`;
}

export type RouteShow = "all" | "used";

export interface RouteGroup { group: string; routes: MisskeyRoute[] }

/**
 * Endpoints grouped by their first path segment (`notes/timeline` → `notes`; a bare name such as `i`
 * is its own group), filtered by name. Groups and names keep the server's alphabetical order.
 */
export function routeGroups(routes: readonly MisskeyRoute[], filter: string, show: RouteShow): RouteGroup[] {
  const needle = filter.trim().toLowerCase();
  const groups = new Map<string, MisskeyRoute[]>();
  for (const route of routes) {
    if (show === "used" && !route.used) continue;
    if (needle && !route.name.toLowerCase().includes(needle)) continue;
    const group = route.name.split("/")[0];
    groups.set(group, [...(groups.get(group) ?? []), route]);
  }
  return [...groups].sort(([a], [b]) => a.localeCompare(b)).map(([group, routes]) => ({group, routes}));
}

/** Policy entries as rows, in the server's key order. */
export function policyRows(policies: Record<string, unknown> | null): {key: string; value: string}[] {
  return Object.entries(policies ?? {}).map(([key, value]) => ({key, value: typeof value === "object" ? JSON.stringify(value) : String(value)}));
}

/**
 * What this app has seen an endpoint answer, and nothing more. `i` answered with this token at sign-in
 * (the connection exists because it did); `meta` and `endpoints` answered without one when this list
 * was fetched. Anything else is unconfirmed: being listed, or the account being an administrator, does
 * not say the token may call it, and nothing is called to find out.
 */
export function evidence(name: string): string {
  if (name === "i") return "Answered with this token";
  if (name === "meta" || name === "endpoints") return "Answered without a token";
  return "Unconfirmed";
}
