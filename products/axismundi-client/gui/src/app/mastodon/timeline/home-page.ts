import { Component, DestroyRef, ElementRef, Injector, afterNextRender, computed, effect, inject, untracked, viewChild } from "@angular/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatProgressSpinner } from "@angular/material/progress-spinner";
import { MatTooltip } from "@angular/material/tooltip";
import { MastodonServer } from "../mastodon-server";
import { HomeFeed } from "./home-feed";
import { type Anchor, anchorIn, restoreIn } from "./scroll-anchor";
import { StatusCard } from "./status-card";
import { accountsIn } from "./timeline-model";

/**
 * Home: one column of posts at a reading width, newest first, from `GET /api/v1/timelines/home`. Opening a post
 * replaces the column with its thread; coming back puts the same post at the same height. Refresh lays newer posts
 * above without moving what is being read; scrolling near the end loads the next page. No streaming.
 */
@Component({
  imports: [MatButton, MatIconButton, MatIcon, MatProgressBar, MatProgressSpinner, MatTooltip, StatusCard],
  templateUrl: "./home-page.html",
  styleUrl: "./home-page.css",
})
export class HomePage {
  protected readonly server = inject(MastodonServer);
  protected readonly feed = inject(HomeFeed);
  /** For the reply lines: the accounts the feed already holds. */
  protected readonly accounts = computed(() => accountsIn(this.feed.items()));
  private readonly injector = inject(Injector);
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  /** The place to keep while a refresh lays posts above it. */
  private holding: Anchor | null = null;

  constructor() {
    effect(() => {
      this.feed.connectionId();
      untracked(() => this.feed.open());
    });
    inject(DestroyRef).onDestroy(() => this.feed.leave());
    // Back from a thread: the row that was at the top goes back to where it was.
    afterNextRender(() => this.restore(this.feed.anchor));
    // "No new posts" goes by itself; a count stays until it is used or the top is reached.
    effect(onCleanup => {
      if (this.feed.added() !== 0) return;
      const timer = setTimeout(() => this.feed.added.set(null), 3000);
      onCleanup(() => clearTimeout(timer));
    });
    // A refresh finished (or failed): the row being read goes back where it was, under what was laid above.
    effect(() => {
      if (this.feed.loading() !== null) return;
      const holding = untracked(() => this.holding);
      if (!holding) return;
      this.holding = null;
      afterNextRender(() => this.restore(holding), {injector: this.injector});
    });
  }

  private current(): Anchor | null {
    return anchorIn(this.scroller().nativeElement);
  }

  private restore(anchor: Anchor | null): void {
    restoreIn(this.scroller().nativeElement, anchor);
  }

  protected refresh(): void {
    this.holding = this.current();
    this.feed.refresh();
  }

  protected toTop(): void {
    this.feed.added.set(null);
    this.scroller().nativeElement.scrollTo({top: 0, behavior: "smooth"});
  }

  protected scrolled(): void {
    const scroller = this.scroller().nativeElement;
    // Kept as the reader moves: by the time the page is destroyed its rows are no longer laid out.
    this.feed.anchor = this.current();
    if (scroller.scrollTop < 8 && this.feed.added()) this.feed.added.set(null);
    // After a failed page, scrolling does not ask again for the same cursor: "Try again" does.
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200 && !this.feed.error()) this.feed.more();
  }
}
