import { Service, computed, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import { NotificationFeed } from "./notification-feed";
import type { MastodonNotificationRequest, MastodonRequestPage } from "./notification-model";

/**
 * The filtered inbox (`/api/v1/notifications/requests`): who sent notifications the account's policy filtered, kept
 * while one of them is open so that going back finds the same list. Accepting or dismissing removes the request
 * here at once, as Mastodon web does; the policy summary (the banner's count) is read again after it.
 */
@Service()
export class RequestFeed {
  private readonly server = inject(MastodonServer);
  private readonly notices = inject(NotificationFeed);
  readonly items = signal<MastodonNotificationRequest[]>([]);
  readonly next = signal<string | null>(null);
  readonly loading = signal<"first" | "more" | null>(null);
  readonly busy = signal(false);
  readonly error = signal("");
  readonly loaded = signal(false);
  readonly connectionId = computed(() => this.server.connectionId());
  private loadedFor: number | null = null;
  private generation = 0;

  constructor() {
    effect(() => {
      const id = this.connectionId();
      untracked(() => { if (id !== this.loadedFor) this.reset(id); });
    });
  }

  private reset(id: number | null): void {
    this.generation++;
    this.loadedFor = id;
    this.items.set([]);
    this.next.set(null);
    this.loading.set(null);
    this.error.set("");
    this.loaded.set(false);
  }

  /** The list from the top: on opening the page, as Mastodon web reads it each time. */
  open(): void {
    const id = this.connectionId();
    if (id !== this.loadedFor) this.reset(id);
    if (id === null || this.loading() !== null) return;
    this.read(id, null);
  }

  more(): void {
    const id = this.connectionId(), next = this.next();
    if (id !== null && next !== null && this.loading() === null) this.read(id, next);
  }

  private read(id: number, maxId: string | null): void {
    const generation = this.generation;
    this.loading.set(maxId === null ? "first" : "more");
    this.error.set("");
    void invoke<MastodonRequestPage>("mastodon_notification_requests", {connectionId: id, maxId}).then(page => {
      if (generation !== this.generation) return;
      if (maxId === null) this.items.set(page.items);
      else {
        const known = new Set(this.items().map(row => row.id));
        this.items.update(items => [...items, ...page.items.filter(row => !known.has(row.id))]);
      }
      this.next.set(page.next);
      this.loaded.set(true);
    }, error => {
      if (generation === this.generation) this.error.set(errorText(error, "notification requests"));
    }).finally(() => { if (generation === this.generation) this.loading.set(null); });
  }

  /** The request by id: from the list when it is here, else from the server (a page opened directly). */
  find(id: string): Promise<MastodonNotificationRequest> {
    const known = this.items().find(row => row.id === id);
    const connectionId = this.connectionId();
    if (known) return Promise.resolve(known);
    if (connectionId === null) return Promise.reject(new Error("no connection"));
    return invoke<MastodonNotificationRequest>("mastodon_notification_request", {connectionId, id});
  }

  /** Accept (the notifications join the list) or dismiss (they are dropped), one or several. */
  decide(ids: readonly string[], accept: boolean): Promise<void> {
    const id = this.connectionId();
    if (id === null || !ids.length) return Promise.resolve();
    this.busy.set(true);
    this.error.set("");
    return invoke<void>("mastodon_decide_notification_requests", {connectionId: id, ids, accept}).then(() => {
      if (this.connectionId() !== id) return;
      const gone = new Set(ids);
      this.items.update(items => items.filter(row => !gone.has(row.id)));
      this.notices.readState();
      if (accept) this.notices.awaitMerge();
    }, error => {
      this.error.set(errorText(error, "notification requests"));
      throw error;
    }).finally(() => this.busy.set(false));
  }
}
