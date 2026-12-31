import { Service, computed, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { readStatuses } from "../timeline/interaction-store";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import type { Anchor } from "../timeline/scroll-anchor";
import {
  type MastodonNotificationGroup, type MastodonNotificationPage, type MastodonNotificationPolicy, type MastodonUnread, type NotificationFilter,
  type PolicyField, type PolicyValue, Latest, isUnread, storedFilter, waitMerged,
} from "./notification-model";

const FILTER_KEY = "axismundi:mastodon:notifications:filter";

/**
 * The signed-in account's notifications on the shown connection, kept while a post or profile is open so that going
 * back finds the same rows at the same place. Updated only when asked (first open, "More", Refresh): no streaming.
 *
 * As Mastodon web (notifications_v2): one list, for the quick filter in use; choosing the other filter reads it from
 * the top. The filter is a reading choice of this device (Mastodon web keeps it in its own web settings, which the
 * API does not offer to other apps).
 *
 * Read state is the account's, on the server: its notifications read marker (`/api/v1/markers`, one per account, so
 * every app signed in to it shares it), the count above it and the notification policy with its filtered inbox. They
 * are read with the list and on Refresh. The marker moves only by "Mark all as read".
 *
 * NON-STANDARD: Mastodon web also moves the marker by itself: while the column is open, scrolled to the top, the
 * window in front and the oldest unread row loaded, the newest row counts as read, and that is sent when the window
 * gains focus, a streamed notification arrives or the page closes. Without streaming that would write on every
 * open; here the reader marks by hand.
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
  /** The account's read marker; undefined until read, null when it has none. */
  readonly marker = signal<string | null | undefined>(undefined);
  /** The server's count above the marker, grouped as All (capped by the server at 100). */
  readonly unread = signal<number | null>(null);
  readonly policy = signal<MastodonNotificationPolicy | null>(null);
  readonly marking = signal(false);
  readonly stateError = signal("");
  /** Accepted requests whose notifications the server is still merging in. */
  readonly merging = signal(false);
  private stateFor: number | null = null;
  /** Turns for the marker with its count, and for the policy: a late read does not undo a newer write or read. */
  private readonly unreadTurn = new Latest();
  private readonly policyTurn = new Latest();
  private mergeTurn = 0;
  /** Notifications pages on screen: a merge that lands reads the list again at once only for them. */
  private viewing = 0;
  private loadedFor: string | null = null;
  private generation = 0;

  readonly connectionId = computed(() => this.server.connectionId());

  constructor() {
    effect(() => {
      const id = this.connectionId();
      untracked(() => {
        if (this.place(id) !== this.loadedFor) this.reset(id);
        if (id !== this.stateFor) {
          this.stateFor = id;
          this.marker.set(undefined);
          this.unread.set(null);
          this.policy.set(null);
          if (id !== null) this.readState();
        }
      });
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

  /** A notifications page is on screen until the returned function is called. */
  watch(): () => void {
    this.viewing++;
    let done = false;
    return () => { if (!done) { done = true; this.viewing--; } };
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
    this.readState();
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

  /** Whether a row is above the account's read marker (nothing is, until the marker is read). */
  unreadRow(group: MastodonNotificationGroup): boolean {
    const marker = this.marker();
    return marker !== undefined && isUnread(group, marker);
  }

  /**
   * The list is read again from the top the next time it is opened (accepted requests: the server merges their
   * notifications in its own time, which Mastodon web hears of by streaming).
   */
  invalidate(): void {
    this.reset(this.connectionId());
  }

  /**
   * After accepting requests: the list is dropped now, and read again once the server says the merge is done
   * (`waitMerged`), so a list read in between, before the merge, does not stay as the account's notifications.
   */
  awaitMerge(): void {
    const id = this.connectionId();
    if (id === null) return;
    this.invalidate();
    const turn = ++this.mergeTurn;
    this.merging.set(true);
    const gone = () => turn !== this.mergeTurn || this.connectionId() !== id;
    void waitMerged(() => invoke<boolean>("mastodon_notification_requests_merged", {connectionId: id}),
      ms => new Promise(done => setTimeout(done, ms)), gone).then(merged => {
      if (turn !== this.mergeTurn) return;
      this.merging.set(false);
      if (!merged || this.connectionId() !== id) return;
      this.invalidate();
      this.readState();
      if (this.viewing > 0) this.open();
    });
  }

  /** The marker, the server's unread count and the policy, again. */
  readState(): void {
    const id = this.connectionId();
    if (id === null) return;
    this.stateError.set("");
    const unreadTicket = this.unreadTurn.take(), policyTicket = this.policyTurn.take();
    void invoke<MastodonUnread>("mastodon_notifications_unread", {connectionId: id}).then(read => {
      if (this.connectionId() !== id || !this.unreadTurn.holds(unreadTicket)) return;
      this.marker.set(read.marker);
      this.unread.set(read.count);
    }, error => { if (this.connectionId() === id) this.stateError.set(errorText(error, "notifications")); });
    void invoke<MastodonNotificationPolicy>("mastodon_notification_policy", {connectionId: id}).then(policy => {
      if (this.connectionId() === id && this.policyTurn.holds(policyTicket)) this.policy.set(policy);
    }, error => { if (this.connectionId() === id) this.stateError.set(errorText(error, "notifications")); });
  }

  /**
   * Mastodon web's "Mark all as read": the marker moves to the newest row shown, and only forward. The server sets
   * whatever it is sent, so an older id is never sent. As Mastodon web, on Mentions that is the newest mention: the
   * marker is the account's one, and older notifications of other types below it count as read too.
   */
  markRead(): void {
    const id = this.connectionId(), top = this.items().find(row => row.pageMaxId !== null)?.pageMaxId;
    if (id === null || !top || this.marking()) return;
    const marker = this.marker();
    if (marker === undefined || (marker !== null && !isUnread({pageMaxId: top} as MastodonNotificationGroup, marker))) return;
    this.marking.set(true);
    this.stateError.set("");
    this.unreadTurn.take();
    void invoke<string | null>("mastodon_notifications_mark_read", {connectionId: id, lastReadId: top}).then(marker => {
      if (this.connectionId() !== id) return;
      this.unreadTurn.take();
      this.marker.set(marker ?? top);
      this.readState();
    }, error => { if (this.connectionId() === id) this.stateError.set(errorText(error, "notifications")); })
      .finally(() => this.marking.set(false));
  }

  /** One field of the server's notification policy; the policy the server answers with replaces this one. */
  setPolicy(field: PolicyField, value: PolicyValue): Promise<void> {
    const id = this.connectionId();
    if (id === null) return Promise.resolve();
    this.policyTurn.take();
    return invoke<MastodonNotificationPolicy>("mastodon_set_notification_policy", {connectionId: id, field, value}).then(policy => {
      if (this.connectionId() !== id) return;
      this.policyTurn.take();
      this.policy.set(policy);
    });
  }

  private request(id: number, maxId: string | null, apply: (page: MastodonNotificationPage) => void): void {
    const generation = this.generation;
    this.error.set("");
    void readStatuses(invoke<MastodonNotificationPage>("mastodon_notifications", {connectionId: id, filter: this.filter(), maxId})).then(page => {
      if (generation === this.generation) apply(page);
    }, error => {
      if (generation === this.generation) this.error.set(errorText(error, "notifications"));
    }).finally(() => { if (generation === this.generation) this.loading.set(null); });
  }
}
