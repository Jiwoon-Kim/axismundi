import { Component, Injectable, computed, inject, input, signal } from "@angular/core";
import { type CustomEmojiState, EmojiPickerSource } from "../../mastodon/compose/emoji-picker-source";
import type { MastodonCustomEmoji } from "../../mastodon/compose/emoji-picker-model";
import { readRecent, rememberRecent } from "../../mastodon/compose/emoji-picker-model";
import { MisskeyCustomEmoji } from "../mfm/custom-emoji";
import { MisskeyCustomEmojis } from "../mfm/custom-emojis";
import { MisskeyServer } from "../misskey-server";
import type { MisskeyNote } from "../notes/note-model";
import { canPick } from "./reaction-model";

/** A Misskey custom tile: the emoji through the Misskey image part, at the tile's 1.25em. */
@Component({
  selector: "app-misskey-emoji-tile",
  imports: [MisskeyCustomEmoji],
  template: `<app-misskey-custom-emoji class="normal" [name]="emoji().shortcode" [url]="emoji().url" [connectionId]="connectionId()" />`,
  styles: `:host { display: inline-flex; line-height: 1; pointer-events: none; }
    app-misskey-custom-emoji ::ng-deep span { font: var(--mat-sys-label-small); overflow-wrap: anywhere; }`,
})
export class MisskeyEmojiTile {
  readonly emoji = input.required<MastodonCustomEmoji>();
  readonly connectionId = input<number | null>(null);
}

/**
 * The reaction picker's emoji for one note: this server's custom emoji the account may react with there
 * (checkReactionPermissions, as MkEmojiPicker filters for its target note), and Recent, kept per connection on this
 * device. NON-STANDARD: Misskey web's picker (MkEmojiPicker) has its own layout, pinned reactions and history kept
 * on the server; this is the app's picker, and aliases are not searched.
 */
@Injectable()
export class MisskeyPickerEmojis extends EmojiPickerSource {
  private readonly server = inject(MisskeyServer);
  private readonly custom = inject(MisskeyCustomEmojis);
  readonly connection = this.server.connectionId;
  readonly tile = MisskeyEmojiTile;
  /** The note as listed (a renote's own author counts for local-only emoji). */
  readonly target = signal<MisskeyNote | null>(null);
  /** Folded custom groups, as MkEmojiPicker's folders: a server can have tens of thousands of emoji. */
  override readonly customFolded = true;
  override readonly customSearchLimit = 100;
  readonly recent = signal<string[]>([]);
  readonly list = computed<CustomEmojiState>(() => {
    const state = this.custom.state(), note = this.target();
    if (state.state !== "ready") return state.state === "error" ? {state: "error", message: state.message} : state;
    const roles = this.server.summary()?.me.roles.map(role => role.id) ?? [];
    const emojis = state.emojis.filter(emoji => !note || canPick(emoji, note, roles))
      .map(emoji => ({shortcode: emoji.name, url: emoji.url, staticUrl: emoji.url, category: emoji.category}));
    return {state: "ready", emojis};
  });

  load(): void {
    this.custom.need();
    const id = this.server.connectionId();
    this.recent.set(id === null ? [] : readRecent(this.read(id)));
  }

  used(value: string): void {
    const id = this.server.connectionId();
    if (id === null) return;
    this.recent.update(recent => rememberRecent(recent, value));
    try { localStorage.setItem(this.key(id), JSON.stringify(this.recent())); } catch { /* The list stays for this run. */ }
  }

  private key(id: number): string { return `axismundi.misskey.reaction-recent.${id}`; }
  private read(id: number): string | null {
    try { return localStorage.getItem(this.key(id)); } catch { return null; }
  }
}
