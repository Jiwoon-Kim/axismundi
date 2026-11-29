import { Component, inject } from "@angular/core";
import { RouterLink, RouterLinkActive, RouterOutlet } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MatTabLink, MatTabNav, MatTabNavPanel } from "@angular/material/tabs";
import { WordPressSite } from "./wordpress-site";

/**
 * The WordPress destination: the site, then its sections (docs/BRIEF-WP-REST-POSTS.md). Sections are the post
 * types this app can read that the site advertised, then Media. The rail still has one WordPress entry.
 */
@Component({
  imports: [RouterOutlet, RouterLink, RouterLinkActive, MatIcon, MatTabNav, MatTabLink, MatTabNavPanel],
  templateUrl: "./wordpress-shell.html",
  styleUrl: "./wordpress-shell.css",
})
export class WordPressShell {
  protected readonly site = inject(WordPressSite);
}
