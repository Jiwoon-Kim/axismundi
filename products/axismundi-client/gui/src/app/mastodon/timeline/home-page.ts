import { Component, ElementRef, Injector, afterNextRender, effect, inject, untracked, viewChild } from "@angular/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { MastodonServer } from "../mastodon-server";
import { type Anchor, HomeFeed } from "./home-feed";
import { StatusCard } from "./status-card";

/**
 * Home: one column of posts at a reading width, newest first, from `GET /api/v1/timelines/home`. Opening a post
 * replaces the column with its thread; coming back puts the same post at the same height. Refresh lays newer posts
 * above without moving what is being read; scrolling near the end loads the next page. No streaming.
 */
@Component({
  imports: [MatButton, MatIconButton, MatIcon, MatProgressBar, MatTooltip, StatusCard],
  templateUrl: "./home-page.html",
  styleUrl: "./home-page.css",
})
export class HomePage {
  protected readonly server = inject(MastodonServer);
  protected readonly feed = inject(HomeFeed);
  private readonly injector = inject(Injector);
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  /** The place to keep while a refresh lays posts above it. */
  private holding: Anchor | null = null;

  constructor() {
    effect(() => {
      this.feed.connectionId();
      untracked(() => this.feed.open());
    });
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

  /** The first row whose bottom is below the view's top, and how far its top is from the view's top. */
  private current(): Anchor | null {
    const scroller = this.scroller().nativeElement;
    const top = scroller.getBoundingClientRect().top;
    for (const row of scroller.querySelectorAll<HTMLElement>("[data-row]")) {
      const box = row.getBoundingClientRect();
      if (box.bottom > top + 1) return {id: row.dataset["row"]!, offset: box.top - top};
    }
    return null;
  }

  private restore(anchor: Anchor | null): void {
    if (!anchor) return;
    const scroller = this.scroller().nativeElement;
    const row = scroller.querySelector<HTMLElement>(`[data-row="${CSS.escape(anchor.id)}"]`);
    if (!row) return;
    scroller.scrollTop += row.getBoundingClientRect().top - scroller.getBoundingClientRect().top - anchor.offset;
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
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200) this.feed.more();
  }
}
