import { Component, inject } from "@angular/core";
import { RouterLink, RouterLinkActive, RouterOutlet } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MatListItem, MatListItemIcon, MatListItemTitle, MatNavList } from "@angular/material/list";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { WordPressSite } from "./wordpress-site";

/**
 * The WordPress destination: the site, then its sections in a side panel (docs/BRIEF-WP-REST-POSTS.md). Sections are
 * the post types this app can read that the site advertised, then Media. Beside the content in a large window, a
 * drawer opened from each section's header below that, as Mail's mailboxes. The rail still has one WordPress entry.
 */
@Component({
  imports: [RouterOutlet, RouterLink, RouterLinkActive, MatIcon, MatNavList, MatListItem, MatListItemIcon,
    MatListItemTitle, MatSidenav, MatSidenavContainer, MatSidenavContent],
  templateUrl: "./wordpress-shell.html",
  styleUrl: "./wordpress-shell.css",
})
export class WordPressShell {
  protected readonly site = inject(WordPressSite);
}
