import { Component, Directive, effect, inject, input, untracked, viewChild } from "@angular/core";
import { Router } from "@angular/router";
import { MatDivider } from "@angular/material/divider";
import { MatMenu, MatMenuContent, MatMenuItem } from "@angular/material/menu";
import { TAG_TEXT, browseText, tagLink } from "./hashtag-model";
import { TagStore } from "./tag-store";

/** Reads the tag when the menu's content is made, that is each time it opens, as Mastodon web's useHashtag does. */
@Directive({selector: "[appMastodonReadTag]"})
export class ReadTag {
  readonly appMastodonReadTag = input.required<string>();
  private readonly tags = inject(TagStore);
  constructor() {
    effect(() => {
      const name = this.appMastodonReadTag();
      untracked(() => this.tags.read(name));
    });
  }
}

/**
 * Mastodon web's hashtag menu (components/hashtag_menu.tsx), for a body link and a tag chip alike: the trigger binds
 * `[matMenuTriggerFor]="menu.panel()"`. Its items sit in this template, where MatMenu finds them for the keyboard.
 */
@Component({
  selector: "app-mastodon-hashtag-menu",
  imports: [MatMenu, MatMenuContent, MatMenuItem, MatDivider, ReadTag],
  template: `<mat-menu>
    <ng-template matMenuContent>
      @if (name(); as name) {
        <ng-container [appMastodonReadTag]="name" />
        @let tag = tags.state(name)?.tag;
        <!-- NON-STANDARD: Mastodon web shows only "Loading…" until the tag is read. Browsing needs nothing read, so it
             is here at once and takes the focus; Follow or Unfollow joins it once the server answers (never, if the
             read fails). Also not here: "Browse posts from @name in #tag" and "Mute #tag" (a link to its filter
             settings), which come with the profile's tagged posts and filters. -->
        <button mat-menu-item type="button" (click)="browse(tag?.name ?? name)">{{ browseText(tag?.name ?? name) }}</button>
        @if (tag) {
          <mat-divider />
          <button mat-menu-item type="button" [disabled]="tags.isWriting(name)" (click)="tags.follow(tag.name, !tag.following)">
            {{ tag.following ? text.unfollow : text.follow }}</button>
        }
      }
    </ng-template>
  </mat-menu>`,
})
export class HashtagMenu {
  private readonly router = inject(Router);
  protected readonly tags = inject(TagStore);
  /** The tag as the post spells it; the menu shows the server's name once read. */
  readonly name = input<string | null>(null);
  readonly panel = viewChild.required(MatMenu);
  protected readonly text = TAG_TEXT;
  protected readonly browseText = browseText;

  protected browse(name: string): void {
    void this.router.navigate(tagLink(name));
  }
}
