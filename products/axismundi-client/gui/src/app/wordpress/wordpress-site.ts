import { Service, computed, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { ConnectionService } from "../connection.service";
import { type WpType, readableTypes } from "./posts/posts-model";

export interface WordPressMe {user: {id?: number; name?: string} | null; uploadFiles: boolean | null; editPosts: boolean | null;
  publishPosts: boolean | null; error: unknown}

/**
 * The WordPress site of the connection shown in the app: its host, the post types it advertised (wp_types, asked
 * once per connection) and who is signed in (wp_me). Another connection starts over; nothing of the last one stays.
 */
@Service()
export class WordPressSite {
  private readonly connection = inject(ConnectionService);
  readonly connectionId = computed(() => {
    const connected = this.connection.connected();
    return connected?.wordpress ? connected.id : null;
  });
  /** The server URL; its host names the site (`connected().wordpress` is the user's name, not the site's). */
  readonly server = computed(() => this.connection.connected()?.server ?? null);
  readonly host = computed(() => {
    const server = this.server() ?? "";
    try { return new URL(server).host; } catch { return server; }
  });
  readonly types = signal<WpType[] | null>(null);
  readonly typesError = signal<string | null>(null);
  readonly me = signal<WordPressMe | null>(null);
  /** Advertised ∧ readable here, in the app's order. Empty until wp_types answers. */
  readonly readable = computed(() => readableTypes(this.types() ?? []));

  constructor() {
    effect(() => {
      const id = this.connectionId();
      untracked(() => {
        this.types.set(null);
        this.typesError.set(null);
        this.me.set(null);
        if (id === null) return;
        void invoke<WpType[]>("wp_types", {connectionId: id}).then(
          types => { if (id === this.connectionId()) this.types.set(types); },
          error => { if (id === this.connectionId()) this.typesError.set(String((error as {message?: string})?.message ?? error)); });
        void invoke<WordPressMe>("wp_me", {connectionId: id}).then(me => { if (id === this.connectionId()) this.me.set(me); }, () => undefined);
      });
    });
  }
}
