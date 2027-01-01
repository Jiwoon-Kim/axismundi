import { Component, computed, inject, input, viewChild } from "@angular/core";
import { MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatMenu, MatMenuContent, MatMenuTrigger } from "@angular/material/menu";
import { MatTooltip } from "@angular/material/tooltip";
import { EmojiPicker, type EmojiPick } from "../../mastodon/compose/emoji-picker";
import { EmojiPickerSource } from "../../mastodon/compose/emoji-picker-source";
import type { MisskeyNote } from "../notes/note-model";
import { MisskeyPickerEmojis } from "./picker-source";
import { MisskeyReacting } from "./reacting";

/**
 * MkNote's reaction button: a plus that opens the reaction picker; a minus, once this account reacted, that takes
 * the reaction off; a heart on a note that takes only likes (with the count, as Misskey shows it there).
 */
@Component({
  selector: "app-misskey-react-button",
  imports: [MatIconButton, MatIcon, MatMenu, MatMenuContent, MatMenuTrigger, MatTooltip, EmojiPicker],
  providers: [MisskeyPickerEmojis, {provide: EmojiPickerSource, useExisting: MisskeyPickerEmojis}],
  template: `
    @let a = appear();
    @if (reacting.blocked(); as reason) {
      <!-- Not asked for write:reactions: no picker and no click. The reason shows on hover and on keyboard focus
           (disabledInteractive keeps it focusable) and is its accessible name. -->
      <button matIconButton type="button" disabled disabledInteractive [class.like]="likeOnly()" [class.on]="a.myReaction"
        [attr.aria-label]="reason" [matTooltip]="reason"><mat-icon aria-hidden="true">{{ likeOnly() ? "favorite" : a.myReaction ? "remove" : "add" }}</mat-icon></button>
      @if (likeOnly() && a.reactionCount) { <span class="count">{{ a.reactionCount }}</span> }
    } @else if (likeOnly()) {
      <button matIconButton type="button" class="like" [class.on]="a.myReaction" [attr.aria-pressed]="!!a.myReaction" [disabled]="busy()" (click)="like()"
        [attr.aria-label]="a.myReaction ? 'Remove like' : 'Like'" [title]="a.myReaction ? 'Remove like' : 'Like'">
        <mat-icon aria-hidden="true">favorite</mat-icon></button>
      @if (a.reactionCount) { <span class="count">{{ a.reactionCount }}</span> }
    } @else if (a.myReaction) {
      <button matIconButton type="button" class="on" [disabled]="busy()" (click)="reacting.unreact(a)"
        aria-label="Remove reaction" title="Remove reaction"><mat-icon aria-hidden="true">remove</mat-icon></button>
    } @else {
      <button matIconButton type="button" [disabled]="busy()" [matMenuTriggerFor]="menu" (menuOpened)="opened()"
        aria-label="React" title="React"><mat-icon aria-hidden="true">add</mat-icon></button>
      <!-- The picker is made when the menu opens (matMenuContent), not with every note: content projected straight into
           mat-menu is created at once, and a server with 14,720 custom emoji (misskey.io) made that many tiles per note. -->
      <mat-menu #menu="matMenu" class="mastodon-emoji-menu">
        <ng-template matMenuContent><app-mastodon-emoji-picker #picker (picked)="picked($event)" /></ng-template>
      </mat-menu>
    }`,
  styles: `:host { display: inline-flex; align-items: center; }
    .on { color: var(--mat-sys-primary); }
    /* ti-heart-filled in Misskey's love colour once liked; the outline heart before. */
    .like.on { color: var(--mat-sys-error); }
    .like.on mat-icon { font-variation-settings: 'FILL' 1; }
    .count { font: var(--mat-sys-body-small); margin-inline-start: -4px; }`,
})
export class MisskeyReactButton {
  /** The note as listed: the picker's target (a renote's own author counts for local-only emoji). */
  readonly note = input.required<MisskeyNote>();
  /** The note reacted to, as shown. */
  readonly appear = input.required<MisskeyNote>();
  protected readonly reacting = inject(MisskeyReacting);
  private readonly source = inject(MisskeyPickerEmojis);
  private readonly picker = viewChild<EmojiPicker>("picker");
  private readonly trigger = viewChild(MatMenuTrigger);
  protected readonly likeOnly = computed(() => this.appear().reactionAcceptance === "likeOnly");
  protected readonly busy = computed(() => this.reacting.busy().has(this.appear().id));

  protected opened(): void {
    this.source.target.set(this.note());
    this.picker()?.open();
  }

  protected picked(pick: EmojiPick): void {
    this.trigger()?.closeMenu();
    const reaction = pick.pick.kind === "custom" ? `:${pick.pick.emoji.shortcode}:` : pick.pick.item.emoji;
    void this.reacting.react(this.appear(), reaction);
  }

  protected like(): void {
    const a = this.appear();
    void (a.myReaction ? this.reacting.unreact(a) : this.reacting.react(a, "❤️"));
  }
}
