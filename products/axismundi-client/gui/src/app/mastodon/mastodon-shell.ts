import { Component, inject } from "@angular/core";
import { RouterLink, RouterLinkActive, RouterOutlet } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MatListItem, MatListItemIcon, MatListItemMeta, MatListItemTitle, MatListSubheaderCssMatStyler, MatNavList } from "@angular/material/list";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { MastodonServer } from "./mastodon-server";

/**
 * The Mastodon destination (docs/DESIGN-MASTODON-CONNECTION.md): the server, then its sections in a side panel, as
 * WordPress. Home comes first for every account; administration, read only, under it for a role that allows it.
 * Search and other timelines join the menu when they work.
 */
import { NotificationFeed } from "./notifications/notification-feed";
import { capped } from "./notifications/notification-model";
@Component({
  imports: [RouterOutlet, RouterLink, RouterLinkActive, MatIcon, MatListItemMeta, MatNavList, MatListItem, MatListItemIcon, MatListItemTitle,
    MatListSubheaderCssMatStyler, MatSidenav, MatSidenavContainer, MatSidenavContent],
  templateUrl: "./mastodon-shell.html",
  styleUrls: ["../wordpress/wordpress-shell.css"],
  styles: `.sections h2[matSubheader] { margin: 8px 0 0; padding-inline: 16px; font: var(--mat-sys-title-small);
    color: var(--mat-sys-on-surface-variant); }
    /* M3 navigation drawer: 12dp between the label and its badge (MDC's end slot keeps 28px). */
    .mdc-list-item__end.count { margin-inline-start: 12px; }
    .count > span:first-child { display: inline-block; min-inline-size: 16px; padding: 0 4px; box-sizing: border-box; border-radius: 8px;
      background: var(--mat-sys-error); color: var(--mat-sys-on-error); font: var(--mat-sys-label-small); line-height: 16px; text-align: center; }`,
})
export class MastodonShell {
  protected readonly server = inject(MastodonServer);
  /** The server's unread count (`/api/v2/notifications/unread_count`), as Mastodon web's counter on the bell. */
  protected readonly inbox = inject(NotificationFeed);
  protected readonly capped = capped;
  protected readonly labels = {reports: {label: "Reports", icon: "flag"}, accounts: {label: "Accounts", icon: "manage_accounts"}};
}
