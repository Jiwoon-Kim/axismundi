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

/** The role's name, or "No role" for the everyone role Mastodon sends with an empty name. */
export function roleLabel(summary: MastodonSummary): string {
  return summary.me.role?.name || "No role";
}
