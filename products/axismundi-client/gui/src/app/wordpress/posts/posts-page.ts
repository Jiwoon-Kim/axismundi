import { Component, DestroyRef, ElementRef, Injector, type TemplateRef, afterNextRender, computed, effect, inject, signal, untracked,
  viewChild } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe, NgTemplateOutlet } from "@angular/common";
import { ActivatedRoute, NavigationEnd, Router, RouterLink, RouterOutlet } from "@angular/router";
import { filter, map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatChip, MatChipRemove, MatChipSet } from "@angular/material/chips";
import { MatIcon } from "@angular/material/icon";
import { CdkConnectedOverlay, CdkOverlayOrigin } from "@angular/cdk/overlay";
import { MatCheckbox } from "@angular/material/checkbox";
import { MatRadioButton, MatRadioGroup } from "@angular/material/radio";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { errorText, plainText } from "../media/media-model";
import { Scaffold } from "../../shell/scaffold";
import { politely } from "../politely";
import { WordPressSite } from "../wordpress-site";
import { NO_EXTRAS, type PostEmbeds, type PostPage, type PostRow, type PostsView, READABLE_TYPES, type RowExtras, type Taxonomies,
  assembleRows, extrasFromEmbeds, filterParams, termTree, treeTaxonomies, readPostsView, removeFilter, rowChips, sameFilters, statusChoices, statusLabel,
  viewParams, viewRequest } from "./posts-model";
import { featuredThumb } from "./posts-row";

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
/** A view that reads the same is the same view: a URL change that leaves it alone does not reload the list. */
function sameView(a: PostsView, b: PostsView): boolean {
  return a.status === b.status && a.search === b.search && a.page === b.page && a.perPage === b.perPage
    && sameFilters(a.filters, b.filters);
}

function readListWidth(): number {
  try { const value = Number(localStorage.getItem(WIDTH_KEY)); return value >= MIN_LIST ? value : DEFAULT_WIDTH; }
  catch { return DEFAULT_WIDTH; }
}

