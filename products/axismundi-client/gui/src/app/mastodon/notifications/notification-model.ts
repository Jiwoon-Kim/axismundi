import type { MastodonAuthor, MastodonPage, MastodonStatus } from "../timeline/timeline-model";

/** Mastodon web's quick filter without its advanced mode: All and Mentions. */
export type NotificationFilter = "all" | "mentions";

export type MastodonReport = {id: string; target: MastodonAuthor; category: string; statusCount: number};
export type MastodonSeverance = {kind: string; targetName: string; followersCount: number; followingCount: number};

/** One row of `mastodon_notifications`: a notification, or several of one type the server folded together. */
export type MastodonNotificationGroup = {
  key: string;
  kind: string;
  count: number;
  accounts: MastodonAuthor[];
  status: MastodonStatus | null;
  at: string | null;
  pageMaxId: string | null;
  report: MastodonReport | null;
  warningAction: string | null;
  severance: MastodonSeverance | null;
  annualYear: string | null;
  collectionName: string | null;
};

export type MastodonNotificationPage = MastodonPage<MastodonNotificationGroup>;

/**
 * How Mastodon web draws each type (notifications_v2/components): `status` shows the post itself under a one-line
 * header; `group` shows avatars, a sentence and a two-line preview of the post; `plain` shows the sentence alone;
 * `none` draws nothing: a notification about a post that did not come with it (removed, or hidden by the reader's
 * filters), as Mastodon web's NotificationWithStatus returns null. The row stays in the list.
 */
export type NotificationLayout = "status" | "group" | "plain" | "none";

const STATUS_KINDS = new Set(["mention", "quote", "status", "update", "quoted_update", "poll"]);
const GROUP_KINDS = new Set(["favourite", "reblog", "follow", "follow_request", "admin.sign_up", "admin.report", "added_to_collection", "collection_update"]);

export function notificationLayout(group: MastodonNotificationGroup): NotificationLayout {
  if (STATUS_KINDS.has(group.kind)) return group.status ? "status" : "none";
  return GROUP_KINDS.has(group.kind) ? "group" : "plain";
}

/**
 * How Mastodon web's older, ungrouped notification (features/notifications/components/notification.jsx) draws a
 * type, as it still does on a filtered sender's page: a mention is the post alone (`bare`); a follow or a follow
 * request is a header over the account row (`account`); a like or a boost is a header over the whole post (`status`).
 * The rest are drawn as the grouped list draws them.
 */
export type UngroupedLayout = NotificationLayout | "bare" | "account";

export function ungroupedLayout(group: MastodonNotificationGroup): UngroupedLayout {
  if (group.kind === "mention") return group.status ? "bare" : "none";
  if (group.kind === "follow" || group.kind === "follow_request") return group.accounts.length ? "account" : "none";
  if (group.kind === "favourite" || group.kind === "reblog") return group.status ? "status" : "none";
  return notificationLayout(group);
}

/**
 * Mastodon web's ShortNumber: as is under 1,000, then K, M and B, with one decimal below 10K and 10M, cut, not
 * rounded (5,936 → 5.9K, 12,345 → 12K).
 */
export function shortNumber(n: number): string {
  const units: [number, string][] = [[1e9, "B"], [1e6, "M"], [1e3, "K"]];
  for (const [size, unit] of units) {
    if (n >= size && (unit !== "B" || n < 1e12)) {
      const digits = (unit === "K" && n < 1e4) || (unit === "M" && n < 1e7) ? 1 : 0;
      const value = Math.trunc((n / size) * 10 ** digits) / 10 ** digits;
      return `${value.toLocaleString("en", {maximumFractionDigits: digits})}${unit}`;
    }
  }
  return n.toLocaleString("en");
}

/** Mastodon web's FollowersCounter: "{counter} Follower" or "{counter} Followers". */
export function followersText(n: number): {counter: string; text: string} {
  return {counter: shortNumber(n), text: n === 1 ? " Follower" : " Followers"};
}

/** The Material Symbol for Mastodon web's icon of each type. */
export function notificationIcon(group: MastodonNotificationGroup, me: string | null): string {
  switch (group.kind) {
    case "favourite": return "favorite";
    case "reblog": return "repeat";
    case "follow": case "follow_request": case "admin.sign_up": return "person_add";
    case "mention": return group.status?.inReplyToAccountId === me && me !== null ? "reply" : "alternate_email";
    case "quote": return "format_quote";
    case "status": return "notifications_active";
    case "update": case "quoted_update": return "edit";
    case "poll": return "bar_chart";
    case "admin.report": return "flag";
    case "moderation_warning": return "gavel";
    case "severed_relationships": return "heart_broken";
    case "annual_report": return "celebration";
    case "added_to_collection": case "collection_update": return "collections_bookmark";
    default: return "notifications";
  }
}

/** A notification's sentence: the account it names first (shown as a profile link), then the rest of the sentence. */
export type NotificationLabel = {name: MastodonAuthor | null; text: string};

