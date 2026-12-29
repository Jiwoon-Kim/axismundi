import { Component, ElementRef, afterNextRender, effect, inject, untracked, viewChild } from "@angular/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTabLink, MatTabNav, MatTabNavPanel } from "@angular/material/tabs";
import { MatTooltip } from "@angular/material/tooltip";
import { MastodonServer } from "../mastodon-server";
import { anchorIn, restoreIn } from "../timeline/scroll-anchor";
import { NotificationFeed } from "./notification-feed";
import type { NotificationFilter } from "./notification-model";
import { NotificationRow } from "./notification-row";

/**
 * Notifications, as Mastodon web's column: the filter bar (All, Mentions), then the server's groups, newest first.
 * Opening a post or a profile replaces the column; coming back finds the same filter and the same row at the same
 * height. Refresh is by hand; scrolling near the end loads the next page. No streaming, no unread marks yet.
 */
@Component({
  imports: [MatButton, MatIconButton, MatIcon, MatProgressBar, MatTabNav, MatTabLink, MatTabNavPanel, MatTooltip, NotificationRow],
  templateUrl: "./notifications-page.html",
  styleUrls: ["../timeline/home-page.css", "./notifications-page.css"],
})
export class NotificationsPage {
  protected readonly server = inject(MastodonServer);
  protected readonly feed = inject(NotificationFeed);
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  protected readonly filters: {filter: NotificationFilter; label: string}[] = [{filter: "all", label: "All"}, {filter: "mentions", label: "Mentions"}];

  constructor() {
    effect(() => {
      this.feed.connectionId();
      untracked(() => this.feed.open());
    });
    // Back from a post or a profile: the row that was at the top goes back to where it was.
    afterNextRender(() => restoreIn(this.scroller().nativeElement, this.feed.anchor));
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
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200) this.feed.more();
  }
}
