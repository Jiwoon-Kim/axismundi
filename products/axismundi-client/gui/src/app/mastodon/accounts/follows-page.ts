import { Component, ElementRef, Injector, afterNextRender, computed, effect, inject, untracked, viewChild } from "@angular/core";
import { Location, NgTemplateOutlet } from "@angular/common";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, Router, RouterLink } from "@angular/router";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MastodonServer } from "../mastodon-server";
import { shortNumber } from "../notifications/notification-model";
import { MastodonContent, MastodonText } from "../timeline/mastodon-content";
import { ProfileStore } from "../timeline/profile-store";
import { FollowButton } from "./follow-button";
import { RelationshipStore } from "./relationship-store";
import { anchorIn, restoreIn } from "../timeline/scroll-anchor";
import { authorName, handle, profileLink } from "../timeline/timeline-model";
import {
  FOLLOWS_EMPTY, FOLLOWS_HIDDEN_OTHERS, FOLLOWS_REMOTE, FOLLOWS_TITLE, type Follows, accountsTotal, lastActive, listBlock,
  listedFromProfile, meBelongs, remoteDomain, withMeFirst,
} from "./account-list-model";

/**
 * Who follows an account, or whom it follows (`GET /api/v1/accounts/:id/followers|following`), as Mastodon web's
 * Followers and Following columns (features/followers, features/following): the total, then one AccountListItem per
 * account (name, handle, "Follows you", followers, posts, last active, the first verified link), the signed-in
 * account first when it belongs there, and Mastodon's text when the list cannot be shown. Read only: the follow
 * button comes with the next slice. The list and its place are kept on the profile's entry for going back.
 */
@Component({
  imports: [NgTemplateOutlet, RouterLink, MatButton, MatIconButton, MatIcon, MatProgressBar, MatTooltip, ApImageComponent, MastodonContent, MastodonText,
    FollowButton],
  templateUrl: "./follows-page.html",
  styleUrls: ["../timeline/home-page.css", "./follows-page.css"],
})
export class FollowsPage {
  protected readonly server = inject(MastodonServer);
  private readonly store = inject(ProfileStore);
  private readonly relationships = inject(RelationshipStore);
  private readonly location = inject(Location);
  private readonly router = inject(Router);
  private readonly injector = inject(Injector);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  private readonly data = toSignal(this.route.data, {requireSync: true});
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  protected readonly which = computed<Follows>(() => this.data()["which"] === "following" ? "following" : "followers");
  protected readonly id = computed(() => this.params().get("id") ?? "");
  protected readonly entry = computed(() => { this.server.connectionId(); return this.store.entry(this.id()); });
  protected readonly list = computed(() => this.entry().followList(this.which()));
  private readonly me = computed(() => this.server.summary()?.me.id ?? null);
  /** The signed-in account's own profile entry, for its row when it goes first. */
  private readonly mine = computed(() => {
    const me = this.me();
    return me && meBelongs(this.which(), this.relationships.get(this.entry().id)) ? this.store.entry(me) : null;
  });
  protected readonly block = computed(() => {
    const profile = this.entry().profile();
    return profile ? listBlock(profile, this.relationships.get(this.entry().id), this.me(), this.entry().revealed()) : null;
  });
  protected readonly rows = computed(() => {
    if (this.block()) return [];
    const mine = this.mine()?.profile();
    return withMeFirst(this.list().items(), this.me(), mine ? listedFromProfile(mine) : null);
  });
  /** On one's own Followers every row follows, so Mastodon web leaves the badge off there. */
  protected readonly badges = computed(() => !(this.which() === "followers" && this.id() === this.me()));
  /** The account hides its lists and the server sent none: only the signed-in account is shown, with a footer. */
  protected readonly othersHidden = computed(() =>
    !!this.entry().profile()?.hideCollections && this.list().loaded() && !this.list().items().length && !!this.mine());
  protected readonly title = FOLLOWS_TITLE;
  protected readonly emptyText = FOLLOWS_EMPTY;
  protected readonly remoteText = FOLLOWS_REMOTE;
  protected readonly hiddenOthers = FOLLOWS_HIDDEN_OTHERS;
  protected readonly accountsTotal = accountsTotal;
  protected readonly remoteDomain = remoteDomain;
  protected readonly lastActive = lastActive;
  protected readonly shortNumber = shortNumber;
  protected readonly authorName = authorName;
  protected readonly handle = handle;
  protected readonly profileLink = profileLink;
  private readonly inApp = ((this.location.getState() as {navigationId?: number} | null)?.navigationId ?? 1) > 1;

  constructor() {
    // The signed-in account's own profile, for its row first, once the relationship says it belongs there. Apart from
    // the effect below: a relationship that answers late must not set the place again.
    effect(() => {
      const mine = this.mine();
      if (mine) untracked(() => this.store.read(mine));
    });
    // Another account or the other list: read it and put the reader back where they were in it (or at the top).
    effect(() => {
      const entry = this.entry(), which = this.which();
      untracked(() => {
        this.store.read(entry);
        this.relationships.want([entry.id]);
        this.store.loadFollows(entry, which);
        const anchor = entry.followList(which).anchor;
        // Back from a profile: the same row at the same height; a list opened afresh starts at the top.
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
    // After a failed page, scrolling does not ask again for the same cursor: "Try again" does.
    if (scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 1200 && !this.block() && !this.list().error()) this.more();
  }

  protected more(): void {
    this.store.loadFollows(this.entry(), this.which(), true);
  }

  protected retry(): void {
    const entry = this.entry(), list = this.list();
    this.store.read(entry);
    this.store.loadFollows(entry, this.which(), list.loaded());
  }

  /** Mastodon web's LimitedAccountHint "Show profile anyway": for this visit of the app, not saved. */
  protected reveal(): void {
    this.entry().revealed.set(true);
    this.store.loadFollows(this.entry(), this.which());
  }

  protected followsYou(accountId: string): boolean {
    return this.badges() && !!this.relationships.get(accountId)?.followedBy;
  }

  protected back(): void {
    if (this.inApp) this.location.back();
    else void this.router.navigate(profileLink(this.id()));
  }

  protected openLink(url: string | null): void {
    if (url) void openUrl(url).catch(() => {});
  }
}
