import { Component, ElementRef, Injector, afterNextRender, computed, effect, inject, untracked, viewChild } from "@angular/core";
import { DatePipe, Location } from "@angular/common";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, Router, RouterLink } from "@angular/router";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTabLink, MatTabNav, MatTabNavPanel } from "@angular/material/tabs";
import { MatTooltip } from "@angular/material/tooltip";
import { ActivitypubBodyComponent } from "../../activitypub/activitypub-body.component";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MastodonServer } from "../mastodon-server";
import { ProfileStore } from "./profile-store";
import { anchorIn, restoreIn } from "./scroll-anchor";
import { StatusCard } from "./status-card";
import { type ProfileTab, authorName, handle, profileLink } from "./timeline-model";

const TABS: {tab: ProfileTab; label: string}[] = [
  {tab: "posts", label: "Posts"},
  {tab: "replies", label: "Posts and replies"},
  {tab: "media", label: "Media"},
];

/**
 * A profile (`GET /api/v1/accounts/:id` and its statuses), the same screen for the signed-in account and anyone else,
 * as Mastodon web's: header image, avatar, name and handle, bio, fields, counts, then Posts (pinned first) /
 * Posts and replies / Media in the reading column. Read only: following and editing come later.
 */
@Component({
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatProgressBar, MatTabNav, MatTabLink, MatTabNavPanel,
    MatTooltip, ActivitypubBodyComponent, ApImageComponent, StatusCard],
  templateUrl: "./profile-page.html",
  styleUrls: ["./home-page.css", "./profile-page.css"],
})
export class ProfilePage {
  protected readonly server = inject(MastodonServer);
  private readonly store = inject(ProfileStore);
  private readonly location = inject(Location);
  private readonly router = inject(Router);
  private readonly injector = inject(Injector);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  protected readonly tabs = TABS;
  protected readonly id = computed(() => this.params().get("id") ?? "");
  protected readonly tab = computed<ProfileTab>(() => {
    const tab = this.query().get("tab");
    return tab === "replies" || tab === "media" ? tab : "posts";
  });
  protected readonly entry = computed(() => { this.server.connectionId(); return this.store.entry(this.id()); });
  protected readonly list = computed(() => this.entry().lists[this.tab()]);
  protected readonly own = computed(() => this.id() === this.server.summary()?.me.id);
  protected readonly authorName = authorName;
  protected readonly handle = handle;
  protected readonly profileLink = profileLink;
  protected readonly noImages = () => false;
  private readonly inApp = ((this.location.getState() as {navigationId?: number} | null)?.navigationId ?? 1) > 1;

  constructor() {
    // First open of a profile: its header at the top once it arrives, whatever moved the view while it loaded.
    effect(() => {
      const entry = this.entry(), tab = this.tab();
      if (!entry.profile() || untracked(() => entry.lists[tab].anchor)) return;
      afterNextRender(() => { if (!entry.lists[tab].anchor) this.scroller().nativeElement.scrollTop = 0; }, {injector: this.injector});
    });
    effect(() => {
      const entry = this.entry(), tab = this.tab();
      untracked(() => {
        this.store.read(entry);
        this.store.load(entry, tab);
        const anchor = entry.lists[tab].anchor;
        // Back to this profile or tab: the same post at the same height (the top when there is none yet).
        afterNextRender(() => {
          const scroller = this.scroller().nativeElement;
          if (anchor) restoreIn(scroller, anchor); else scroller.scrollTop = 0;
        }, {injector: this.injector});
      });
    });
  }

  protected scrolled(): void {
    const scroller = this.scroller().nativeElement;
    this.list().anchor = anchorIn(scroller);
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200) this.store.load(this.entry(), this.tab(), true);
  }

  /** Try again after a failed read: the profile, then the tab's first page (or its next one). */
  protected retry(): void {
    const entry = this.entry(), list = this.list();
    this.store.read(entry);
    this.store.load(entry, this.tab(), list.loaded());
  }

  protected more(): void {
    this.store.load(this.entry(), this.tab(), true);
  }

  protected back(): void {
    if (this.inApp) this.location.back();
    else void this.router.navigate(["/mastodon/home"]);
  }

  protected openLink(url: string | null): void {
    if (url) void openUrl(url).catch(() => {});
  }
}