@Component({
  imports: [DatePipe, NgTemplateOutlet, RouterLink, RouterOutlet, MatButton, MatIconButton, MatChip, MatChipRemove,
    MatChipSet, CdkConnectedOverlay, CdkOverlayOrigin, MatCheckbox, MatRadioButton, MatRadioGroup, MatIcon, MatPaginator, MatProgressBar, MatTooltip],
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
  /** The list's state (status, search, page), read from and written to the URL in one place (posts-model "view"). */
  protected readonly view = computed(() =>
    readPostsView(key => this.query().get(key), this.statuses().map(entry => entry.value), 25, this.query().keys), {equal: sameView});
  protected readonly status = computed(() => this.view().status);
  protected readonly search = computed(() => this.view().search);
  protected readonly pageIndex = computed(() => this.view().page - 1);
  /** The filters as removable chips: the taxonomy's (or "Author") label and the value's name, its id until known. */
  protected readonly filterChips = computed(() => {
    const taxonomies = this.site.taxonomies().get(this.type()) ?? null, names = this.site.filterNames();
    return this.view().filters.flatMap(filter => filter.value.map(id => ({field: filter.field, id,
      group: filter.field === "author" ? "Author" : plainText(taxonomies?.[filter.field]?.name ?? filter.field),
      name: names.get(`${filter.field} ${id}`) ?? `#${id}`})));
  });
  /** Where the search bar goes: the window-wide search app bar when it spans the window, else above the list. */
  private readonly scaffold = inject(Scaffold);
  protected readonly searchInAppBar = computed(() => this.scaffold.layout().appBarScope === "window");
  private readonly appBarLeading = viewChild<TemplateRef<unknown>>("appBarLeading");
  private readonly appBarSearch = viewChild<TemplateRef<unknown>>("appBarSearch");
  protected readonly searchDraft = signal("");
  private searchTimer: ReturnType<typeof setTimeout> | undefined;

  protected readonly listing = signal<PostPage | null>(null);
  /** The rows drawn: the page's items joined with the extras that have arrived (posts-model assembleRows). */
  protected readonly rows = computed(() =>
    assembleRows(this.listing()?.items ?? [], this.rowTaxonomies(), this.extras(), plainText));
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  /** Pictures, author names and term names, arriving after the rows; what fails stays empty. */
  private readonly extras = signal<RowExtras>(NO_EXTRAS);
  private readonly rowTaxonomies = signal<Taxonomies | null>(null);
  private generation = 0;
  private readonly scroller = viewChild<ElementRef<HTMLElement>>("scroller");
  private savedScroll = 0;

  protected readonly statusLabel = statusLabel;
  protected readonly rowChips = rowChips;

  constructor() {
    effect(onCleanup => {
      const panes = this.panes()?.nativeElement;
      if (!panes) return;
      const observer = new ResizeObserver(([entry]) => this.panesWidth.set(entry.contentRect.width));
      observer.observe(panes);
      onCleanup(() => observer.disconnect());
    });
    effect(() => this.searchDraft.set(this.search()));
    // The search bar handed to the shell (as Mail does); the shell draws it only while its bar spans the window.
    effect(() => this.scaffold.appBar.set({leading: this.appBarLeading() ?? null, search: this.appBarSearch() ?? null}));
    inject(DestroyRef).onDestroy(() => this.scaffold.appBar.set(null));
    effect(() => {
      const id = this.site.connectionId(), type = this.type(), available = this.available(), view = this.view();
      // The term fields come from wp_taxonomies(type); the list waits for that one answer (or its failure).
      const taxonomies = this.site.taxonomies().get(type);
      if (taxonomies === undefined) { untracked(() => this.site.taxonomiesFor(type)); return; }
      untracked(() => void this.load(available ? id : null, type, view, taxonomies));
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

  private async load(id: number | null, type: string, view: PostsView,
      taxonomies: Taxonomies | null = this.site.taxonomies().get(type) ?? null): Promise<void> {
    const generation = ++this.generation;
    this.listing.set(null);
    this.extras.set(NO_EXTRAS);
    this.rowTaxonomies.set(taxonomies);
    this.error.set("");
    if (id === null) { this.loading.set(false); return; }
    this.loading.set(true);
    try {
      const listing = await politely(() => invoke<PostPage>("wp_posts_list", {connectionId: id, type, ...viewRequest(view, taxonomies)}));
      if (generation !== this.generation) return;
      this.listing.set(listing);
      this.loading.set(false);
      // What the rows add once they show — pictures, author and term names — in one wp_posts_embeds request for the
      // page (7 requests became 2, filled 4s sooner on designbusan, 2026-11-30). A failure leaves the rows as they are.
      const ids = listing.items.map(item => item.id);
      if (!ids.length) return;
      const embeds = await politely(() => invoke<PostEmbeds[]>("wp_posts_embeds",
        {connectionId: id, type, ids, status: [view.status]})).catch(() => null);
      if (generation !== this.generation || !embeds) return;
      const extras = extrasFromEmbeds(embeds, plainText);
      this.extras.set(extras);
      // Names for the filter chips, so a filter picked from this page reads as a name, not an id.
      this.site.rememberNames([...[...extras.authors].map(([id, name]) => [`author ${id}`, name] as [string, string]),
        ...[...extras.terms].map(([key, name]) => [key, name] as [string, string])]);
    } catch (error) {
      if (generation !== this.generation) return;
      if ((error as {code?: string})?.code === "rest_post_invalid_page_number" && view.page > 1) { this.setQuery(viewParams({page: 1})); return; }
      this.error.set(errorText(error));
      this.loading.set(false);
    }
  }

  protected thumb(row: PostRow): string | null {
    return featuredThumb(row.featured?.media ?? undefined, this.site.server());
  }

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

  protected open(item: PostRow): void {
    this.savedScroll = this.scroller()?.nativeElement.scrollTop ?? 0;
    void this.router.navigate(["/wordpress/types", this.type(), item.id], {queryParams: this.currentQuery()});
  }
  protected setStatus(value: string): void {
    if (value && value !== this.status()) this.setQuery(viewParams({status: value, page: 1}));
  }
  protected typeSearch(text: string): void {
    this.searchDraft.set(text);
    clearTimeout(this.searchTimer);
    this.searchTimer = setTimeout(() => this.applySearch(), 400);
  }
  protected applySearch(): void {
    clearTimeout(this.searchTimer);
    const text = this.searchDraft().trim();
    if (text !== this.search()) this.setQuery(viewParams({search: text, page: 1}));
  }
  protected clearSearch(): void { this.searchDraft.set(""); this.applySearch(); }
  protected unfilter(field: string, id: number): void {
    const filters = this.view().filters;
    this.setQuery({...filterParams(filters, removeFilter(filters, field, id)), ...viewParams({page: 1})});
  }
  /** One dropdown per hierarchical taxonomy of the type; its options once the terms are read (see termsFor). */
  protected readonly trees = computed(() => {
    const type = this.type(), lists = this.site.termLists(), filters = this.view().filters;
    return treeTaxonomies(this.site.taxonomies().get(type) ?? null).map(taxonomy => {
      const list = lists.get(`${type} ${taxonomy.slug}`);
      const nodes = Array.isArray(list) ? termTree(list, plainText) : [];
      const selected = filters.find(filter => filter.field === taxonomy.slug)?.value ?? [];
      return {...taxonomy, label: plainText(taxonomy.label), state: list === undefined ? "unread" : list === "loading" ? "loading"
        : list === null ? "failed" : "ready", nodes, selected,
        // Chosen terms not in the read list (or before it is read) still show as chosen.
        unlisted: selected.filter(id => !nodes.some(node => node.id === id))};
    });
  });
  protected filterName(field: string, id: number): string { return this.site.filterNames().get(`${field} ${id}`) ?? `#${id}`; }
  // --- filter panels: one open at a time ("all", "status" or a taxonomy slug) ---------------------------------------
  protected readonly panel = signal<string | null>(null);
  protected togglePanel(name: string): void {
    if (this.panel() === name) { this.panel.set(null); return; }
    this.panel.set(name);
    // A taxonomy's terms are read when its panel first opens; All filters shows every taxonomy.
    const trees = name === "all" ? this.trees().map(tree => tree.slug) : this.trees().some(tree => tree.slug === name) ? [name] : [];
    for (const slug of trees) this.site.termsFor(this.type(), slug);
  }
  protected closePanel(): void { this.panel.set(null); }
  /**
   * A panel's overlay was detached. Switching from one panel to another detaches the old one after the new one is
   * set, so only a panel that is still the open one clears the state.
   */
  protected detached(name: string): void { if (this.panel() === name) this.panel.set(null); }
  /** A taxonomy that could not be read is asked again (opening its panel again does the same). */
  protected retryTerms(taxonomy: string): void { this.site.termsFor(this.type(), taxonomy); }
  /** A click outside closes the panel — but not one on its own chip, whose click toggles it. */
  protected outside(event: MouseEvent, origin: CdkOverlayOrigin): void {
    if (!(origin.elementRef.nativeElement as HTMLElement).contains(event.target as Node)) this.closePanel();
  }
  protected panelKey(event: KeyboardEvent): void { if (event.key === "Escape") this.closePanel(); }
  protected toggleTerm(taxonomy: string, id: number, on: boolean): void {
    const current = this.view().filters.find(filter => filter.field === taxonomy)?.value ?? [];
    this.setTerms(taxonomy, on ? [...current, id] : current.filter(other => other !== id));
  }
  /** The chip: the taxonomy's name; with one term chosen, "name: term"; with several, "name · count". */
  protected chipLabel(tree: {slug: string; label: string; selected: number[]}): string {
    if (!tree.selected.length) return tree.label;
    return tree.selected.length === 1 ? `${tree.label}: ${this.filterName(tree.slug, tree.selected[0])}` : `${tree.label} · ${tree.selected.length}`;
  }
  protected readonly anyFilter = computed(() => this.status() !== "publish" || this.view().filters.length > 0);
  protected clearAll(): void {
    this.setQuery({...filterParams(this.view().filters, []), ...viewParams({status: "publish", page: 1})});
  }
  /** A dropdown's choice replaces that taxonomy's filter (any of the chosen terms); none clears it. */
  protected setTerms(taxonomy: string, ids: number[]): void {
    const filters = this.view().filters, others = filters.filter(filter => filter.field !== taxonomy);
    const next = ids.length ? [...others, {field: taxonomy, operator: "isAny" as const, value: [...new Set(ids)].slice(0, 100)}] : others;
    this.setQuery({...filterParams(filters, next), ...viewParams({page: 1})});
  }
  /** The users/me id: "Mine" is the author filter set to it. */
  protected readonly myId = computed(() => this.site.me()?.user?.id ?? null);
  protected readonly mine = computed(() => {
    const me = this.myId();
    return me !== null && this.view().filters.some(filter => filter.field === "author" && filter.value[0] === me);
  });
  protected setMine(on: boolean): void {
    const me = this.myId(), filters = this.view().filters;
    if (me === null || on === this.mine()) return;
    const others = filters.filter(filter => filter.field !== "author");
    const next = on ? [...others, {field: "author", operator: "isAny" as const, value: [me]}] : others;
    this.setQuery({...filterParams(filters, next), ...viewParams({page: 1})});
  }
  protected clearFilters(): void { this.setQuery({...filterParams(this.view().filters, []), ...viewParams({page: 1})}); }
  protected changePage(event: PageEvent): void {
    this.savedScroll = 0;
    this.scroller()?.nativeElement.scrollTo({top: 0});
    this.setQuery(viewParams({page: event.pageIndex + 1}));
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
    void this.load(this.available() ? this.site.connectionId() : null, this.type(), this.view(),
      this.site.taxonomies().get(this.type()) ?? null);
  }
}
