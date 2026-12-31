import { Service, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { readStatuses } from "../timeline/interaction-store";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import type { Anchor } from "../timeline/scroll-anchor";
import type { MastodonStatus } from "../timeline/timeline-model";
import type { MastodonSavedPage, Saved } from "./saved-model";

/** One of the lists as read so far, its cursor (the server's bookmark or favourite id), and where the reader was. */
export class SavedList {
  readonly items = signal<MastodonStatus[]>([]);
  readonly next = signal<string | null>(null);
  readonly loading = signal(false);
  readonly loaded = signal(false);
  readonly error = signal("");
  /** Counts Refresh answers, for the page to go back to the top of the new list. */
  readonly refreshed = signal(0);
  /** A Refresh on its way (the rows shown are the old ones meanwhile). */
  readonly refreshing = signal(false);
  /** Which read the shown error is about, for "Try again" to ask for the same one. */
  failed: "first" | "more" | "refresh" | null = null;
  anchor: Anchor | null = null;
}

/**
 * The signed-in account's bookmarks and favourites on the shown Mastodon connection, kept while a thread or a
 * profile is open so that going back finds the same posts at the same place. Read only; another connection starts
 * over. The list is read when first opened and continued below; it is not read again on its own.
 */
@Service()
export class SavedStore {
  private readonly server = inject(MastodonServer);
  private lists = new Map<Saved, SavedList>();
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
    this.lists = new Map();
  }

  list(which: Saved): SavedList {
    this.settle(this.server.connectionId());
    let list = this.lists.get(which);
    if (!list) this.lists.set(which, list = new SavedList());
    return list;
  }

  /**
   * Reads the first page again and puts it in place of the list (Refresh): what was saved or liked elsewhere since
   * shows, what was taken off goes. The rows already shown stay until the answer comes.
   *
   * NON-STANDARD: Mastodon web reads the first page each time the column opens. Here the list is kept for coming
   * back from a post to the same place, so a fresh read is asked for with Refresh.
   */
  refresh(which: Saved): void {
    const connectionId = this.server.connectionId(), list = this.list(which);
    if (connectionId === null || list.loading()) return;
    const generation = this.generation;
    list.loading.set(true);
    list.refreshing.set(true);
    list.error.set("");
    list.failed = null;
    void readStatuses(invoke<MastodonSavedPage>("mastodon_saved", {connectionId, which, maxId: null})).then(page => {
      if (generation !== this.generation) return;
      list.items.set(page.items);
      list.next.set(page.next);
      list.loaded.set(true);
      list.anchor = null;
      list.refreshed.update(n => n + 1);
    }, error => {
      if (generation === this.generation) { list.error.set(errorText(error, which === "bookmarks" ? "your saved posts" : "your liked posts")); list.failed = "refresh"; }
    }).finally(() => {
      if (generation !== this.generation) return;
      list.loading.set(false);
      list.refreshing.set(false);
    });
  }

  /** The first page unless it is here, or the next with `more`. */
  load(which: Saved, more = false): void {
    const connectionId = this.server.connectionId(), list = this.list(which);
    if (connectionId === null || list.loading()) return;
    if (more ? list.next() === null : list.loaded()) return;
    const generation = this.generation;
    list.loading.set(true);
    list.error.set("");
    list.failed = null;
    void readStatuses(invoke<MastodonSavedPage>("mastodon_saved", {connectionId, which, maxId: more ? list.next() : null})).then(page => {
      if (generation !== this.generation) return;
      const known = new Set(list.items().map(row => row.id));
      list.items.update(items => [...items, ...page.items.filter(row => !known.has(row.id))]);
      list.next.set(page.next);
      list.loaded.set(true);
    }, error => {
      if (generation === this.generation) { list.error.set(errorText(error, which === "bookmarks" ? "your saved posts" : "your liked posts")); list.failed = more ? "more" : "first"; }
    }).finally(() => { if (generation === this.generation) list.loading.set(false); });
  }
}
