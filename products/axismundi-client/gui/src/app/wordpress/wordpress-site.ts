import { Service, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { BreakpointObserver } from "@angular/cdk/layout";
import { map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { ConnectionService } from "../connection.service";
import { type Taxonomies, type TermItem, type WpType, readableTypes } from "./posts/posts-model";
import { plainText } from "./media/media-model";
import { politely } from "./politely";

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
  /** M3 large (>=1200): the sections stay beside the content; below, a drawer the sections' headers open. */
  readonly large = toSignal(inject(BreakpointObserver).observe("(min-width: 1200px)").pipe(map(state => state.matches)),
    {requireSync: true});
  readonly navOpen = signal(false);
  /** wp_taxonomies per post type for this connection, asked once each; read for the taxonomies' names. */
  /** A type's entry is null when wp_taxonomies failed: the list then goes on without terms. */
  readonly taxonomies = signal<ReadonlyMap<string, Taxonomies | null>>(new Map());
  /**
   * A hierarchical taxonomy's terms for its dropdown, keyed "type taxonomy": read when the dropdown first opens, all
   * pages (to 5) one after another, with hide_empty; kept for the connection. null: it could not be read.
   */
  readonly termLists = signal<ReadonlyMap<string, TermItem[] | "loading" | null>>(new Map());
  termsFor(type: string, taxonomy: string): void {
    const id = this.connectionId(), key = `${type} ${taxonomy}`;
    // A list read (or being read) is kept; a failed one (null) is asked again.
    const known = this.termLists().get(key);
    if (id === null || (known !== undefined && known !== null)) return;
    const set = (value: TermItem[] | "loading" | null) => {
      if (id === this.connectionId()) this.termLists.update(all => new Map(all).set(key, value));
    };
    set("loading");
    void (async () => {
      const items: TermItem[] = [];
      try {
        for (let page = 1; page <= 5; page++) {
          const found = await politely(() => invoke<{items: TermItem[]; totalPages: number}>("wp_terms_list",
            {connectionId: id, type, taxonomy, page, perPage: 100, query: {hideEmpty: true}}));
          items.push(...found.items);
          // The tree is built from items; whether more follow is totalPages (designbusan's total did not match items).
          if (page >= found.totalPages) break;
        }
        // A slow answer for a connection no longer shown changes nothing: neither the list nor the chips' names.
        if (id !== this.connectionId()) return;
        set(items);
        this.rememberNames(items.map(item => [`${taxonomy} ${item.id}`, plainText(item.name)] as [string, string]));
      } catch { set(null); }
    })();
  }
  /** Names seen for filter values, keyed "field id" (field = "author" or a taxonomy slug): the chips' labels. */
  readonly filterNames = signal<ReadonlyMap<string, string>>(new Map());
  rememberNames(names: Iterable<[string, string]>): void {
    this.filterNames.update(known => { const next = new Map(known); for (const [key, name] of names) next.set(key, name); return next; });
  }
  private readonly askedTaxonomies = new Set<string>();
  taxonomiesFor(type: string): void {
    const id = this.connectionId();
    const key = `${id} ${type}`;
    if (id === null || this.askedTaxonomies.has(key)) return;
    this.askedTaxonomies.add(key);
    void invoke<Taxonomies>("wp_taxonomies", {connectionId: id, type}).then(
      found => { if (id === this.connectionId()) this.taxonomies.update(all => new Map(all).set(type, found)); },
      () => { if (id === this.connectionId()) this.taxonomies.update(all => new Map(all).set(type, null)); });
  }
  /**
   * Posts read beside their list from the expanded size class (>=840), whatever the interface layout setting: a post
   * is read with its list in view (owner, 2026-11-30). Below that, one pane at a time.
   */
  readonly twoPanes = toSignal(inject(BreakpointObserver).observe("(min-width: 840px)").pipe(map(state => state.matches)),
    {requireSync: true});
  /** Advertised ∧ readable here, in the app's order. Empty until wp_types answers. */
  readonly readable = computed(() => readableTypes(this.types() ?? []));

  constructor() {
    effect(() => {
      const id = this.connectionId();
      untracked(() => {
        this.types.set(null);
        this.typesError.set(null);
        this.me.set(null);
        this.taxonomies.set(new Map());
        // Asked-for marks go with the answers: coming back to a connection must ask again, or the list waits forever.
        this.askedTaxonomies.clear();
        this.filterNames.set(new Map());
        this.termLists.set(new Map());
        if (id === null) return;
        void invoke<WpType[]>("wp_types", {connectionId: id}).then(
          types => { if (id === this.connectionId()) this.types.set(types); },
          error => { if (id === this.connectionId()) this.typesError.set(String((error as {message?: string})?.message ?? error)); });
        void invoke<WordPressMe>("wp_me", {connectionId: id}).then(me => { if (id === this.connectionId()) this.me.set(me); }, () => undefined);
      });
    });
  }
}
