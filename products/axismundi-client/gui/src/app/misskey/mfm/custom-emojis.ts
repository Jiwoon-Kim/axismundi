import { Service, inject, signal } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MisskeyServer } from "../misskey-server";

/**
 * This server's custom emoji by name (`emojis`), loaded once per connection as Misskey web's `customEmojisMap`. Local
 * notes name them by shortcode alone; until the list arrives, or if it cannot be read, they show as their shortcode.
 */
@Service()
export class MisskeyCustomEmojis {
  private readonly server = inject(MisskeyServer);
  readonly byName = signal<ReadonlyMap<string, string>>(new Map());
  private loadedFor: number | null = null;

  /** Asks for the list the first time the shown connection needs it. */
  need(): void {
    const connectionId = this.server.connectionId();
    if (connectionId === null || connectionId === this.loadedFor) return;
    this.loadedFor = connectionId;
    this.byName.set(new Map());
    invoke<{name: string; url: string}[]>("misskey_emojis", {connectionId}).then(list => {
      if (this.loadedFor === connectionId) this.byName.set(new Map(list.map(emoji => [emoji.name, emoji.url])));
    }, () => { if (this.loadedFor === connectionId) this.loadedFor = null; });
  }
}
