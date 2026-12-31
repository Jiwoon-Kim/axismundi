import { Service, computed, effect, inject, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { readStatuses } from "./interaction-store";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import {
  DEFAULT_READING, homeTakes, type MastodonHomePage, type MastodonReading, type MastodonStatus, gapFilled, laidOver, mediaHidden, textFolded,
} from "./timeline-model";
import type { Anchor } from "./scroll-anchor";

/**
 * The home timeline of the shown Mastodon connection, kept while a thread is open so that going back finds the same
 * posts, the same place and the same warnings opened. Updated only when asked (first open, "More", Refresh): no
 * streaming. Another connection starts over.
 *
 * A 206 means the server is still building this account's feed. As Mastodon web (home_timeline, status_list): the
 * list gives way to "Preparing your home feed…", what that answer carried is not shown, and the first page is asked
 * for again every 3 seconds while Home is on screen, until a 200 brings the feed.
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
  /** The last answer was a 206: the feed is being built, and is asked for again. */
  readonly partial = signal(false);
  /** How many posts the last refresh added on top. */
  readonly added = signal<number | null>(null);
  anchor: Anchor | null = null;
  private readonly textOpen = signal<Record<string, boolean>>({});
  private readonly mediaOpen = signal<Record<string, boolean>>({});
  private loadedFor: number | null = null;
  private generation = 0;
  private poll: ReturnType<typeof setTimeout> | null = null;
  /** Home is on screen: a partial feed is asked for again only then, as Mastodon web stops when the column goes. */
  private watching = false;

  readonly connectionId = computed(() => this.server.connectionId());

  constructor() {
    effect(() => {
      const id = this.connectionId();
      untracked(() => { if (id !== this.loadedFor) this.reset(id); });
    });
  }

  /**
   * A post the signed-in account just published, put on top as Mastodon web's submitCompose does (insertIfOnline:
   * not a private message, and only into a timeline already loaded). NON-STANDARD: Mastodon web also asks that its
   * streaming connection be up; this app has none, so a loaded, complete feed is enough.
   */
  published(status: MastodonStatus): void {
    if (!homeTakes(status, this.items(), this.loaded() && !this.partial())) return;
    this.items.update(items => [status, ...items]);
  }

  /** The first page, unless this connection's timeline is already here. */
  open(): void {
    const id = this.connectionId();
    // Settle the connection first: the effect that would do it may run after this, and would drop this request.
    if (id !== this.loadedFor) this.reset(id);
    this.watching = true;
    if (id !== null && this.partial()) this.again(id);
    else if (id !== null && !this.loaded() && this.loading() === null) this.first(id);
  }

  /** Home left the screen: a partial feed stops being asked for until it comes back. */
  leave(): void {
    this.watching = false;
    this.stopPolling();
  }

  private stopPolling(): void {
    if (this.poll !== null) clearTimeout(this.poll);
    this.poll = null;
  }

  /** The first page once more, in 3 seconds, as Mastodon web's polling interval. */
  private again(id: number): void {
    this.stopPolling();
    if (!this.watching) return;
    const generation = this.generation;
    this.poll = setTimeout(() => {
      this.poll = null;
      if (generation !== this.generation || !this.watching || this.loading() !== null) return;
      this.loading.set(this.loaded() ? "refresh" : "first");
      this.request(id, null, page => this.loaded() ? this.layOver(page) : this.firstPage(page), generation);
    }, 3000);
  }

  private reset(id: number | null): void {
    this.generation++;
    this.stopPolling();
    this.loadedFor = id;
    this.items.set([]);
    this.next.set(null);
    this.gaps.set(new Set());
    this.loading.set(null);
    this.error.set("");
    this.loaded.set(false);
    this.partial.set(false);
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
    this.request(id, null, page => this.firstPage(page), generation);
  }

  private firstPage(page: MastodonHomePage): void {
    this.items.set(page.items);
    this.next.set(page.next);
    this.loaded.set(true);
  }

  private layOver(page: MastodonHomePage): void {
    const before = this.items().length;
    const over = laidOver(this.items(), page.items, this.gaps());
    this.items.set(over.items);
    this.gaps.set(over.gaps);
    this.added.set(over.items.length - before);
  }

  more(): void {
    const id = this.connectionId(), next = this.next();
    // A partial feed is read again from the top; nothing is continued below it.
    if (id === null || next === null || this.loading() !== null || this.partial()) return;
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
    this.request(id, null, page => this.layOver(page), this.generation);
  }

  /** Loads the posts missing under one gap, a page at a time. */
  fillGap(gap: string): void {
    const id = this.connectionId();
    if (id === null || !this.gaps().has(gap) || this.loading() !== null || this.partial()) return;
    this.loading.set("gap");
    this.request(id, gap, page => {
      const filled = gapFilled(this.items(), this.gaps(), gap, page.items);
      this.items.set(filled.items);
      this.gaps.set(filled.gaps);
    }, this.generation);
  }

  private request(id: number, maxId: string | null, apply: (page: MastodonHomePage) => void, generation: number): void {
    this.error.set("");
    void readStatuses(invoke<MastodonHomePage>("mastodon_home", {connectionId: id, maxId})).then(page => {
      if (generation !== this.generation) return;
      // Mastodon web keeps nothing from a 206: the feed is rebuilt and read again from the top.
      this.partial.set(page.partial);
      if (!page.partial) apply(page);
    }, error => {
      if (generation === this.generation) this.error.set(errorText(error, "the home timeline"));
    }).finally(() => {
      if (generation !== this.generation) return;
      this.loading.set(null);
      // A failed try leaves the feed partial; Mastodon web's interval keeps asking all the same.
      if (this.partial()) this.again(id);
    });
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
