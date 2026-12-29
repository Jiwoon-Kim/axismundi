import { Service, computed, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import type { Anchor } from "../timeline/scroll-anchor";
import { type MastodonNotificationGroup, type MastodonNotificationPage, type NotificationFilter, storedFilter } from "./notification-model";

const FILTER_KEY = "axismundi:mastodon:notifications:filter";

/**
 * The signed-in account's notifications on the shown connection, kept while a post or profile is open so that going
 * back finds the same rows at the same place. Updated only when asked (first open, "More", Refresh): no streaming.
 *
 * As Mastodon web (notifications_v2): one list, for the quick filter in use; choosing the other filter reads it from
 * the top. The filter is a reading choice of this device (Mastodon web keeps it in its own web settings, which the
 * API does not offer to other apps).
 */
@Service()
export class NotificationFeed {
  private readonly server = inject(MastodonServer);
  readonly filter = signal<NotificationFilter>(storedFilter(localStorage.getItem(FILTER_KEY)));
  readonly items = signal<MastodonNotificationGroup[]>([]);
  /** `max_id` of the page below; null at the end. */
  readonly next = signal<string | null>(null);
  readonly loading = signal<"first" | "more" | "refresh" | null>(null);
  readonly error = signal("");
  readonly loaded = signal(false);
  anchor: Anchor | null = null;
  private loadedFor: string | null = null;
  private generation = 0;

  readonly connectionId = computed(() => this.server.connectionId());

  constructor() {
    effect(() => {
      const id = this.connectionId();
      untracked(() => { if (this.place(id) !== this.loadedFor) this.reset(id); });
    });
  }

  private place(id: number | null): string | null {
    return id === null ? null : `${id}:${this.filter()}`;
  }

  /** The first page, unless this connection's list for this filter is already here. */
  open(): void {
    const id = this.connectionId();
    if (this.place(id) !== this.loadedFor) this.reset(id);
    if (id !== null && !this.loaded() && this.loading() === null) this.first(id);
  }

  /** Mastodon web's filter bar: the choice is kept, and the list is read again from the top. */
  choose(filter: NotificationFilter): void {
    if (filter === this.filter()) return;
    this.filter.set(filter);
    localStorage.setItem(FILTER_KEY, filter);
    this.open();
  }

  private reset(id: number | null): void {
    this.generation++;
    this.loadedFor = this.place(id);
    this.items.set([]);
    this.next.set(null);
    this.loading.set(null);
    this.error.set("");
    this.loaded.set(false);
    this.anchor = null;
  }

  private first(id: number): void {
    this.loading.set("first");
    this.request(id, null, page => {
      this.items.set(page.items);
      this.next.set(page.next);
      this.loaded.set(true);
    });
  }

  more(): void {
    const id = this.connectionId(), next = this.next();
    if (id === null || next === null || this.loading() !== null) return;
    this.loading.set("more");
    this.request(id, next, page => {
      const known = new Set(this.items().map(row => row.key));
      this.items.update(items => [...items, ...page.items.filter(row => !known.has(row.key))]);
      this.next.set(page.next);
    });
  }

  /**
   * The newest page on top. A group that grew (another like) comes up from below, as the server now orders it. When
   * the new page does not reach what was already here, the list starts over from it: what lay between is not known.
   */
  refresh(): void {
    const id = this.connectionId();
    if (id === null || this.loading() !== null) return;
    if (!this.loaded()) { this.first(id); return; }
    this.loading.set("refresh");
    this.request(id, null, page => {
      const fresh = new Set(page.items.map(row => row.key));
      const old = this.items();
      const meets = old.some(row => fresh.has(row.key)) || page.next === null;
      if (meets) {
        this.items.set([...page.items, ...old.filter(row => !fresh.has(row.key))]);
      } else {
        this.items.set(page.items);
        this.next.set(page.next);
      }
    });
  }

  private request(id: number, maxId: string | null, apply: (page: MastodonNotificationPage) => void): void {
    const generation = this.generation;
    this.error.set("");
    void invoke<MastodonNotificationPage>("mastodon_notifications", {connectionId: id, filter: this.filter(), maxId}).then(page => {
      if (generation === this.generation) apply(page);
    }, error => {
      if (generation === this.generation) this.error.set(errorText(error, "notifications"));
    }).finally(() => { if (generation === this.generation) this.loading.set(null); });
  }
}
