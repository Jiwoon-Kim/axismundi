import { Service, effect, inject, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { readStatuses } from "../timeline/interaction-store";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import { SavedList } from "../saved/saved-store";
import type { MastodonSavedPage } from "../saved/saved-model";

/**
 * Hashtag timelines on the shown Mastodon connection, one per tag opened, kept while a thread or a profile is open so
 * that going back finds the same posts at the same place. Another connection starts over. A timeline is read when
 * first opened and continued below; it is not read again on its own.
 */
@Service()
export class HashtagStore {
  private readonly server = inject(MastodonServer);
  private lists = new Map<string, SavedList>();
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

  /** The server folds case in tag names, so #WordPress and #wordpress are one timeline. */
  list(name: string): SavedList {
    this.settle(this.server.connectionId());
    const key = name.normalize("NFKC").toLowerCase();
    let list = this.lists.get(key);
    if (!list) this.lists.set(key, list = new SavedList());
    return list;
  }

  /**
   * Reads the first page again in place of the timeline (Refresh). The rows already shown stay until the answer comes.
   *
   * NON-STANDARD: Mastodon web reads the column again each time it opens and streams new posts in. Here the timeline is
   * kept for coming back from a post to the same place, and there is no streaming, so a fresh read is asked for.
   */
  refresh(name: string): void {
    const connectionId = this.server.connectionId(), list = this.list(name);
    if (connectionId === null || list.loading()) return;
    const generation = this.generation;
    list.loading.set(true);
    list.refreshing.set(true);
    list.error.set("");
    list.failed = null;
    void readStatuses(invoke<MastodonSavedPage>("mastodon_hashtag", {connectionId, name, maxId: null})).then(page => {
      if (generation !== this.generation) return;
      list.items.set(page.items);
      list.next.set(page.next);
      list.loaded.set(true);
      list.anchor = null;
      list.refreshed.update(n => n + 1);
    }, error => {
      if (generation === this.generation) { list.error.set(errorText(error, `#${name}`)); list.failed = "refresh"; }
    }).finally(() => {
      if (generation !== this.generation) return;
      list.loading.set(false);
      list.refreshing.set(false);
    });
  }

  /** The first page unless it is here, or the next with `more`. */
  load(name: string, more = false): void {
    const connectionId = this.server.connectionId(), list = this.list(name);
    if (connectionId === null || list.loading()) return;
    if (more ? list.next() === null : list.loaded()) return;
    const generation = this.generation;
    list.loading.set(true);
    list.error.set("");
    list.failed = null;
    void readStatuses(invoke<MastodonSavedPage>("mastodon_hashtag", {connectionId, name, maxId: more ? list.next() : null})).then(page => {
      if (generation !== this.generation) return;
      const known = new Set(list.items().map(row => row.id));
      list.items.update(items => [...items, ...page.items.filter(row => !known.has(row.id))]);
      list.next.set(page.next);
      list.loaded.set(true);
    }, error => {
      if (generation === this.generation) { list.error.set(errorText(error, `#${name}`)); list.failed = more ? "more" : "first"; }
    }).finally(() => { if (generation === this.generation) list.loading.set(false); });
  }
}
