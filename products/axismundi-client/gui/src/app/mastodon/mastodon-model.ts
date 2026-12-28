/** The Mastodon API connection, as `src-tauri/src/mastodon.rs` sends it (`Connected.mastodon`). */
export interface MastodonInstance {
  base: string;
  domain: string;
  title: string;
  version: string;
  /** `api_versions.mastodon`; null before Mastodon 4.3. */
  apiVersion: number | null;
  endpoints: {authorization: string; token: string; revocation: string | null; pkceS256: boolean; scopesSupported: string[]};
}

export interface MastodonRole {
  id: string;
  name: string;
  /** The bitmask as Mastodon sends it, a decimal string. */
  permissions: string;
  permissionNames: string[];
}

export interface MastodonMe {
  id: string;
  acct: string;
  handle: string;
  displayName: string;
  url: string | null;
  avatar: string | null;
  role: MastodonRole | null;
  /** What `/oauth/token/info` says this token carries. */
  grantedScopes: string[];
  createdAt: string | null;
  /** The bio as text. */
  note: string;
  locked: boolean;
  bot: boolean;
  statusesCount: number;
  followersCount: number;
  followingCount: number;
  fields: {name: string; value: string; verifiedAt: string | null}[];
  /** Posting defaults from `source`. */
  privacy: string | null;
  sensitive: boolean;
  language: string | null;
}

export interface MastodonSummary {
  instance: MastodonInstance;
  me: MastodonMe;
  /** The Mastodon version this client was checked against. */
  verifiedAgainst: string;
  /** The oldest Mastodon release this client supports. */
  minimumSupported: string;
}

/** Role permissions that open a read-only management area. */
export const MANAGEMENT_PERMISSIONS = ["administrator", "view_dashboard", "manage_reports", "manage_users"] as const;

/**
 * Whether management can show: the role must allow it and the token must carry `admin:read`.
 * `needs-scope` is the case where re-authorizing with more scopes would open it; the server's
 * answers still decide each area.
 */
export function management(summary: MastodonSummary): "open" | "needs-scope" | "none" {
  const names = summary.me.role?.permissionNames ?? [];
  if (!MANAGEMENT_PERMISSIONS.some(name => names.includes(name))) return "none";
  const scopes = summary.me.grantedScopes;
  return scopes.some(scope => scope === "admin:read" || scope.startsWith("admin:read:")) ? "open" : "needs-scope";
}

/** "Mastodon 5.0.4" and, when it differs, the version this client was checked against. */
export function versionLabel(summary: MastodonSummary): string {
  const server = `Mastodon API · ${summary.instance.version}`;
  return summary.instance.version === summary.verifiedAgainst ? server : `${server} · checked against ${summary.verifiedAgainst}`;
}

/**
 * Whether the server reports a release older than the supported minimum. Only the leading
 * numbers count ("5.0.4+glitch" is 5.0.4); a version that does not start with them is not judged.
 */
export function belowMinimum(summary: MastodonSummary): boolean {
  const parts = (version: string) => /^(\d+)\.(\d+)\.(\d+)/.exec(version)?.slice(1).map(Number) ?? null;
  const server = parts(summary.instance.version), minimum = parts(summary.minimumSupported);
  if (!server || !minimum) return false;
  for (let i = 0; i < 3; i++) if (server[i] !== minimum[i]) return server[i]! < minimum[i]!;
  return false;
}

/** The role's name, or "No role" for the everyone role Mastodon sends with an empty name. */
export function roleLabel(summary: MastodonSummary): string {
  return summary.me.role?.name || "No role";
}

/** `mastodon_routes`: the route catalogue of one verified Mastodon release. */
export interface MastodonCatalogue {
  software: string;
  version: string;
  routes: MastodonRoute[];
  scopes: MastodonScope[];
}

/** A scope the server knows, with its authorization page's description. */
export interface MastodonScope {
  name: string;
  description: string;
  /** Registered by this app, so a sign-in can ask for it. */
  requestable: boolean;
}

/**
 * The scopes to ask for: what the token should carry after the next approval. `read` always: the
 * connection reads the account with it. Sorted, so two choices compare as strings. Rust checks the
 * request again against what the app registered.
 */
export function normalizeScopes(chosen: readonly string[]): string[] {
  return [...new Set([...chosen, "read"])].sort();
}

/** One column of the scope form, in server order. */
export type ScopeColumn = MastodonScope[];

/**
 * Read and write each fill their own two-column section. Profile sits between them;
 * admin:read and admin:write are paired below the other standalone scopes.
 */
export function scopeSections(scopes: readonly MastodonScope[]): ScopeColumn[][] {
  const under = (top: string) => scopes.filter(scope => scope.name === top || scope.name.startsWith(`${top}:`));
  const paired = new Set(["read", "write", "admin:read", "admin:write"].flatMap(top => under(top).map(scope => scope.name)));
  const split = (group: ScopeColumn): ScopeColumn[] => {
    const middle = Math.ceil(group.length / 2);
    return [group.slice(0, middle), group.slice(middle)];
  };
  const sections: ScopeColumn[][] = [
    split(under("read")),
    [scopes.filter(scope => scope.name === "profile")],
    split(under("write")),
    [scopes.filter(scope => scope.name !== "profile" && !paired.has(scope.name))],
    [under("admin:read"), under("admin:write")],
  ];
  return sections.map(columns => columns.filter(column => column.length)).filter(columns => columns.length);
}
export interface MastodonRoute {
  /** One method, or several joined with "|". */
  method: string;
  path: string;
  /** Rails controller#action; empty for a redirect. */
  action: string;
  inApp: boolean;
}

export type RouteShow = "all" | "in-app" | "not-in-app";

/** The catalogue rows a filter and a status choice leave. */
export function routeRows(catalogue: MastodonCatalogue, filter: string, show: RouteShow): MastodonRoute[] {
  const text = filter.trim().toLowerCase();
  return catalogue.routes.filter(route =>
    (show === "all" || (show === "in-app") === route.inApp)
    && (!text || route.path.toLowerCase().includes(text) || route.method.toLowerCase().includes(text) || route.action.includes(text)));
}

/**
 * What the catalogue is for this connection: the server's own release, or a reference list when the
 * server runs another version (or is another implementation of the same API).
 */
export function catalogueNote(summary: MastodonSummary, catalogue: MastodonCatalogue): string {
  return summary.instance.version === catalogue.version
    ? `Routes of Mastodon ${catalogue.version}, the version this server reports.`
    : `A Mastodon ${catalogue.version} reference list. This server reports ${summary.instance.version}, so its routes may differ.`;
}

/** Routes under /api/v1/admin or /api/v2/admin: they need admin scopes and a role that allows them. */
export function isAdminRoute(route: MastodonRoute): boolean {
  return /^\/api\/v\d+\/admin\//.test(route.path);
}
