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

/** What Access offers (`misskey_access_catalogue`): the permission every connection keeps, the defaults and administration. */
export interface MisskeyAccessCatalogue { required: string; general: string[]; admin: string[] }

/** The list Change access asks for: `list` with the required permission, in the catalogue's order, nothing else. */
export function accessList(catalogue: MisskeyAccessCatalogue, list: readonly string[]): string[] {
  const picked = new Set([...list, catalogue.required]);
  return [...catalogue.general, ...catalogue.admin].filter(p => picked.has(p));
}

/**
 * What a Misskey API write rejects with (src-tauri `WriteFailure`). Only `token` is about the token's list; the others
 * (the account's roles, a suspension, a rate limit) do not change with another approval.
 */
export interface MisskeyWriteFailure {
  kind: "token" | "role" | "suspended" | "rateLimited" | "failed";
  message: string;
  permission?: string;
}

/**
 * A failed write, for a feature to show: its message, and whether Access is worth a look. Access is offered without
 * promising that approving again helps: the approval page may drop a name its Misskey version does not know.
 */
export function writeFailure(error: unknown): {message: string; access: boolean} {
  const failure = typeof error === "object" && error !== null && "kind" in error && "message" in error ? error as MisskeyWriteFailure : null;
  return failure ? {message: failure.message, access: failure.kind === "token"} : {message: String(error), access: false};
}

/** One column of Change access: a select-all checkbox over `list`. */
export interface MisskeyAccessColumn { title: "Read" | "Write"; list: string[] }
export interface MisskeyAccessSection { title: "General" | "Administration"; list: string[]; columns: MisskeyAccessColumn[] }

/**
 * Change access in Mastodon's shape: General and Administration, each as Read beside Write. Misskey has no umbrella
 * `read` or `write` (a token must hold the endpoint's `kind` exactly, ApiCallService), so the columns only pick many at
 * once; what is sent is still each name. A name is read or write by its prefix, as every Misskey permission is.
 */
export function accessSections(catalogue: MisskeyAccessCatalogue): MisskeyAccessSection[] {
  const columns = (list: readonly string[]): MisskeyAccessColumn[] => [
    {title: "Read", list: list.filter(p => p.startsWith("read:"))},
    {title: "Write", list: list.filter(p => p.startsWith("write:"))},
  ];
  return [
    {title: "General", list: catalogue.general, columns: columns(catalogue.general)},
    {title: "Administration", list: catalogue.admin, columns: columns(catalogue.admin)},
  ];
}

/** A group's select-all checkbox: all, none, or some (indeterminate) of its permissions asked. */
export function groupState(group: readonly string[], asking: readonly string[]): "all" | "some" | "none" {
  const n = group.filter(p => asking.includes(p)).length;
  return n === 0 ? "none" : n === group.length ? "all" : "some";
}

/** Selects or clears a whole group; the required permission stays. */
export function withGroup(catalogue: MisskeyAccessCatalogue, asking: readonly string[], group: readonly string[], on: boolean): string[] {
  return accessList(catalogue, on ? [...asking, ...group] : asking.filter(p => !group.includes(p)));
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

/** One endpoint as the server's `/api.json` documents it (src-tauri `misskey_api_document`). */
export interface MisskeyApiEndpoint {
  name: string;
  permission: string | null;
  credential: boolean;
  internal: boolean;
}
export interface MisskeyApiDocument { version: string | null; endpoints: MisskeyApiEndpoint[] }

/** `read:admin:roles` and the like: the administration permissions, each its own name. */
export const isAdminPermission = (name: string) => name.includes(":admin:");

export interface PermissionRow { name: string; asked: boolean; endpoints: MisskeyApiEndpoint[] }

export interface PermissionView {
  general: PermissionRow[];
  admin: PermissionRow[];
  /** Asked by this connection but required by no endpoint the server documents. */
  askedUnused: string[];
  /** Login required, no permission documented: Misskey refuses these to app tokens. */
  loginNoPermission: MisskeyApiEndpoint[];
  /** Neither login nor permission documented. */
  open: MisskeyApiEndpoint[];
  internal: MisskeyApiEndpoint[];
}

/**
 * The server's endpoints grouped by the permission each documents. Permissions are plain names:
 * Misskey compares them as strings, so `read:account` does not include `read:notifications`, and
 * there is no `read:admin` that holds `read:admin:roles`. Internal endpoints are listed apart even
 * when they document a permission.
 */
export function permissionView(document: MisskeyApiDocument, asked: readonly string[]): PermissionView {
  const byName = new Map<string, MisskeyApiEndpoint[]>();
  const view: PermissionView = {general: [], admin: [], askedUnused: [], loginNoPermission: [], open: [], internal: []};
  for (const endpoint of document.endpoints) {
    if (endpoint.internal) { view.internal.push(endpoint); continue; }
    if (endpoint.permission) byName.set(endpoint.permission, [...(byName.get(endpoint.permission) ?? []), endpoint]);
    else (endpoint.credential ? view.loginNoPermission : view.open).push(endpoint);
  }
  for (const [name, endpoints] of [...byName].sort(([a], [b]) => a.localeCompare(b))) {
    (isAdminPermission(name) ? view.admin : view.general).push({name, asked: asked.includes(name), endpoints});
  }
  view.askedUnused = asked.filter(name => !byName.has(name));
  return view;
}

/** The release whose `ApiCallService.checkAccess` the token rule was read from. */
export const RULE_READ_FROM = "2026.12.1";

/**
 * The app-token check in Misskey's source (`ApiCallService.checkAccess`, read on `RULE_READ_FROM`)
 * applied to what `endpoint` documents. A rule, not a call this app made, and only the token's part:
 * passing it is not permission to call, because role requirements (administrator, moderator, a role
 * policy) are checked too and are not documented. On any other version, or a fork, the rule is not
 * asserted.
 */
export function tokenRule(endpoint: MisskeyApiEndpoint, permissions: readonly string[], serverVersion: string): string {
  if (serverVersion !== RULE_READ_FROM) return "Unconfirmed on this version";
  if (endpoint.internal) return "Refused to app tokens (internal)";
  if (endpoint.permission) {
    return permissions.includes(endpoint.permission) ? "Scope check passes" : `Scope check fails: needs ${endpoint.permission}`;
  }
  return endpoint.credential ? "Refused to app tokens (login, no permission)" : "No scope check";
}

/** What the server documents for an endpoint, in a few words. */
export function documentedLabel(endpoint: MisskeyApiEndpoint | undefined): string {
  if (!endpoint) return "Not in /api.json";
  const login = endpoint.credential ? "Login" : "No login";
  return `${endpoint.permission ?? "No permission"} · ${login}${endpoint.internal ? " · Internal" : ""}`;
}
