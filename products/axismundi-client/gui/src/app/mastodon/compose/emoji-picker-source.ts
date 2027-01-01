import { Component, type Signal, type Type, input } from "@angular/core";
import { MastodonText } from "../timeline/mastodon-content";
import type { MastodonCustomEmoji } from "./emoji-picker-model";

export type CustomEmojiState =
  | {state: "idle"}
  | {state: "loading"}
  | {state: "ready"; emojis: MastodonCustomEmoji[]}
  | {state: "error"; message: string};

/**
 * Where the picker's custom emoji and Recent come from, and how a custom tile is drawn. Each API provides its own
 * (Mastodon's CustomEmojis, Misskey's reaction picker source), so the picker shows emoji and interprets nothing.
 * `MastodonCustomEmoji` is only the tile's shape: shortcode, image URLs and category.
 */
export abstract class EmojiPickerSource {
  abstract readonly list: Signal<CustomEmojiState>;
  abstract readonly recent: Signal<string[]>;
  /** The connection the images are read for (the Rust image loader's trusted server). */
  abstract readonly connection: Signal<number | null>;
  /** Draws one custom tile; given the inputs `emoji` and `connectionId`. */
  abstract readonly tile: Type<unknown>;
  /**
   * Whether the custom groups start folded, each drawn only once opened (as the Unicode groups, which are read per
   * group for the same reason). Misskey folds: misskey.io has 14,720 custom emoji in 549 groups, and drawing them all
   * at once froze the window. Misskey web's picker shows them as closed folders too.
   */
  readonly customFolded: boolean = false;
  /** The most custom matches a search shows, or none: Misskey web stops at 100 (MkEmojiPicker's `max`). */
  readonly customSearchLimit: number | null = null;
  abstract load(): void;
  /** `:shortcode:` for a custom emoji, the sequence for a Unicode one. */
  abstract used(value: string): void;
}

/** A Mastodon custom tile: the emoji as Mastodon content draws it. */
@Component({
  selector: "app-mastodon-emoji-tile",
  imports: [MastodonText],
  template: `<app-mastodon-text aria-hidden="true" [text]="':' + emoji().shortcode + ':'" [emojis]="[emoji()]" [connectionId]="connectionId()" />`,
})
export class MastodonEmojiTile {
  readonly emoji = input.required<MastodonCustomEmoji>();
  readonly connectionId = input<number | null>(null);
}
