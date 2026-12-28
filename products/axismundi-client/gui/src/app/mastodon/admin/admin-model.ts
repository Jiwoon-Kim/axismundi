import type { MastodonSummary } from "../mastodon-model";

/** `mastodon_admin_*` as `src-tauri/src/mastodon.rs` sends them (core `mastodon_admin`). */
export interface Page<T> {
  items: T[];
  /** max_id of the next page, when there is more. */
  next: string | null;
}

export interface AccountRef {id: string; acct: string; displayName: string; avatar: string | null}

export interface AdminAccount {
  id: string;
  username: string;
  /** null for a local account. */
  domain: string | null;
  account: AccountRef;
  url: string | null;
  email: string | null;
  ip: string | null;
  locale: string | null;
  createdAt: string;
  role: string | null;
  confirmed: boolean;
  approved: boolean;
  disabled: boolean;
  silenced: boolean;
  suspended: boolean;
  sensitized: boolean;
  statusesCount: number;
  followersCount: number;
  followingCount: number;
  note: string;
  inviteRequest: string | null;
}

export interface ReportedStatus {id: string; text: string; url: string | null; createdAt: string; spoiler: string; media: number}

export interface AdminReport {
  id: string;
  category: string;
  comment: string;
  actionTaken: boolean;
  actionTakenAt: string | null;
  forwarded: boolean;
  createdAt: string;
  updatedAt: string;
  reporter: AccountRef;
  target: AccountRef;
  assigned: AccountRef | null;
  statuses: ReportedStatus[];
  rules: string[];
}

/** A failed request: the status when the server answered, so only a refused area closes. */
export interface AdminError {status: number | null; message: string}

export type Area = "reports" | "accounts";

/** The role permission each area needs (Mastodon's UserRole flags); administrator allows all. */
const AREA_PERMISSION: Record<Area, string> = {reports: "manage_reports", accounts: "manage_users"};
/** The scope each area's routes take, besides admin:read which covers both. */
const AREA_SCOPE: Record<Area, string> = {reports: "admin:read:reports", accounts: "admin:read:accounts"};

/**
 * Management areas: `offered` where the role allows the area, `open` where the token's scopes also do
 * (admin:read, or the area's own admin:read:… scope). This only decides the menu; the server still
 * answers each request, and a 403 closes that area alone.
 */
export interface AreaAccess {
  area: Area;
  label: string;
  /** The account's role allows the area. */
  role: boolean;
  /** The token's scopes reach the area's routes. */
  scope: boolean;
}

const AREA_LABEL: Record<Area, string> = {reports: "Reports", accounts: "Accounts"};

/** Each management area with what allows it, for Connections › Access: both are needed. */
export function areaAccess(summary: MastodonSummary): AreaAccess[] {
  const names = summary.me.role?.permissionNames ?? [];
  const scopes = summary.me.grantedScopes;
  return (Object.keys(AREA_PERMISSION) as Area[]).map(area => ({area, label: AREA_LABEL[area],
    role: names.includes("administrator") || names.includes(AREA_PERMISSION[area]),
    scope: scopes.includes("admin:read") || scopes.includes(AREA_SCOPE[area])}));
}

export function areas(summary: MastodonSummary): {offered: Area[]; open: Area[]} {
  const names = summary.me.role?.permissionNames ?? [];
  const offered = (Object.keys(AREA_PERMISSION) as Area[])
    .filter(area => names.includes("administrator") || names.includes(AREA_PERMISSION[area]));
  const scopes = summary.me.grantedScopes;
  const open = offered.filter(area => scopes.includes("admin:read") || scopes.includes(AREA_SCOPE[area]));
  return {offered, open};
}

/** What a failed request means for its area. */
/** Said when this sign-in no longer opens an area (its scopes or the role changed), without asking the server. */
export function closedText(area: string): string {
  return `This sign-in cannot open ${area}: its scopes or the account's role do not allow it. Change access in Settings › Connections.`;
}

export function errorText(error: unknown, area: string): string {
  const failure = error as Partial<AdminError> | null;
  // A 403 does not say which one refused: the token's scopes or the account's role.
  if (failure?.status === 403) return `The server refused ${area}: this sign-in's scopes or the account's role do not allow it.`;
  if (failure?.status === 401) return "Sign-in required. Sign in again in Settings › Connections.";
  return String(failure?.message ?? error);
}

/** The account's state, most restrictive first, as Mastodon's moderation list labels it. */
export function accountState(account: AdminAccount): string {
  if (account.suspended) return "Suspended";
  if (account.disabled) return "Disabled";
  if (account.silenced) return "Limited";
  if (!account.approved) return "Pending";
  if (!account.confirmed) return "Unconfirmed";
  return "Active";
}

export function accountName(account: AccountRef): string {
  return account.displayName || account.acct;
}

/** "@alice" for a local account, "@bob@remote.example" for a remote one. */
export function handle(account: AdminAccount): string {
  return account.domain ? `@${account.username}@${account.domain}` : `@${account.username}`;
}

const CATEGORIES: Record<string, string> = {spam: "Spam", legal: "Legal", violation: "Rule violation", other: "Other"};

export function categoryLabel(category: string): string {
  return CATEGORIES[category] ?? category;
}

/** A date as the reader's locale writes it; the server's text when it does not parse. */
export function dateLabel(value: string | null): string {
  if (!value) return "";
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString();
}
