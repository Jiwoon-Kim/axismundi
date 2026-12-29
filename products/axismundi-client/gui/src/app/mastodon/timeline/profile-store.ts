import { Service, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import type { Anchor } from "./scroll-anchor";
import type { MastodonProfile, MastodonProfilePage, MastodonStatus, ProfileTab } from "./timeline-model";

/** One tab of one profile: its posts as read so far, and where the reader was. */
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

/** A profile as read, with its tabs. */
export class ProfileEntry {
  readonly profile = signal<MastodonProfile | null>(null);
  readonly error = signal("");
  readonly loading = signal(false);
  readonly lists: Record<ProfileTab, ProfileList> = {posts: new ProfileList(), replies: new ProfileList(), media: new ProfileList()};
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
  private readonly entries = new Map<string, ProfileEntry>();
  private loadedFor: number | null = null;
  private generation = 0;

  constructor() {
    effect(() => {
      const id = this.server.connectionId();
      untracked(() => this.settle(id));
    });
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
    void invoke<MastodonProfile>("mastodon_account", {connectionId, id: entry.id}).then(
      profile => { if (generation === this.generation) entry.profile.set(profile); },
      error => { if (generation === this.generation) entry.error.set(errorText(error, "this profile")); },
    ).finally(() => { if (generation === this.generation) entry.loading.set(false); });
  }

  /** The first page of a tab unless it is here, or the next page with `more`. */
  load(entry: ProfileEntry, tab: ProfileTab, more = false): void {
    const connectionId = this.server.connectionId(), list = entry.lists[tab];
    if (connectionId === null || list.loading()) return;
    if (more ? list.next() === null : list.loaded()) return;
    const generation = this.generation;
    list.loading.set(true);
    list.error.set("");
    void invoke<MastodonProfilePage>("mastodon_account_statuses", {connectionId, id: entry.id, tab, maxId: more ? list.next() : null})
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
