import { Component, effect, inject, signal, untracked } from "@angular/core";
import { RouterLink, RouterLinkActive, RouterOutlet } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MatFabButton } from "@angular/material/button";
import { Composer } from "./compose/composer";
import { ComposeBar } from "./compose/compose-bar";
import { MatListItem, MatListItemIcon, MatListItemMeta, MatListItemTitle, MatListSubheaderCssMatStyler, MatNavList } from "@angular/material/list";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { MastodonServer } from "./mastodon-server";
import { TAG_TEXT, tagLink } from "./hashtag/hashtag-model";
import { TagStore } from "./hashtag/tag-store";

/**
 * The Mastodon destination (docs/DESIGN-MASTODON-CONNECTION.md): the server, then its sections in a side panel, as
 * WordPress. Home comes first for every account; administration, read only, under it for a role that allows it.
 * Search and other timelines join the menu when they work.
 */
import { NotificationFeed } from "./notifications/notification-feed";
import { capped } from "./notifications/notification-model";
@Component({
  imports: [MatFabButton, ComposeBar, RouterOutlet, RouterLink, RouterLinkActive, MatIcon, MatListItemMeta, MatNavList, MatListItem, MatListItemIcon, MatListItemTitle,
    MatListSubheaderCssMatStyler, MatSidenav, MatSidenavContainer, MatSidenavContent],
  templateUrl: "./mastodon-shell.html",
  styleUrls: ["../wordpress/wordpress-shell.css"],
  styles: `.sections h2[matSubheader] { margin: 8px 0 0; padding-inline: 16px; font: var(--mat-sys-title-small);
    color: var(--mat-sys-on-surface-variant); }
    /* M3 navigation drawer: 12dp between the label and its badge (MDC's end slot keeps 28px). */
    .mdc-list-item__end.count { margin-inline-start: 12px; }
    .count > span:first-child { display: inline-block; min-inline-size: 16px; padding: 0 4px; box-sizing: border-box; border-radius: 8px;
      background: var(--mat-sys-error); color: var(--mat-sys-on-error); font: var(--mat-sys-label-small); line-height: 16px; text-align: center; }
    .followed { border-block-start: 1px solid var(--mat-sys-outline-variant); margin-block-start: 8px; padding-block-start: 8px; }
    .section-title { display: flex; align-items: center; justify-content: space-between; inline-size: 100%; min-block-size: 48px;
      padding: 0 16px; border: 0; border-radius: 24px; background: none; color: var(--mat-sys-on-surface-variant);
      font: var(--mat-sys-title-small); cursor: pointer; }
    .section-title:hover { background: color-mix(in srgb, var(--mat-sys-on-surface) 8%, transparent); }
    .section-title:focus-visible { outline: 2px solid var(--mat-sys-secondary); outline-offset: -2px; }
    .new-post { padding: 4px 12px 12px; }
    .new-post button, .new-post-fab { padding-inline: 16px; }
    .new-post-fab { position: fixed; inset-inline-end: 16px; inset-block-end: 16px; z-index: 5; }`,
})
export class MastodonShell {
  protected readonly server = inject(MastodonServer);
  protected readonly composer = inject(Composer);
  /** The server's unread count (`/api/v2/notifications/unread_count`), as Mastodon web's counter on the bell. */
  protected readonly inbox = inject(NotificationFeed);
  protected readonly capped = capped;
  protected readonly tags = inject(TagStore);
  protected readonly text = TAG_TEXT;
  protected readonly tagLink = tagLink;
  /** Open unless folded before, kept per connection as Mastodon web keeps it per account. */
  protected readonly tagsOpen = signal(true);

  constructor() {
    effect(() => {
      const id = this.server.connectionId();
      untracked(() => {
        this.tagsOpen.set(id === null || localStorage.getItem(this.foldKey(id)) !== "folded");
        this.tags.loadFollowed();
      });
    });
  }

  private foldKey(connectionId: number): string {
    return `mastodon-followed-hashtags-${connectionId}`;
  }

  protected toggleTags(): void {
    const id = this.server.connectionId(), open = !this.tagsOpen();
    this.tagsOpen.set(open);
    if (id === null) return;
    if (open) localStorage.removeItem(this.foldKey(id)); else localStorage.setItem(this.foldKey(id), "folded");
  }

  protected readonly labels = {reports: {label: "Reports", icon: "flag"}, accounts: {label: "Accounts", icon: "manage_accounts"}};
}
