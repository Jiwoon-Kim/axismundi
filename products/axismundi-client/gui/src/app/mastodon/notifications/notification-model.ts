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
    case "moderation_warning": return "warning";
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
