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
  return scopes.includes("admin:read") || scopes.includes("admin") ? "open" : "needs-scope";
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
