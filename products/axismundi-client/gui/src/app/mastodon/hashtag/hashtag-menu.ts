import { Component, inject, input, viewChild } from "@angular/core";
import { Router } from "@angular/router";
import { MatMenu, MatMenuItem } from "@angular/material/menu";
import { browseText, tagLink } from "./hashtag-model";

/**
 * Mastodon web's hashtag menu (components/hashtag_menu.tsx), for a body link and a tag chip alike: the trigger binds
 * `[matMenuTriggerFor]="menu.panel()"`.
 */
@Component({
  selector: "app-mastodon-hashtag-menu",
  imports: [MatMenu, MatMenuItem],
  template: `<mat-menu>
    @if (name(); as name) {
      <!-- NON-STANDARD: Mastodon web also offers "Browse posts from @name in #tag", Follow hashtag and Mute; those
           come with the profile's tagged posts and hashtag following. -->
      <button mat-menu-item type="button" (click)="browse(name)">{{ browseText(name) }}</button>
    }
  </mat-menu>`,
})
export class HashtagMenu {
  private readonly router = inject(Router);
  /** The server's spelling of the tag. */
  readonly name = input<string | null>(null);
  readonly panel = viewChild.required(MatMenu);
  protected readonly browseText = browseText;

  protected browse(name: string): void {
    void this.router.navigate(tagLink(name));
  }
}
