import { Component, ElementRef, Injector, afterNextRender, computed, effect, inject, signal, untracked, viewChild } from "@angular/core";
import { DatePipe, Location } from "@angular/common";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, Router, RouterLink } from "@angular/router";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatSlideToggle } from "@angular/material/slide-toggle";
import { MatTabLink, MatTabNav, MatTabNavPanel } from "@angular/material/tabs";
import { MatTooltip } from "@angular/material/tooltip";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MastodonContent, MastodonText } from "./mastodon-content";
import { MastodonServer } from "../mastodon-server";
import { ProfileFilterSetting, ProfileStore } from "./profile-store";
import { anchorIn, restoreIn } from "./scroll-anchor";
import { StatusCard } from "./status-card";
import { FollowButton } from "../accounts/follow-button";
import { type Followable, followableProfile } from "../accounts/account-list-model";
import { FILTER_LABEL, type ProfileListKey, type ProfileTab, accountsIn, authorName, handle, profileLink } from "./timeline-model";

const TABS: {tab: ProfileTab; label: string}[] = [
  {tab: "activity", label: "Activity"},
  {tab: "media", label: "Media"},
];

/**
 * A profile (`GET /api/v1/accounts/:id` and its statuses), the same screen for the signed-in account and anyone else,
 * as Mastodon web's: header image, avatar, name and handle, bio, fields, counts, then Activity (pinned first, read
 * through the "Show replies" / "Show boosts" switches) and Media. Each combination keeps its own posts, cursor and
 * place, so switching back costs no request. Read only: following and editing come later.
 */
@Component({
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatProgressBar, MatSlideToggle, MatTabNav, MatTabLink, MatTabNavPanel,
    MatTooltip, ApImageComponent, MastodonContent, MastodonText, StatusCard, FollowButton],
  host: {"(document:pointerdown)": "outside($event)"},
  templateUrl: "./profile-page.html",
  styleUrls: ["./home-page.css", "./profile-page.css"],
})
export class ProfilePage {
  protected readonly server = inject(MastodonServer);
  private readonly store = inject(ProfileStore);
  protected readonly setting = inject(ProfileFilterSetting);
  protected readonly filterLabel = FILTER_LABEL;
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
    return tab === "media" ? tab : "activity";
  });
  /** The list on screen: Media, or Activity under the switches as they stand on this device. */
  protected readonly key = computed<ProfileListKey>(() => this.tab() === "media" ? "media" : this.setting.key());
  protected readonly entry = computed(() => { this.server.connectionId(); return this.store.entry(this.id()); });
  protected readonly list = computed(() => this.entry().list(this.key()));
  /** For the reply lines: the accounts this list already holds. */
  protected readonly accounts = computed(() => accountsIn([...this.list().pinned(), ...this.list().items()]));
  protected readonly own = computed(() => this.id() === this.server.summary()?.me.id);
  /** The header's follow button reads the profile; one object per profile, not one per change detection. */
  protected readonly followable = computed<Followable | null>(() => {
    const profile = this.entry().profile();
    return profile ? followableProfile(profile) : null;
  });
  protected readonly authorName = authorName;
  protected readonly handle = handle;
  protected readonly profileLink = profileLink;
  private readonly inApp = ((this.location.getState() as {navigationId?: number} | null)?.navigationId ?? 1) > 1;

  constructor() {
    // First open of a profile: its header at the top once it arrives, whatever moved the view while it loaded.
    effect(() => {
      const entry = this.entry(), list = this.list();
      if (!entry.profile() || untracked(() => list.anchor) || this.keepPlace !== null) return;
      afterNextRender(() => { if (!list.anchor) this.scroller().nativeElement.scrollTop = 0; }, {injector: this.injector});
    });
    effect(() => {
      const entry = this.entry(), key = this.key();
      untracked(() => {
        this.store.read(entry);
        this.store.load(entry, key);
        const anchor = entry.list(key).anchor, keep = this.keepPlace;
        // A switch flipped in the popover: the filter row stays where it is on screen and only the list under it
        // changes, as Mastodon web. Otherwise (back to this profile or tab) the same post at the same height, or the top.
        afterNextRender(() => {
          const scroller = this.scroller().nativeElement;
          if (keep !== null) {
            const row = scroller.querySelector(".filters");
            if (row) scroller.scrollTop += row.getBoundingClientRect().top - keep;
            this.keepPlace = null;
          } else if (anchor) restoreIn(scroller, anchor); else scroller.scrollTop = 0;
        }, {injector: this.injector});
      });
    });
  }

  protected scrolled(): void {
    const scroller = this.scroller().nativeElement;
    this.list().anchor = anchorIn(scroller);
    // After a failed page, scrolling does not ask again for the same cursor: "Try again" does.
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200 && !this.list().error()) this.store.load(this.entry(), this.key(), true);
  }

  /** The switches' panel. A change shows that combination's own list at once (its posts, if it was read). */
  protected readonly filtersOpen = signal(false);
  /** Where the filter row was on screen when a switch flipped; the next render puts it back there. */
  private keepPlace: number | null = null;

  protected flip(bit: "replies" | "boosts", on: boolean): void {
    this.keepPlace = this.scroller().nativeElement.querySelector(".filters")?.getBoundingClientRect().top ?? null;
    this.setting.set(bit, on);
  }

  /** A press outside closes the popover and still does what it does there (opens the post under it): Mastodon web
   *  lays no scrim. */
  protected outside(event: Event): void {
    if (this.filtersOpen() && !(event.target as Element).closest?.(".filters")) this.filtersOpen.set(false);
  }

  protected closeFilters(button: {focus(): void}): void {
    if (!this.filtersOpen()) return;
    this.filtersOpen.set(false);
    button.focus();
  }

  /** Try again after a failed read: the profile, then the tab's first page (or its next one). */
  protected retry(): void {
    const entry = this.entry(), list = this.list();
    this.store.read(entry);
    this.store.load(entry, this.key(), list.loaded());
  }

  protected more(): void {
    this.store.load(this.entry(), this.key(), true);
  }

  protected back(): void {
    if (this.inApp) this.location.back();
    else void this.router.navigate(["/mastodon/home"]);
  }

  protected openLink(url: string | null): void {
    if (url) void openUrl(url).catch(() => {});
  }
}