const others = (count: number) => `${count} ${count === 1 ? "other" : "others"}`;
/** "{name} liked your post" / "{name} and 2 others liked your post", Mastodon web's wording. */
const named = (group: MastodonNotificationGroup, rest: string): NotificationLabel => ({
  name: group.accounts[0] ?? null,
  text: group.count > 1 ? ` and ${others(group.count - 1)} ${rest}` : ` ${rest}`,
});

const CATEGORY: Record<string, string> = {other: "other", spam: "spam", legal: "illegal content", violation: "rule violation"};

const WARNING: Record<string, string> = {
  none: "Your account has received a moderation warning.",
  disable: "Your account has been disabled.",
  mark_statuses_as_sensitive: "Some of your posts have been marked as sensitive.",
  delete_statuses: "Some of your posts have been removed.",
  sensitive: "Your posts will be marked as sensitive from now on.",
  silence: "Your account has been limited.",
  suspend: "Your account has been suspended.",
};

/** Mastodon web's label for each type (en.json, notification.*). `me` is the signed-in account; `domain` its server. */
export function notificationLabel(group: MastodonNotificationGroup, me: string | null, domain: string): NotificationLabel {
  const status = group.status;
  const direct = status?.visibility === "direct";
  const plain = (text: string): NotificationLabel => ({name: null, text});
  switch (group.kind) {
    case "favourite": return named(group, direct ? "liked your message" : "liked your post");
    case "reblog": return named(group, "boosted your post");
    case "follow": return named(group, "followed you");
    case "follow_request": return named(group, "has requested to follow you");
    case "admin.sign_up": return named(group, "signed up");
    case "mention": {
      const reply = me !== null && status?.inReplyToAccountId === me;
      return plain(reply && direct ? "Private reply" : reply ? "Reply" : direct ? "Message" : "Mention");
    }
    case "quote": return named(group, "quoted your post");
    case "status": return named(group, "just posted");
    case "update": return named(group, "edited a post");
    case "quoted_update": return named(group, "edited a post you have quoted");
    case "poll": return plain(group.accounts[0]?.id === me && me !== null ? "Your poll has ended" : "A poll you voted in has ended");
    case "admin.report": {
      const report = group.report;
      if (!report) return named(group, "reported an account");
      const what = report.statusCount > 0
        ? `reported ${report.statusCount === 1 ? "one post" : `${report.statusCount} posts`} from ${report.target.acct}`
        : `reported ${report.target.acct}`;
      return {name: group.accounts[0] ?? null,
        text: ` ${what}${report.category === "other" ? "" : ` for ${CATEGORY[report.category] ?? report.category}`}`};
    }
    case "moderation_warning": return plain(WARNING[group.warningAction ?? "none"] ?? WARNING["none"]!);
    case "severed_relationships": {
      const event = group.severance;
      if (!event) return plain("Some of your follow relationships ended.");
      const accounts = (n: number) => `${n} ${n === 1 ? "account" : "accounts"}`;
      if (event.kind === "account_suspension") {
        return plain(`An admin from ${domain} has suspended ${event.targetName}, which means you can no longer receive updates from them or interact with them.`);
      }
      if (event.kind === "user_domain_block") {
        return plain(`You have blocked ${event.targetName}, removing ${event.followersCount} of your followers and ${accounts(event.followingCount)} you follow.`);
      }
      return plain(`An admin from ${domain} has blocked ${event.targetName}, including ${event.followersCount} of your followers and ${accounts(event.followingCount)} you follow.`);
    }
    case "annual_report":
      return plain(`Your ${group.annualYear ?? ""} #Wrapstodon awaits! Unveil your year's highlights and memorable moments on Mastodon!`);
    case "added_to_collection": return named(group, "added you to a collection");
    case "collection_update": return named(group, "edited a collection you’re in");
    // NON-STANDARD: Mastodon web draws nothing for a type it does not know. Here the row stays, by its type's
    // name, so a page never looks shorter than the server's answer.
    default: return {name: group.accounts[0] ?? null, text: ` (${group.kind})`};
  }
}

/** Mastodon web shows at most 8 avatars over a group. */
export const GROUP_AVATARS = 8;

/** The filter this device last read, Mastodon's "All" until one is chosen. */
export function storedFilter(value: string | null): NotificationFilter {
  return value === "mentions" ? "mentions" : "all";
}

/** `mastodon_notifications_unread`: the server's count of groups above the read marker, and that marker. */
export type MastodonUnread = {count: number; marker: string | null};

/**
 * Above the read marker, as Mastodon web marks a row unread (`page_max_id` newer than the marker). No marker on the
 * account reads as Mastodon's "0": everything is unread.
 */
// Snowflake ids order by length, then by digits (as timeline-model's compareIds; kept here so this file imports
// only types and its spec runs under plain Node).
function compareIds(a: string, b: string): number {
  return a.length - b.length || (a < b ? -1 : a > b ? 1 : 0);
}

