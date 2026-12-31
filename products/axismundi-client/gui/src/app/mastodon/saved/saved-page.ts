import { Component, ElementRef, Injector, afterNextRender, computed, effect, inject, untracked, viewChild } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute } from "@angular/router";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { MastodonServer } from "../mastodon-server";
import { anchorIn, restoreIn } from "../timeline/scroll-anchor";
import { StatusCard } from "../timeline/status-card";
import { accountsIn } from "../timeline/timeline-model";
import { SAVED_TEXT, type Saved } from "./saved-model";
import { SavedStore } from "./saved-store";

/**
 * Mastodon web's Saved Posts and Liked Posts (features/bookmarked_statuses, features/favourited_statuses): the
 * signed-in account's bookmarks or favourites, newest saved first, as the timeline's cards. Read only here:
 * bookmarking and liking from a card come separately. Opening a post and coming back finds the same place.
 */
@Component({
  selector: "app-mastodon-saved-page",
  imports: [MatButton, MatIconButton, MatIcon, MatProgressBar, MatTooltip, StatusCard],
  templateUrl: "./saved-page.html",
  styleUrls: ["../timeline/home-page.css", "../timeline/profile-page.css"],
})
export class SavedPage {
  protected readonly server = inject(MastodonServer);
  private readonly store = inject(SavedStore);
  private readonly injector = inject(Injector);
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  private readonly data = toSignal(inject(ActivatedRoute).data, {initialValue: {} as {which?: Saved}});
  protected readonly which = computed<Saved>(() => this.data().which ?? "bookmarks");
  /** Bookmarks and favourites are their own filter places: a hiding filter warns there (Mastodon web). */
  protected readonly context = this.which;
  protected readonly text = computed(() => SAVED_TEXT[this.which()]);
  protected readonly list = computed(() => { this.server.connectionId(); return this.store.list(this.which()); });
  /** For the reply lines: the accounts the list already holds. */
  protected readonly accounts = computed(() => accountsIn(this.list().items()));

  constructor() {
    effect(() => {
      const which = this.which(), list = this.list();
      untracked(() => {
        this.store.load(which);
        // Back to this list: the same post at the same height; else the top.
        const anchor = list.anchor;
        afterNextRender(() => {
          const scroller = this.scroller().nativeElement;
          if (anchor) restoreIn(scroller, anchor); else scroller.scrollTop = 0;
        }, {injector: this.injector});
      });
    });
    // A refresh answered while this page shows the list makes a new list: its top. The count stays with the kept
    // list, so one seen when the page (or another list) opens is an old refresh, and the place read to stays.
    let seen: {list: unknown; count: number} | null = null;
    effect(() => {
      const list = this.list(), count = list.refreshed();
      const fresh = seen?.list === list && seen.count !== count;
      seen = {list, count};
      if (fresh) untracked(() => afterNextRender(() => { this.scroller().nativeElement.scrollTop = 0; }, {injector: this.injector}));
    });
  }

  protected refresh(): void {
    this.store.refresh(this.which());
  }

  protected scrolled(): void {
    const scroller = this.scroller().nativeElement;
    this.list().anchor = anchorIn(scroller);
    // After a failed page, scrolling does not ask again for the same cursor: "Try again" does.
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200 && !this.list().error()) this.store.load(this.which(), true);
  }

  protected more(): void {
    this.store.load(this.which(), true);
  }

  /** The read that failed, again: the first page, a Refresh, or the next page. */
  protected retry(): void {
    const failed = this.list().failed;
    if (failed === "refresh") this.store.refresh(this.which());
    else this.store.load(this.which(), failed === "more");
  }
}
