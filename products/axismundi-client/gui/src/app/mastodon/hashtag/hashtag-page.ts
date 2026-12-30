import { Component, ElementRef, Injector, afterNextRender, computed, effect, inject, untracked, viewChild } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute } from "@angular/router";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { MastodonServer } from "../mastodon-server";
import { anchorIn, restoreIn } from "../timeline/scroll-anchor";
import { StatusCard } from "../timeline/status-card";
import { accountsIn } from "../timeline/timeline-model";
import { HASHTAG_EMPTY, TAG_TEXT } from "./hashtag-model";
import { TagStore } from "./tag-store";
import { HashtagStore } from "./hashtag-store";

/**
 * Mastodon web's hashtag column (features/hashtag_timeline): the posts with a tag, newest first, as the timeline's
 * cards. Read only here: following the tag comes separately. Opening a post and coming back finds the same place.
 */
@Component({
  selector: "app-mastodon-hashtag-page",
  imports: [MatButton, MatIconButton, MatIcon, MatMenu, MatMenuItem, MatMenuTrigger, MatProgressBar, MatTooltip, StatusCard],
  templateUrl: "./hashtag-page.html",
  styleUrls: ["../timeline/home-page.css", "../timeline/profile-page.css"],
})
export class HashtagPage {
  protected readonly server = inject(MastodonServer);
  private readonly store = inject(HashtagStore);
  private readonly injector = inject(Injector);
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  private readonly params = toSignal(inject(ActivatedRoute).paramMap);
  /** The tag as it was opened: Mastodon web titles the column with it. */
  protected readonly which = computed(() => this.params()?.get("name") ?? "");
  protected readonly empty = HASHTAG_EMPTY;
  protected readonly tags = inject(TagStore);
  protected readonly text = TAG_TEXT;
  /** The tag as the server last answered, for the header's buttons; nothing until it has. */
  protected readonly tag = computed(() => this.tags.state(this.which())?.tag ?? null);
  protected readonly list = computed(() => { this.server.connectionId(); return this.store.list(this.which()); });
  /** For the reply lines: the accounts the list already holds. */
  protected readonly accounts = computed(() => accountsIn(this.list().items()));

  constructor() {
    // Mastodon web reads the tag when the column opens; another connection on the same tag reads it again.
    effect(() => {
      const name = this.which(), connectionId = this.server.connectionId();
      if (connectionId !== null) untracked(() => this.tags.read(name));
    });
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