export function isUnread(group: MastodonNotificationGroup, marker: string | null): boolean {
  return group.pageMaxId !== null && compareIds(group.pageMaxId, marker ?? "0") > 0;
}

/** Mastodon web's "{count} unread": the rows shown that are above the marker. */
export function unreadShown(items: readonly MastodonNotificationGroup[], marker: string | null): number {
  return items.filter(group => isUnread(group, marker)).length;
}

/** Mastodon web's counters: past 99, "99+". */
export function capped(count: number): string {
  return count > 99 ? "99+" : String(count);
}

export type PolicyValue = "accept" | "filter" | "drop";
export type PolicyField = "for_not_following" | "for_not_followers" | "for_new_accounts" | "for_private_mentions" | "for_limited_accounts" | "for_bots";

/** `mastodon_notification_policy`: the account's notification policy on the server. */
export type MastodonNotificationPolicy = {
  forNotFollowing: PolicyValue;
  forNotFollowers: PolicyValue;
  forNewAccounts: PolicyValue;
  forPrivateMentions: PolicyValue;
  forLimitedAccounts: PolicyValue;
  forBots: PolicyValue;
  pendingRequestsCount: number;
  pendingNotificationsCount: number;
};

type PolicyKey = Exclude<keyof MastodonNotificationPolicy, "pendingRequestsCount" | "pendingNotificationsCount">;

/** Mastodon web's policy controls (policy_controls.tsx), in its order and words. */
export const POLICY_ROWS: {field: PolicyField; key: PolicyKey; title: string; hint: string; ignore: string}[] = [
  {field: "for_not_following", key: "forNotFollowing", title: "People you don't follow", hint: "Until you manually approve them",
    ignore: "Ignore notifications from people you don't follow?"},
  {field: "for_not_followers", key: "forNotFollowers", title: "People not following you",
    hint: "Including people who have been following you fewer than 3 days", ignore: "Ignore notifications from people not following you?"},
  {field: "for_new_accounts", key: "forNewAccounts", title: "New accounts", hint: "Created within the past 30 days",
    ignore: "Ignore notifications from new accounts?"},
  {field: "for_private_mentions", key: "forPrivateMentions", title: "Unsolicited messages",
    hint: "Filtered unless it's in reply to your own mention or if you follow the sender", ignore: "Ignore notifications for unsolicited messages?"},
  {field: "for_limited_accounts", key: "forLimitedAccounts", title: "Moderated accounts", hint: "Limited by server moderators",
    ignore: "Ignore notifications from moderated accounts?"},
  {field: "for_bots", key: "forBots", title: "Bots", hint: "Accounts marked as automated", ignore: "Ignore notifications from bots?"},
];

export const POLICY_OPTIONS: {value: PolicyValue; text: string; meta: string}[] = [
  {value: "accept", text: "Accept", meta: "Show in notifications"},
  {value: "filter", text: "Filter", meta: "Send to filtered notifications inbox"},
  {value: "drop", text: "Ignore", meta: "Send to the void, never to be seen again"},
];

/** One sender in the filtered inbox (`mastodon_notification_requests`). */
export type MastodonNotificationRequest = {id: string; account: MastodonAuthor; limited: boolean; count: number; lastStatus: MastodonStatus | null};
export type MastodonRequestPage = MastodonPage<MastodonNotificationRequest>;

/** "From {count, plural, =0 {no one} one {one person} other {# people}} you may know" */
export function pendingFrom(count: number): string {
  return `From ${count === 0 ? "no one" : count === 1 ? "one person" : `${count} people`} you may know`;
}

/**
 * Which answer about one piece of server state may still be shown. A read takes a ticket when it is sent; a write
 * moves the counter when it is sent and again when its answer arrives (and that answer is shown). An answer whose
 * ticket is no longer the last is dropped: a read sent before a write, or a read overtaken by a later read, cannot
 * put back what the write replaced.
 */
export class Latest {
  private count = 0;
  /** A ticket for a read (or a write) being sent now. */
  take(): number { return ++this.count; }
  /** Whether the answer for this ticket is still the newest word. */
  holds(ticket: number): boolean { return ticket === this.count; }
}

/**
 * Asks the server whether accepted requests have been merged until it says so, at most `tries` times, `wait` apart.
 * Mastodon web hears of the merge by streaming (`notifications_merged`) and leaves polling as a TODO; without
 * streaming this asks `/api/v1/notifications/requests/merged`. Resolves true once merged, false if it never was in
 * time or `gone()` (another connection, a newer wait) says the answer no longer matters. A failed ask counts as a try.
 */
export async function waitMerged(ask: () => Promise<boolean>, sleep: (ms: number) => Promise<void>,
  gone: () => boolean, tries = 20, wait = 1500): Promise<boolean> {
  for (let attempt = 0; attempt < tries; attempt++) {
    if (gone()) return false;
    const merged = await ask().catch(() => false);
    if (gone()) return false;
    if (merged) return true;
    await sleep(wait);
  }
  return false;
}
