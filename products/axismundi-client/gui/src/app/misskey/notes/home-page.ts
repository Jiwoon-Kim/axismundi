import { Component, DestroyRef, ElementRef, Injector, afterNextRender, effect, inject, untracked, viewChild } from "@angular/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { type Anchor, anchorIn, restoreIn } from "../../mastodon/timeline/scroll-anchor";
import { MisskeyServer } from "../misskey-server";
import { MisskeyHomeFeed } from "./home-feed";
import { MisskeyNoteCard } from "./note-card";

/**
 * Misskey web's timeline page on its Home tab (`notes/timeline`): notes newest first at Misskey's reading width.
 * Opening a note replaces the page with it; coming back puts the same note at the same height. The next page loads
 * as the end nears. NON-STANDARD: the Local, Social and Global tabs are not here yet, and new notes come with
 * Refresh, not a stream.
 */
@Component({
  imports: [MatButton, MatIconButton, MatIcon, MatProgressBar, MatTooltip, MisskeyNoteCard],
  templateUrl: "./home-page.html",
  styleUrl: "./home-page.css",
})
export class MisskeyHomePage {
  protected readonly server = inject(MisskeyServer);
  protected readonly feed = inject(MisskeyHomeFeed);
  private readonly injector = inject(Injector);
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  private holding: Anchor | null = null;

  constructor() {
    effect(() => {
      this.server.connectionId();
      untracked(() => this.feed.open());
    });
    // Back from a note: the row that was at the top goes back to where it was.
    afterNextRender(() => restoreIn(this.scroller().nativeElement, this.feed.anchor));
    effect(onCleanup => {
      if (this.feed.added() !== 0) return;
      const timer = setTimeout(() => this.feed.added.set(null), 3000);
      onCleanup(() => clearTimeout(timer));
    });
    effect(() => {
      if (this.feed.loading() !== null) return;
      const holding = untracked(() => this.holding);
      if (!holding) return;
      this.holding = null;
      afterNextRender(() => restoreIn(this.scroller().nativeElement, holding), {injector: this.injector});
    });
    inject(DestroyRef).onDestroy(() => this.holding = null);
  }

  protected refresh(): void {
    this.holding = anchorIn(this.scroller().nativeElement);
    this.feed.refresh();
  }

  protected toTop(): void {
    this.feed.added.set(null);
    this.scroller().nativeElement.scrollTo({top: 0, behavior: "smooth"});
  }

  protected scrolled(): void {
    const scroller = this.scroller().nativeElement;
    // Kept as the reader moves: by the time the page is destroyed its rows are no longer laid out.
    this.feed.anchor = anchorIn(scroller);
    if (scroller.scrollTop < 8 && this.feed.added()) this.feed.added.set(null);
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200 && !this.feed.error()) this.feed.more();
  }
}
