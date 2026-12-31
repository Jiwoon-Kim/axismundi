import type { MastodonStatus } from "./timeline-model.ts";

/**
 * A like's or a boost's answer, each kept apart: a like's answer says only what the like changed (`favourited` and
 * its count), a boost's only the boost, so one answer arriving after the other cannot undo it. `at` is when the
 * answer came (a monotonic clock), to tell it from a read of the post begun later.
 */
export type Answered = {
  like?: {favourited: boolean; favouritesCount: number; at: number};
  boost?: {reblogged: boolean; reblogsCount: number; at: number};
};

/**
 * Adds one write's answer to what this post already has. Only the action that was answered is taken from it: a like's
 * answer, the post as the server had it then, may still say `reblogged: false` for a boost answered before it.
 */
export function withAnswer(previous: Answered | undefined, flag: "favourited" | "reblogged", answer: MastodonStatus,
  at: number): Answered {
  return flag === "favourited"
    ? {...previous, like: {favourited: answer.favourited, favouritesCount: answer.favouritesCount, at}}
    : {...previous, boost: {reblogged: answer.reblogged, reblogsCount: answer.reblogsCount, at}};
}

/** A like or boost on its way: the flag it asked for, shown until the server answers (Mastodon web's *_REQUEST). */
export type Asked = Partial<Pick<MastodonStatus, "favourited" | "reblogged">>;

/**
 * The status as this screen shows it. An answer stands over a copy of the post read before it came (or of unknown
 * age); a copy read after it is newer and shows as read, so a refresh brings what changed elsewhere. A write on its
 * way stands over both, and, as Mastodon web's reducers, turns only the flag: the counts are the server's.
 */
export function interacted(status: MastodonStatus, answered: Answered | undefined, asked: Asked | undefined,
  readAt: number | undefined): MastodonStatus {
  const older = (at: number) => readAt === undefined || readAt < at;
  const like = answered?.like && older(answered.like.at) ? answered.like : undefined;
  const boost = answered?.boost && older(answered.boost.at) ? answered.boost : undefined;
  if (!like && !boost && !asked) return status;
  const shown = {...status};
  if (like) { shown.favourited = like.favourited; shown.favouritesCount = like.favouritesCount; }
  if (boost) { shown.reblogged = boost.reblogged; shown.reblogsCount = boost.reblogsCount; }
  return {...shown, ...asked};
}

export type BoostButton = {label: string; disabled: boolean; hint: string | null};

/**
 * Mastodon web's boostItemState: a boosted status offers "Unboost"; a public or unlisted one "Boost"; the account's
 * own followers-only post "Boost" to share again with its followers; anything else (another's followers-only post, a
 * direct one) cannot be boosted.
 */
export function boostButton(status: Pick<MastodonStatus, "reblogged" | "visibility" | "account">, me: string | null): BoostButton {
  if (status.reblogged) return {label: "Unboost", disabled: false, hint: null};
  if (status.visibility === "private" && me !== null && status.account.id === me) {
    return {label: "Boost", disabled: false, hint: "Share again with your followers"};
  }
  if (status.visibility === "public" || status.visibility === "unlisted") return {label: "Boost", disabled: false, hint: null};
  return {label: "Boost", disabled: true, hint: "This post cannot be boosted"};
}
