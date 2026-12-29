import { Service, computed, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import {
  DEFAULT_READING, type MastodonPage, type MastodonReading, type MastodonStatus, gapFilled, laidOver, mediaHidden, textFolded,
} from "./timeline-model";

/** Where the reader was: the row at the top of the view and how far its top sat from the view's top. */
export type Anchor = {id: string; offset: number};

/**
 * The home timeline of the shown Mastodon connection, kept while a thread is open so that going back finds the same
 * posts, the same place and the same warnings opened. Updated only when asked (first open, "More", Refresh): no
 * streaming. Another connection starts over.
 */
@Service()
export class HomeFeed {
  private readonly server = inject(MastodonServer);
  readonly items = signal<MastodonStatus[]>([]);
  /** `max_id` of the page below; null at the end. */
  readonly next = signal<string | null>(null);
  /** Ids after which newer posts were not loaded by a refresh: one per gap, each filled on its own. */
  readonly gaps = signal<ReadonlySet<string>>(new Set());
  readonly loading = signal<"first" | "more" | "refresh" | "gap" | null>(null);
  readonly error = signal("");
  readonly loaded = signal(false);
  readonly reading = signal<MastodonReading>(DEFAULT_READING);
  /** How many posts the last refresh added on top. */
  readonly added = signal<number | null>(null);
  anchor: Anchor | null = null;
  private readonly textOpen = signal<Record<string, boolean>>({});
  private readonly mediaOpen = signal<Record<string, boolean>>({});
  private loadedFor: number | null = null;
  private generation = 0;

  readonly connectionId = computed(() => this.server.connectionId());

  constructor() {
    effect(() => {
      const id = this.connectionId();
      untracked(() => { if (id !== this.loadedFor) this.reset(id); });
    });
  }

  /** The first page, unless this connection's timeline is already here. */
  open(): void {
    const id = this.connectionId();
    // Settle the connection first: the effect that would do it may run after this, and would drop this request.
    if (id !== this.loadedFor) this.reset(id);
    if (id !== null && !this.loaded() && this.loading() === null) this.first(id);
  }

  private reset(id: number | null): void {
    this.generation++;
    this.loadedFor = id;
    this.items.set([]);
    this.next.set(null);
    this.gaps.set(new Set());
    this.loading.set(null);
    this.error.set("");
    this.loaded.set(false);
    this.added.set(null);
    this.anchor = null;
    this.textOpen.set({});
    this.mediaOpen.set({});
    this.reading.set(DEFAULT_READING);
  }

  private first(id: number): void {
    const generation = this.generation;
    this.loading.set("first");
    this.error.set("");
    // The account's preferences only set the starting state; without them, Mastodon's defaults.
    void invoke<MastodonReading>("mastodon_reading", {connectionId: id})
      .then(reading => { if (generation === this.generation) this.reading.set(reading); }, () => {});
    this.request(id, null, page => {
      this.items.set(page.items);
      this.next.set(page.next);
      this.loaded.set(true);
    }, generation);
  }

  more(): void {
    const id = this.connectionId(), next = this.next();
    if (id === null || next === null || this.loading() !== null) return;
    this.loading.set("more");
    this.request(id, next, page => {
      const known = new Set(this.items().map(row => row.id));
      this.items.update(items => [...items, ...page.items.filter(row => !known.has(row.id))]);
      this.next.set(page.next);
    }, this.generation);
  }

  /** The newest page laid over the list; what is being read stays where it is. */
  refresh(): void {
    const id = this.connectionId();
    if (id === null || this.loading() !== null) return;
    if (!this.loaded()) { this.first(id); return; }
    this.loading.set("refresh");
    const before = this.items().length;
    this.request(id, null, page => {
      const over = laidOver(this.items(), page.items, this.gaps());
      this.items.set(over.items);
      this.gaps.set(over.gaps);
      this.added.set(over.items.length - before);
    }, this.generation);
  }

  /** Loads the posts missing under one gap, a page at a time. */
  fillGap(gap: string): void {
    const id = this.connectionId();
    if (id === null || !this.gaps().has(gap) || this.loading() !== null) return;
    this.loading.set("gap");
    this.request(id, gap, page => {
      const filled = gapFilled(this.items(), this.gaps(), gap, page.items);
      this.items.set(filled.items);
      this.gaps.set(filled.gaps);
    }, this.generation);
  }

  private request(id: number, maxId: string | null, apply: (page: MastodonPage<MastodonStatus>) => void, generation: number): void {
    this.error.set("");
    void invoke<MastodonPage<MastodonStatus>>("mastodon_home", {connectionId: id, maxId}).then(page => {
      if (generation === this.generation) apply(page);
    }, error => {
      if (generation === this.generation) this.error.set(errorText(error, "the home timeline"));
    }).finally(() => { if (generation === this.generation) this.loading.set(null); });
  }

  /** Whether a status's text is folded behind its warning, after the reader's choice. */
  folded(status: MastodonStatus): boolean {
    const chosen = this.textOpen()[status.id];
    return chosen === undefined ? textFolded(status, this.reading()) : !chosen && status.spoilerText.trim() !== "";
  }

  hidden(status: MastodonStatus): boolean {
    const chosen = this.mediaOpen()[status.id];
    return chosen === undefined ? mediaHidden(status, this.reading()) : !chosen;
  }

  setText(status: MastodonStatus, open: boolean): void {
    this.textOpen.update(map => ({...map, [status.id]: open}));
  }

  setMedia(status: MastodonStatus, open: boolean): void {
    this.mediaOpen.update(map => ({...map, [status.id]: open}));
  }
}
