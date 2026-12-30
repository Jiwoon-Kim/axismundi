import { Component, DestroyRef, ElementRef, afterNextRender, computed, effect, inject, untracked, viewChild } from "@angular/core";
import { RouterLink } from "@angular/router";
import { MatDialog } from "@angular/material/dialog";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTabLink, MatTabNav, MatTabNavPanel } from "@angular/material/tabs";
import { MatTooltip } from "@angular/material/tooltip";
import { MastodonServer } from "../mastodon-server";
import { anchorIn, restoreIn } from "../timeline/scroll-anchor";
import { NotificationFeed } from "./notification-feed";
import { type NotificationFilter, pendingFrom, unreadShown } from "./notification-model";
import { openPolicyDialog } from "./policy-dialog";
import { NotificationRow } from "./notification-row";

/**
 * Notifications, as Mastodon web's column: the filter bar (All, Mentions), then the server's groups, newest first.
 * Opening a post or a profile replaces the column; coming back finds the same filter and the same row at the same
 * height. Refresh is by hand; scrolling near the end loads the next page. No streaming. Above the list, as Mastodon
 * web: the unread bar and, when the server holds filtered requests, the link to them.
 */
@Component({
  imports: [MatButton, MatIconButton, MatIcon, MatProgressBar, MatTabNav, MatTabLink, MatTabNavPanel, MatTooltip, NotificationRow, RouterLink],
  templateUrl: "./notifications-page.html",
  styleUrls: ["../timeline/home-page.css", "./notifications-page.css"],
})
export class NotificationsPage {
  protected readonly server = inject(MastodonServer);
  protected readonly feed = inject(NotificationFeed);
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  private readonly dialogs = inject(MatDialog);
  protected readonly pendingFrom = pendingFrom;
  /** As Mastodon web counts it: the rows shown above the marker. */
  protected readonly unreadCount = computed(() => {
    const marker = this.feed.marker();
    return marker === undefined ? 0 : unreadShown(this.feed.items(), marker);
  });
  protected readonly filters: {filter: NotificationFilter; label: string}[] = [{filter: "all", label: "All"}, {filter: "mentions", label: "Mentions"}];

  constructor() {
    effect(() => {
      this.feed.connectionId();
      untracked(() => this.feed.open());
    });
    inject(DestroyRef).onDestroy(this.feed.watch());
    // Back from a post or a profile: the row that was at the top goes back to where it was.
    afterNextRender(() => restoreIn(this.scroller().nativeElement, this.feed.anchor));
  }

  protected settings(): void {
    openPolicyDialog(this.dialogs);
  }

  protected choose(filter: NotificationFilter): void {
    if (filter === this.feed.filter()) return;
    this.feed.choose(filter);
    // The other filter is read from the top, as Mastodon web reloads its column.
    const scroller = this.scroller().nativeElement;
    scroller.scrollTop = 0;
  }

  protected scrolled(): void {
    const scroller = this.scroller().nativeElement;
    // Kept as the reader moves: by the time the page is destroyed its rows are no longer laid out.
    this.feed.anchor = anchorIn(scroller);
    // After a failed page, scrolling does not ask again for the same cursor: "Try again" does.
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200 && !this.feed.error()) this.feed.more();
  }
}
