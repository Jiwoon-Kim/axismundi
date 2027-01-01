import { Service, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import { type MastodonCustomEmoji, readRecent, rememberRecent } from "./emoji-picker-model";
import { type CustomEmojiState, EmojiPickerSource, MastodonEmojiTile } from "./emoji-picker-source";

export type { CustomEmojiState } from "./emoji-picker-source";

/**
 * The connected server's custom emoji for the composer's picker, read when the picker first opens (as Mastodon web
 * loads them on demand) and kept for the connection; and what this account picked lately, custom and Unicode alike.
 * NON-STANDARD: Mastodon web keeps its picker history in the account's web settings on the server; this app keeps
 * it on this device, per connection.
 */
@Service()
export class CustomEmojis extends EmojiPickerSource {
  private readonly server = inject(MastodonServer);
  readonly connection = this.server.connectionId;
  readonly tile = MastodonEmojiTile;
  readonly list = signal<CustomEmojiState>({state: "idle"});
  readonly recent = signal<string[]>([]);
  private connectionId: number | null = null;
  private generation = 0;

  constructor() {
    super();
    effect(() => {
      const id = this.server.connectionId();
      untracked(() => this.settle(id));
    });
  }

  private settle(id: number | null): void {
    if (id === this.connectionId) return;
    this.connectionId = id;
    this.generation++;
    this.list.set({state: "idle"});
    this.recent.set(id === null ? [] : readRecent(this.read(id)));
  }

  /** Reads the list unless it is there or on its way; after a failure, reads it again. */
  load(): void {
    const connectionId = this.connectionId, state = this.list().state;
    if (connectionId === null || state === "loading" || state === "ready") return;
    const generation = this.generation;
    this.list.set({state: "loading"});
    void invoke<MastodonCustomEmoji[]>("mastodon_custom_emojis", {connectionId}).then(
      emojis => { if (generation === this.generation) this.list.set({state: "ready", emojis}); },
      error => { if (generation === this.generation) this.list.set({state: "error", message: errorText(error, "the custom emoji")}); });
  }

  /** Mastodon web's emojiUse: `:shortcode:` for a custom emoji, the sequence for a Unicode one. */
  used(value: string): void {
    const id = this.connectionId;
    if (id === null) return;
    this.recent.update(recent => rememberRecent(recent, value));
    try { localStorage.setItem(this.key(id), JSON.stringify(this.recent())); } catch { /* The list stays for this run. */ }
  }

  private key(id: number): string { return `axismundi.mastodon.emoji-recent.${id}`; }
  private read(id: number): string | null {
    try { return localStorage.getItem(this.key(id)); } catch { return null; }
  }
}
