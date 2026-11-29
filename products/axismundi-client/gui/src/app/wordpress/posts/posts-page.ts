import { Component, ElementRef, Injector, afterNextRender, computed, effect, inject, signal, untracked, viewChild } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe } from "@angular/common";
import { ActivatedRoute, NavigationEnd, Router, RouterLink, RouterOutlet } from "@angular/router";
import { filter, map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { MatIconButton } from "@angular/material/button";
import { MatChipListbox, MatChipOption } from "@angular/material/chips";
import { MatFormField, MatPrefix, MatSuffix } from "@angular/material/form-field";
import { MatIcon } from "@angular/material/icon";
import { MatInput } from "@angular/material/input";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { errorText } from "../media/media-model";
import { WordPressSite } from "../wordpress-site";
import { type FeaturedMedia, LIST_FIELDS, type PostItem, type PostPage, READABLE_TYPES, authorIds, featuredIds, statusChoices,
  statusLabel }
  from "./posts-model";
import { excerptText, featuredThumb, postTitle } from "./posts-row";

/**
 * Posts and Portfolio (docs/BRIEF-WP-REST-POSTS.md "화면"): one list–detail screen for every readable post type.
 * The list keeps its page, filters and scroll while a post is open; filters live in the URL so going back restores
 * them. From the expanded size class the post reads beside the list, with a drag handle between them (M3 pane
 * expansion) to widen the reader; below that, in place of the list.
 */
const WIDTH_KEY = "axismundi.wordpress.posts.listWidth";
// M3 list-detail: the list is a fixed pane of 360dp by default, the reader the flexible pane; the handle trades width
// between them. The reader keeps room for the post's narrowest line length plus its padding.
const DEFAULT_WIDTH = 360;
const MIN_LIST = 280;
const MIN_READER = 400;
function readListWidth(): number {
  try { const value = Number(localStorage.getItem(WIDTH_KEY)); return value >= MIN_LIST ? value : DEFAULT_WIDTH; }
  catch { return DEFAULT_WIDTH; }
}

@Component({
  imports: [DatePipe, RouterLink, RouterOutlet, MatIconButton, MatChipListbox, MatChipOption, MatFormField, MatPrefix, MatSuffix,
    MatIcon, MatInput, MatPaginator, MatProgressBar, MatTooltip],
  templateUrl: "./posts-page.html",
  styleUrl: "./posts-page.css",
})
export class PostsPage {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  /** The open post's id, from the child route (types/:type/:id). */
  private readonly url = toSignal(this.router.events.pipe(filter(event => event instanceof NavigationEnd), map(() => this.router.url)),
    {initialValue: this.router.url});
  protected readonly openId = computed(() => {
    this.url();
    const id = Number(this.route.firstChild?.snapshot.paramMap.get("id"));
    return Number.isInteger(id) && id > 0 ? id : null;
  });
  private readonly injector = inject(Injector);
  protected readonly sidePane = this.site.twoPanes;
  /** The list pane's width; the reader takes the rest. Dragged or keyed on the handle, kept on this device. */
  protected readonly listWidth = signal(readListWidth());
  private readonly panes = viewChild<ElementRef<HTMLElement>>("panes");

  protected readonly type = computed(() => this.params().get("type") ?? "post");
  protected readonly label = computed(() => READABLE_TYPES.find(type => type.slug === this.type())?.label ?? this.type());
  /** Unadvertised on this site (or not readable here): say so instead of asking WordPress. */
  protected readonly available = computed(() => {
    const types = this.site.types();
    return types === null ? null : this.site.readable().some(type => type.slug === this.type());
  });
  protected readonly statuses = computed(() => statusChoices(this.site.me()?.editPosts));
  protected readonly status = computed(() => {
    const value = this.query().get("status") ?? "publish";
    return this.statuses().some(entry => entry.value === value) ? value : "publish";
  });
  protected readonly search = computed(() => this.query().get("search") ?? "");
  protected readonly pageIndex = computed(() => Math.max(0, (Number(this.query().get("page")) || 1) - 1));
  protected readonly pageSize = 25;
  protected readonly searchDraft = signal("");
  private searchTimer: ReturnType<typeof setTimeout> | undefined;

  protected readonly listing = signal<PostPage | null>(null);
  protected readonly items = computed(() => this.listing()?.items ?? []);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  /** Featured images arrive after the rows; a slow or failed lookup leaves the slots empty. */
  private readonly media = signal<ReadonlyMap<number, FeaturedMedia>>(new Map());
  /** Author names arrive after the rows too; one that cannot be read shows no name. */
  private readonly authors = signal<ReadonlyMap<number, string>>(new Map());
  private generation = 0;
  private readonly scroller = viewChild<ElementRef<HTMLElement>>("scroller");
  private savedScroll = 0;

  protected readonly postTitle = postTitle;
  protected readonly excerptText = excerptText;
  protected readonly statusLabel = statusLabel;

  constructor() {
    effect(onCleanup => {
      const panes = this.panes()?.nativeElement;
      if (!panes) return;
      const observer = new ResizeObserver(([entry]) => this.panesWidth.set(entry.contentRect.width));
      observer.observe(panes);
      onCleanup(() => observer.disconnect());
    });
    effect(() => this.searchDraft.set(this.search()));
    effect(() => {
      const id = this.site.connectionId(), type = this.type(), available = this.available(), status = this.status(),
        search = this.search(), page = this.pageIndex() + 1;
      untracked(() => void this.load(available ? id : null, type, status, search, page));
    });
    // One pane: the list is hidden while a post is open; its scroll position comes back with it.
    effect(() => {
      const open = this.openId() !== null && !this.sidePane();
      const scroller = untracked(() => this.scroller()?.nativeElement);
      if (open) return;
      const top = this.savedScroll;
      if (scroller && top) afterNextRender(() => { scroller.scrollTop = top; }, {injector: this.injector});
    });
  }

  private async load(id: number | null, type: string, status: string, search: string, page: number): Promise<void> {
    const generation = ++this.generation;
    this.listing.set(null);
    this.media.set(new Map());
    this.authors.set(new Map());
    this.error.set("");
    if (id === null) { this.loading.set(false); return; }
    this.loading.set(true);
    try {
      const listing = await invoke<PostPage>("wp_posts_list", {connectionId: id, type, page, perPage: this.pageSize,
        query: {fields: LIST_FIELDS, status: [status], ...(search ? {search} : {})}});
      if (generation !== this.generation) return;
      this.listing.set(listing);
      this.loading.set(false);
      const people = authorIds(listing.items);
      if (people.length) void invoke<{id: number; name: string}[]>("wp_post_authors", {connectionId: id, ids: people}).then(
        found => { if (generation === this.generation) this.authors.set(new Map(found.map(author => [author.id, author.name]))); },
        () => undefined);
      const ids = featuredIds(listing.items);
      if (!ids.length) return;
      const media = await invoke<FeaturedMedia[]>("wp_featured_media", {connectionId: id, ids}).catch(() => []);
      if (generation === this.generation) this.media.set(new Map(media.map(item => [item.id, item])));
    } catch (error) {
      if (generation !== this.generation) return;
      if ((error as {code?: string})?.code === "rest_post_invalid_page_number" && page > 1) { this.setQuery({page: null}); return; }
      this.error.set(errorText(error));
      this.loading.set(false);
    }
  }

  protected thumb(item: PostItem): string | null {
    return featuredThumb(this.media().get(item.featured_media ?? 0), this.site.server());
  }
  protected hasThumb(item: PostItem): boolean { return (item.featured_media ?? 0) > 0; }
  protected authorName(item: PostItem): string | null { return this.authors().get(item.author ?? 0) ?? null; }

  private setQuery(params: Record<string, string | number | null>): void {
    void this.router.navigate(["/wordpress/types", this.type()], {queryParams: {...this.currentQuery(), ...params}});
  }
  private currentQuery(): Record<string, string> {
    const query: Record<string, string> = {};
    for (const key of this.query().keys) query[key] = this.query().get(key)!;
    return query;
  }
  /** The list's filters, carried to the post and back. */
  protected listQuery(): Record<string, string> { return this.currentQuery(); }

  protected open(item: PostItem): void {
    this.savedScroll = this.scroller()?.nativeElement.scrollTop ?? 0;
    void this.router.navigate(["/wordpress/types", this.type(), item.id], {queryParams: this.currentQuery()});
  }
  protected setStatus(value: string): void {
    if (value && value !== this.status()) this.setQuery({status: value === "publish" ? null : value, page: null});
  }
  protected typeSearch(text: string): void {
    this.searchDraft.set(text);
    clearTimeout(this.searchTimer);
    this.searchTimer = setTimeout(() => this.applySearch(), 400);
  }
  protected applySearch(): void {
    clearTimeout(this.searchTimer);
    const text = this.searchDraft().trim();
    if (text !== this.search()) this.setQuery({search: text || null, page: null});
  }
  protected clearSearch(): void { this.searchDraft.set(""); this.applySearch(); }
  protected changePage(event: PageEvent): void {
    this.savedScroll = 0;
    this.scroller()?.nativeElement.scrollTo({top: 0});
    this.setQuery({page: event.pageIndex ? event.pageIndex + 1 : null});
  }
  // --- pane handle ------------------------------------------------------------------------------
  /** The panes' measured width (ResizeObserver): a narrower window within the same size class clamps the list again. */
  private readonly panesWidth = signal(0);
  /** The widest the list may be: the reader keeps MIN_READER beside the 24px handle. */
  protected readonly maxListWidth = computed(() => Math.max(MIN_LIST, this.panesWidth() - MIN_READER - 24));
  protected readonly shownListWidth = computed(() => Math.min(Math.max(this.listWidth(), MIN_LIST), this.maxListWidth()));
  private setListWidth(width: number, save: boolean): void {
    this.listWidth.set(Math.round(Math.min(Math.max(width, MIN_LIST), this.maxListWidth())));
    if (save) try { localStorage.setItem(WIDTH_KEY, String(this.listWidth())); } catch { /* this window only */ }
  }
  protected dragStart(event: PointerEvent): void {
    if (event.button !== 0) return;
    const handle = event.currentTarget as HTMLElement;
    const startX = event.clientX, start = this.shownListWidth();
    const rtl = getComputedStyle(handle).direction === "rtl";
    handle.setPointerCapture(event.pointerId);
    const move = (e: PointerEvent) => this.setListWidth(start + (rtl ? startX - e.clientX : e.clientX - startX), false);
    const end = () => {
      handle.removeEventListener("pointermove", move);
      handle.removeEventListener("pointerup", end);
      handle.removeEventListener("pointercancel", end);
      this.setListWidth(this.listWidth(), true);
    };
    handle.addEventListener("pointermove", move);
    handle.addEventListener("pointerup", end);
    handle.addEventListener("pointercancel", end);
    event.preventDefault();
  }
  /** Arrow keys move the handle by 24px (Shift: 96px); Home and End go to the narrowest and widest list. */
  protected dragKey(event: KeyboardEvent): void {
    const step = event.shiftKey ? 96 : 24;
    const delta = {ArrowLeft: -step, ArrowRight: step}[event.key];
    if (delta !== undefined) this.setListWidth(this.shownListWidth() + delta, true);
    else if (event.key === "Home") this.setListWidth(MIN_LIST, true);
    else if (event.key === "End") this.setListWidth(this.maxListWidth(), true);
    else return;
    event.preventDefault();
  }
  protected resetWidth(): void { this.setListWidth(DEFAULT_WIDTH, true); }

  protected refresh(): void {
    void this.load(this.available() ? this.site.connectionId() : null, this.type(), this.status(), this.search(), this.pageIndex() + 1);
  }
}
