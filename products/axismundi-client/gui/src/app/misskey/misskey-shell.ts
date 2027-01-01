import { Component, inject } from "@angular/core";
import { RouterLink, RouterLinkActive, RouterOutlet } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MatListItem, MatListItemIcon, MatListItemTitle, MatNavList } from "@angular/material/list";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { MisskeyServer } from "./misskey-server";

/**
 * The Misskey destination (docs/DESIGN-MISSKEY-NOTES.md): the server, then its sections in a side panel, as Mastodon
 * and WordPress. Misskey web's navigation starts with Timeline; the other sections join when they work.
 */
@Component({
  imports: [RouterOutlet, RouterLink, RouterLinkActive, MatIcon, MatNavList, MatListItem, MatListItemIcon, MatListItemTitle,
    MatSidenav, MatSidenavContainer, MatSidenavContent],
  templateUrl: "./misskey-shell.html",
  styleUrls: ["../wordpress/wordpress-shell.css"],
})
export class MisskeyShell {
  protected readonly server = inject(MisskeyServer);
}
