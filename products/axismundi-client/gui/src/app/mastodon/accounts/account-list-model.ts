import type { MastodonAuthor, MastodonProfile } from "../timeline/timeline-model";

/** Which list of an account: the IPC's `which`. */
export type Follows = "followers" | "following";

/** One row of an account list (`ListedAccount` in the Tauri layer). */
export type MastodonListedAccount = {
  account: MastodonAuthor;
  statusesCount: number;
  /** A date, `YYYY-MM-DD`; null when the account has not posted. */
  lastStatusAt: string | null;
  /** The first verified profile field's value (HTML, a link). */
  verified: string | null;
};

export type MastodonAccountPage = {items: MastodonListedAccount[]; next: string | null};

export type MastodonRelationship = {id: string; following: boolean; requested: boolean; followedBy: boolean; blockedBy: boolean};

/** Mastodon web's titles (followers.title, following.title): the list of who follows {name} is "Following {name}". */
export const FOLLOWS_TITLE: Record<Follows, string> = {followers: "Following", following: "Followed by"};

/** account_list_total: "{total, plural, one {# account} other {# accounts}}", drawn only when the total is not 0. */
export function accountsTotal(total: number): string {
  return `${total} ${total === 1 ? "account" : "accounts"}`;
}

/** The empty text when nothing stands in the way (account.followers.empty, account.follows.empty). */
export const FOLLOWS_EMPTY: Record<Follows, string> = {
  followers: "No one follows this user yet.",
  following: "This user doesn't follow anyone yet.",
};

/** Mastodon web's RemoteHint for each list: the server shows only what it knows of a remote account's follows. */
export const FOLLOWS_REMOTE: Record<Follows, {message: string; label: string}> = {
  followers: {message: "Followers for this profile may be missing.", label: "See more followers on"},
  following: {message: "Follows for this profile may be missing.", label: "See more follows on"},
};

/** The footer when the account hides its lists and only the signed-in account is shown (followers/following index.tsx). */
export const FOLLOWS_HIDDEN_OTHERS: Record<Follows, string> = {
  followers: "This user has chosen to not make their other followers visible",
  following: "This user has chosen to not make the rest of who they follow visible",
};

/** The domain of a remote account's `acct`; null for a local one. */
export function remoteDomain(acct: string): string | null {
  const at = acct.indexOf("@");
  return at < 0 ? null : acct.slice(at + 1);
}

/**
 * Why Mastodon web shows no rows (features/followers/components/empty.tsx, useAccountVisibility), in its order:
 * suspended, then hidden (limited by moderators, unless the signed-in account follows it, asked to, is it, or chose
 * "Show profile anyway"), then blocked by it. Any of these empties the list whatever the server sent.
 */
export type ListBlock = "suspended" | "hidden" | "blocked" | null;

export function listBlock(profile: MastodonProfile, relationship: MastodonRelationship | null, me: string | null,
  revealed: boolean): ListBlock {
  if (profile.suspended) return "suspended";
  const followingOrRequested = !!relationship && (relationship.following || relationship.requested);
  if (profile.limited && !revealed && profile.id !== me && !followingOrRequested) return "hidden";
  if (relationship?.blockedBy) return "blocked";
  return null;
}

/**
 * The rows as Mastodon web lays them out (selectUserListWithoutMe, then `prependAccountId`): the signed-in account
 * is put first when the relationship says it belongs there (it follows the profile, on Followers; the profile follows
 * it, on Following), so it shows even when the profile hides its lists, and is then not shown twice.
 *
 * Mastodon web always holds the relationship and so always moves the row. Here the relationship (or one's own
 * profile) may not have been read: until the row to put first is at hand, the server's own row stays where it is.
 */
export function withMeFirst(items: readonly MastodonListedAccount[], me: string | null, mine: MastodonListedAccount | null):
  MastodonListedAccount[] {
  if (!mine || me === null) return [...items];
  return [mine, ...items.filter(row => row.account.id !== me)];
}

/** Whether the signed-in account belongs first in this list, from its relationship to the profile. */
export function meBelongs(which: Follows, relationship: MastodonRelationship | null): boolean {
  if (!relationship) return false;
  return which === "followers" ? relationship.following : relationship.followedBy;
}

/** A profile as a list row: for the signed-in account put first, from its own profile. */
export function listedFromProfile(profile: MastodonProfile): MastodonListedAccount {
  return {
    account: {
      id: profile.id, acct: profile.acct, username: profile.username, displayName: profile.displayName,
      avatar: profile.avatar, url: profile.url, bot: profile.bot, followersCount: profile.followersCount, emojis: profile.emojis,
    },
    statusesCount: profile.statusesCount,
    lastStatusAt: profile.lastStatusAt,
    verified: profile.fields.find(field => field.verifiedAt)?.value ?? null,
  };
}

const DAY = 24 * 60 * 60 * 1000;

/**
 * "Last active" as Mastodon web's RelativeTimestamp `long` reads a date without a time (utils/time.ts formatTime):
 * "today" on the same UTC day, "N days ago" up to a week, then the date ("Dec 3", the year added when it is another).
 * A date in the future reads as now does.
 */
export function lastActive(date: string | null, now: number = Date.now()): string {
  if (!date) return "-";
  const ts = Math.min(Date.parse(date), now);
  if (Number.isNaN(ts)) return "-";
  if (new Date(ts).toISOString().slice(0, 10) === new Date(now).toISOString().slice(0, 10)) return "today";
  const delta = now - ts;
  if (delta < DAY) {
    const hours = Math.floor(delta / (60 * 60 * 1000));
    return `${hours} ${hours === 1 ? "hour" : "hours"} ago`;
  }
  const days = Math.floor(delta / DAY);
  if (days > 7) {
    // As Mastodon web's intl.formatDate: in the reader's own time zone.
    const sameYear = new Date(ts).getFullYear() === new Date(now).getFullYear();
    return new Date(ts).toLocaleDateString("en", {month: "short", day: "numeric", year: sameYear ? undefined : "numeric"});
  }
  return `${days} ${days === 1 ? "day" : "days"} ago`;
}
