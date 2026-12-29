import { Component, inject } from "@angular/core";
import { RouterLink, RouterLinkActive, RouterOutlet } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MatListItem, MatListItemIcon, MatListItemTitle, MatListSubheaderCssMatStyler, MatNavList } from "@angular/material/list";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { MastodonServer } from "./mastodon-server";

/**
 * The Mastodon destination (docs/DESIGN-MASTODON-CONNECTION.md): the server, then its sections in a side panel, as
 * WordPress. Home comes first for every account; administration, read only, under it for a role that allows it.
 * Search, notifications and other timelines join the menu when they work.
 */
@Component({
  imports: [RouterOutlet, RouterLink, RouterLinkActive, MatIcon, MatNavList, MatListItem, MatListItemIcon, MatListItemTitle,
    MatListSubheaderCssMatStyler, MatSidenav, MatSidenavContainer, MatSidenavContent],
  templateUrl: "./mastodon-shell.html",
  styleUrls: ["../wordpress/wordpress-shell.css"],
  styles: `.sections h2[matSubheader] { margin: 8px 0 0; padding-inline: 16px; font: var(--mat-sys-title-small);
    color: var(--mat-sys-on-surface-variant); }`,
})
export class MastodonShell {
  protected readonly server = inject(MastodonServer);
  protected readonly labels = {reports: {label: "Reports", icon: "flag"}, accounts: {label: "Accounts", icon: "manage_accounts"}};
}
