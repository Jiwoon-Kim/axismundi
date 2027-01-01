import { Service, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import type { Anchor } from "../../mastodon/timeline/scroll-anchor";
import { MisskeyServer } from "../misskey-server";
import { laidOver, type MisskeyNote } from "./note-model";

/**
 * The home timeline (`notes/timeline`) of the shown Misskey connection, kept while a note is open so that going back
 * finds the same notes at the same place. Misskey web's Paginator: 15 first, 30 for each page below, asked for when
 * the end is near. NON-STANDARD: Misskey web streams new notes in; this app has no streaming, so they come only when
 * Refresh is pressed, laid above without moving what is being read. A refresh with nothing in common with what is
 * held starts the list over (Misskey web has no gap to fill: its stream never leaves one).
 */
@Service()
export class MisskeyHomeFeed {
  private readonly server = inject(MisskeyServer);
  readonly items = signal<MisskeyNote[]>([]);
  readonly loading = signal<"first" | "more" | "refresh" | null>(null);
  readonly error = signal("");
  readonly loaded = signal(false);
  /** The last page came back empty: nothing older. */
  readonly ended = signal(false);
  readonly added = signal<number | null>(null);
  anchor: Anchor | null = null;
  private loadedFor: number | null = null;
  private generation = 0;

  constructor() {
    effect(() => {
      const id = this.server.connectionId();
      untracked(() => { if (id !== this.loadedFor) this.reset(id); });
    });
  }

  private reset(id: number | null): void {
    this.generation++;
    this.loadedFor = id;
    this.items.set([]);
    this.loaded.set(false);
    this.ended.set(false);
    this.error.set("");
    this.added.set(null);
    this.loading.set(null);
    this.anchor = null;
  }

  /** Starts over when the shown connection changed, before anything is asked (the effect may not have run yet). */
  private current(): void {
    const id = this.server.connectionId();
    if (id !== this.loadedFor) this.reset(id);
  }

  /** Home opened: the first page, once per connection. */
  open(): void {
    this.current();
    if (this.loaded() || this.loading()) return;
    void this.load("first");
  }

  more(): void {
    this.current();
    if (!this.loaded() || this.loading() || this.ended()) return;
    void this.load("more");
  }

  refresh(): void {
    this.current();
    if (this.loading()) return;
    void this.load(this.loaded() ? "refresh" : "first");
  }

  private async load(kind: "first" | "more" | "refresh"): Promise<void> {
    const connectionId = this.server.connectionId();
    if (connectionId === null) return;
    const generation = this.generation;
    this.loading.set(kind);
    this.error.set("");
    try {
      const untilId = kind === "more" ? this.items().at(-1)?.id ?? null : null;
      const page = await invoke<MisskeyNote[]>("misskey_home", {connectionId, untilId});
      if (generation !== this.generation) return;
      if (kind === "more") {
        const have = new Set(this.items().map(note => note.id));
        this.items.update(items => [...items, ...page.filter(note => !have.has(note.id))]);
        if (!page.length) this.ended.set(true);
      } else if (kind === "refresh") {
        const over = laidOver(this.items(), page);
        this.items.set(over.gap ? page : over.items);
        if (over.gap) { this.ended.set(false); this.anchor = null; }
        this.added.set(over.gap ? null : over.added);
      } else {
        this.items.set(page);
        this.ended.set(!page.length);
      }
      this.loaded.set(true);
    } catch (error) {
      if (generation === this.generation) this.error.set(String(error));
    } finally {
      if (generation === this.generation) this.loading.set(null);
    }
  }
}
