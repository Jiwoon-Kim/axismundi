import type { MastodonStatus } from "../timeline/timeline-model";

/** Which of the signed-in account's own lists: the IPC's `which`. */
export type Saved = "bookmarks" | "favourites";

export type MastodonSavedPage = {items: MastodonStatus[]; next: string | null};

/**
 * Mastodon web's titles and empty texts (features/bookmarked_statuses, features/favourited_statuses): the 5.0.4
 * navigation names them Saved Posts and Liked Posts.
 */
export const SAVED_TEXT: Record<Saved, {title: string; empty: string}> = {
  bookmarks: {title: "Saved Posts", empty: "You don't have any bookmarked posts yet. When you bookmark one, it will show up here."},
  favourites: {title: "Liked Posts", empty: "You don't have any liked posts yet. When you like one, it will show up here."},
};
