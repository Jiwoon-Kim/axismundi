import { Component, computed, effect, inject, input, signal, untracked } from "@angular/core";
import { Location } from "@angular/common";
import { Router } from "@angular/router";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { invoke } from "@tauri-apps/api/core";
import { readStatuses } from "../timeline/interaction-store";
import { errorText } from "../admin/admin-model";
import { MastodonServer } from "../mastodon-server";
import { authorName } from "../timeline/timeline-model";
import type { MastodonNotificationGroup, MastodonNotificationPage, MastodonNotificationRequest } from "./notification-model";
import { NotificationRow } from "./notification-row";
import { RequestFeed } from "./request-feed";

/**
 * Mastodon web's page for one filtered sender (features/notifications/request.jsx): "Notifications from {name}",
 * Dismiss and Accept in the header, and what they sent, one notification a row (`/api/v1/notifications?account_id=`,
 * ungrouped). After a decision the page stays, as Mastodon web's does; the buttons are spent.
 * A sender limited by a moderator gets Mastodon web's explainer above the list.
 */
@Component({
  imports: [MatButton, MatIconButton, MatIcon, MatProgressBar, MatTooltip, NotificationRow],
  templateUrl: "./request-page.html",
  styleUrls: ["../timeline/home-page.css", "./request-page.css"],
})
export class RequestPage {
  readonly id = input.required<string>();
  protected readonly server = inject(MastodonServer);
  protected readonly feed = inject(RequestFeed);
  private readonly location = inject(Location);
  private readonly router = inject(Router);
  private readonly inApp = ((this.location.getState() as {navigationId?: number} | null)?.navigationId ?? 1) > 1;
  protected readonly request = signal<MastodonNotificationRequest | null>(null);
  protected readonly items = signal<MastodonNotificationGroup[]>([]);
  protected readonly next = signal<string | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly decided = signal(false);
  /** Bumped when the request or the connection changes: an answer for an earlier one is dropped. */
  private generation = 0;
  private readonly current = (generation: number, connectionId: number | null) =>
    generation === this.generation && connectionId === this.server.connectionId();
  protected readonly title = computed(() => {
    const account = this.request()?.account;
    return `Notifications from ${account ? account.displayName || account.username : ""}`;
  });

  constructor() {
    effect(() => {
      const id = this.id(), connectionId = this.server.connectionId();
      untracked(() => {
        const generation = ++this.generation;
        this.request.set(null);
        this.items.set([]);
        this.next.set(null);
        this.decided.set(false);
        this.error.set("");
        this.loading.set(true);
        this.feed.find(id).then(request => {
          if (!this.current(generation, connectionId)) return;
          this.request.set(request);
          this.read(null);
        }, error => {
          if (!this.current(generation, connectionId)) return;
          this.error.set(errorText(error, "notification request"));
          this.loading.set(false);
        });
      });
    });
  }

  private read(maxId: string | null): void {
    const connectionId = this.server.connectionId(), accountId = this.request()?.account.id;
    if (connectionId === null || !accountId) return;
    const generation = this.generation;
    this.loading.set(true);
    void readStatuses(invoke<MastodonNotificationPage>("mastodon_request_notifications", {connectionId, accountId, maxId})).then(page => {
      if (!this.current(generation, connectionId)) return;
      const known = new Set(this.items().map(row => row.key));
      this.items.update(items => [...items, ...page.items.filter(row => !known.has(row.key))]);
      this.next.set(page.next);
    }, error => {
      if (this.current(generation, connectionId)) this.error.set(errorText(error, "notifications"));
    }).finally(() => { if (this.current(generation, connectionId)) this.loading.set(false); });
  }

  protected more(): void {
    const next = this.next();
    if (next !== null && !this.loading()) this.read(next);
  }

  protected decide(accept: boolean): void {
    const generation = this.generation, connectionId = this.server.connectionId();
    void this.feed.decide([this.id()], accept).then(() => {
      if (this.current(generation, connectionId)) this.decided.set(true);
    }, error => { if (this.current(generation, connectionId)) this.error.set(errorText(error, "notification request")); });
  }

  protected back(): void {
    if (this.inApp) this.location.back();
    else void this.router.navigate(["/mastodon/notifications/requests"]);
  }

  protected scrolled(scroller: HTMLElement): void {
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200) this.more();
  }

  protected readonly authorName = authorName;
  /** A local account has no domain in its acct, as Mastodon web tells the two explainers apart. */
  protected readonly local = computed(() => !this.request()?.account.acct.includes("@"));
}
