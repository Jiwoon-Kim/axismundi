import { Service, computed, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { readStatuses } from "./interaction-store";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import type { Anchor } from "./scroll-anchor";
import type { Follows, MastodonAccountPage, MastodonListedAccount } from "../accounts/account-list-model";
import { RelationshipStore } from "../accounts/relationship-store";
import { DEFAULT_FILTER, type MastodonProfile, type MastodonProfilePage, type MastodonStatus, type ProfileFilter, type ProfileListKey,
  filterKey } from "./timeline-model";

/** One list of one profile: its posts as read so far, the cursor that continues exactly that list, and where the
 *  reader was. A list never borrows another's cursor: each combination of switches is its own query. */
export class ProfileList {
  readonly pinned = signal<MastodonStatus[]>([]);
  readonly items = signal<MastodonStatus[]>([]);
  readonly next = signal<string | null>(null);
  readonly loading = signal(false);
  readonly loaded = signal(false);
  readonly error = signal("");
  /** Pinned posts could not be read; the rest of the tab is shown anyway. */
  readonly pinnedError = signal(false);
  anchor: Anchor | null = null;
}

/** Who follows a profile, or whom it follows, as read so far. The relationships to its rows are the RelationshipStore's. */
export class FollowList {
  readonly items = signal<MastodonListedAccount[]>([]);
  readonly next = signal<string | null>(null);
  readonly loading = signal(false);
  readonly loaded = signal(false);
  readonly error = signal("");
  anchor: Anchor | null = null;
}

/** A profile as read, with its tabs. */
export class ProfileEntry {
  readonly profile = signal<MastodonProfile | null>(null);
  readonly error = signal("");
  readonly loading = signal(false);
  /** A follow or unfollow of this account answered while its profile was on its way: that answer may predate it. */
  recount = false;
  /** Made on first use, so a combination never opened costs nothing. */
  private readonly lists = new Map<ProfileListKey, ProfileList>();
  list(key: ProfileListKey): ProfileList {
    let list = this.lists.get(key);
    if (!list) this.lists.set(key, list = new ProfileList());
    return list;
  }
  /** Mastodon web's "Show profile anyway" for an account limited by moderators. */
  readonly revealed = signal(false);
  private readonly follows = new Map<Follows, FollowList>();
  /** The list if it was ever opened; nothing is made. */
  peekFollowList(which: Follows): FollowList | undefined {
    return this.follows.get(which);
  }
  followList(which: Follows): FollowList {
    let list = this.follows.get(which);
    if (!list) this.follows.set(which, list = new FollowList());
    return list;
  }
  constructor(readonly id: string) {}
}

/** How many profiles are kept for going back to; the oldest goes first. */
const KEPT = 8;

/**
 * Profiles of the shown Mastodon connection, the signed-in account's and anyone's, kept while a thread or another
 * profile is open so that going back finds the same posts at the same place. Read only; another connection starts over.
 */
@Service()
export class ProfileStore {
  private readonly server = inject(MastodonServer);
  private readonly relationships = inject(RelationshipStore);
  private readonly entries = new Map<string, ProfileEntry>();
  private loadedFor: number | null = null;
  private generation = 0;

  constructor() {
    effect(() => {
      const id = this.server.connectionId();
      untracked(() => this.settle(id));
    });
    this.relationships.onFollowChange((accountId, change) => this.count(accountId, change));
  }

  /**
   * A follow or unfollow from any screen, shown at once in what is kept (Mastodon web's accounts reducer): the
   * account's followers on its profile and on its rows in every kept list, and the signed-in account's following.
   * A profile read again later brings the server's own count.
   */
  private count(accountId: string, change: 1 | -1): void {
    const by = (n: number) => Math.max(0, n + change);
    const me = this.server.summary()?.me.id;
    for (const entry of this.entries.values()) {
      if (entry.loading() && (entry.id === accountId || entry.id === me)) entry.recount = true;
      const profile = entry.profile();
      if (profile?.id === accountId) entry.profile.set({...profile, followersCount: by(profile.followersCount)});
      else if (profile && profile.id === me) entry.profile.set({...profile, followingCount: by(profile.followingCount)});
      for (const which of ["followers", "following"] as const) {
        const list = entry.peekFollowList(which);
        if (list?.items().some(row => row.account.id === accountId)) {
          list.items.update(items => items.map(row => row.account.id !== accountId ? row
            : {...row, account: {...row.account, followersCount: by(row.account.followersCount)}}));
        }
      }
    }
  }

  private settle(id: number | null): void {
    if (id === this.loadedFor) return;
    this.loadedFor = id;
    this.generation++;
    this.entries.clear();
  }

  /** The profile's entry; `read` asks the server for it. Kept entries come back with their posts and place. */
  entry(accountId: string): ProfileEntry {
    const connectionId = this.server.connectionId();
    this.settle(connectionId);
    let entry = this.entries.get(accountId);
    if (entry) {
      this.entries.delete(accountId);
      this.entries.set(accountId, entry);
      return entry;
    }
    entry = new ProfileEntry(accountId);
    this.entries.set(accountId, entry);
    while (this.entries.size > KEPT) this.entries.delete(this.entries.keys().next().value!);
    return entry;
  }

  /** Reads the profile unless it is here or on its way: a failed read is tried again on the next visit or Try again. */
  read(entry: ProfileEntry): void {
    const connectionId = this.server.connectionId();
    if (connectionId === null || entry.profile() || entry.loading()) return;
    const generation = this.generation;
    entry.loading.set(true);
    entry.error.set("");
    entry.recount = false;
    void invoke<MastodonProfile>("mastodon_account", {connectionId, id: entry.id}).then(
      profile => { if (generation === this.generation && !entry.recount) entry.profile.set(profile); },
      error => { if (generation === this.generation) entry.error.set(errorText(error, "this profile")); },
    ).finally(() => {
      if (generation !== this.generation) return;
      entry.loading.set(false);
      // Its counts may be from before the follow: read it again, now that the server has it.
      if (entry.recount) this.read(entry);
    });
  }

  /**
   * Who follows the profile, or whom it follows: the first page unless it is here, or the next with `more`. Each
   * page's relationships are asked for in one request after it (the RelationshipStore's); if that fails the rows show
   * without them.
   */
  loadFollows(entry: ProfileEntry, which: Follows, more = false): void {
    const connectionId = this.server.connectionId(), list = entry.followList(which);
    if (connectionId === null || list.loading()) return;
    if (more ? list.next() === null : list.loaded()) return;
    const generation = this.generation;
    list.loading.set(true);
    list.error.set("");
    void invoke<MastodonAccountPage>("mastodon_account_follows", {connectionId, id: entry.id, which, maxId: more ? list.next() : null})
      .then(page => {
        if (generation !== this.generation) return;
        const known = new Set(list.items().map(row => row.account.id));
        const fresh = page.items.filter(row => !known.has(row.account.id));
        list.items.update(items => [...items, ...fresh]);
        list.next.set(page.next);
        list.loaded.set(true);
        this.relationships.want(fresh.map(row => row.account.id));
      }, error => {
        if (generation === this.generation) list.error.set(errorText(error, which === "followers" ? "followers" : "follows"));
      }).finally(() => { if (generation === this.generation) list.loading.set(false); });
  }

  /** The first page of a list unless it is here, or the next page with `more`. */
  load(entry: ProfileEntry, key: ProfileListKey, more = false): void {
    const connectionId = this.server.connectionId(), list = entry.list(key);
    if (connectionId === null || list.loading()) return;
    if (more ? list.next() === null : list.loaded()) return;
    const generation = this.generation;
    list.loading.set(true);
    list.error.set("");
    const tab = key === "media" ? "media" : "activity";
    const filter: ProfileFilter = {replies: key === "all" || key === "posts-and-replies", boosts: key === "all" || key === "posts-and-boosts"};
    void readStatuses(invoke<MastodonProfilePage>("mastodon_account_statuses", {connectionId, id: entry.id, tab, filter, maxId: more ? list.next() : null}))
      .then(page => {
        if (generation !== this.generation) return;
        if (!more) {
          list.pinned.set(page.pinned);
          list.pinnedError.set(page.pinnedError !== null);
        }
        const known = new Set(list.items().map(row => row.id));
        list.items.update(items => [...items, ...page.items.filter(row => !known.has(row.id))]);
        list.next.set(page.next);
        list.loaded.set(true);
      }, error => {
        if (generation === this.generation) list.error.set(errorText(error, "these posts"));
      }).finally(() => { if (generation === this.generation) list.loading.set(false); });
  }
}

const STORAGE = "axismundi:mastodon:profile:";

function stored(bit: keyof ProfileFilter): boolean {
  try {
    const value = localStorage.getItem(STORAGE + bit);
    return value === null ? DEFAULT_FILTER[bit] : value === "1";
  } catch { return DEFAULT_FILTER[bit]; }
}

/**
 * Activity's switches, a reading preference of this device (as the WordPress feed block keeps them): not in the URL,
 * not the account's server settings, the same for every profile and connection.
 */
@Service()
export class ProfileFilterSetting {
  readonly filter = signal<ProfileFilter>({replies: stored("replies"), boosts: stored("boosts")});
  readonly key = computed(() => filterKey(this.filter()));

  set(bit: keyof ProfileFilter, on: boolean): void {
    this.filter.update(filter => ({...filter, [bit]: on}));
    try { localStorage.setItem(STORAGE + bit, on ? "1" : "0"); } catch { /* this run only */ }
  }
}
