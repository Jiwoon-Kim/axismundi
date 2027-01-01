import { Service, computed, inject, signal } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MisskeyServer } from "../misskey-server";

/** One of this server's custom emoji, as `emojis` lists it (`EmojiSimple`). */
export type MisskeyEmoji = {
  name: string;
  url: string;
  category: string | null;
  aliases: string[];
  localOnly: boolean;
  isSensitive: boolean;
  roleIdsThatCanBeUsedThisEmojiAsReaction: string[];
};

export type MisskeyEmojiState =
  | {state: "idle"}
  | {state: "loading"}
  | {state: "ready"; emojis: MisskeyEmoji[]}
  | {state: "error"; message: string};

/**
 * This server's custom emoji (`emojis`), loaded once per connection as Misskey web's `customEmojisMap`. Local notes
 * and reactions name them by shortcode alone; until the list arrives, or if it cannot be read, they show as text.
 */
@Service()
export class MisskeyCustomEmojis {
  private readonly server = inject(MisskeyServer);
  readonly state = signal<MisskeyEmojiState>({state: "idle"});
  readonly byName = computed<ReadonlyMap<string, string>>(() => {
    const state = this.state();
    return state.state === "ready" ? new Map(state.emojis.map(emoji => [emoji.name, emoji.url])) : new Map();
  });
  private loadedFor: number | null = null;

  /** Asks for the list the first time the shown connection needs it; after a failure, asks again. */
  need(): void {
    const connectionId = this.server.connectionId();
    const current = this.state().state;
    if (connectionId === null || (connectionId === this.loadedFor && current !== "error")) return;
    this.loadedFor = connectionId;
    this.state.set({state: "loading"});
    invoke<MisskeyEmoji[]>("misskey_emojis", {connectionId}).then(
      emojis => { if (this.loadedFor === connectionId) this.state.set({state: "ready", emojis}); },
      error => { if (this.loadedFor === connectionId) this.state.set({state: "error", message: String(error)}); });
  }
}
