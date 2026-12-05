import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, Router } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatChipListbox, MatChipOption } from "@angular/material/chips";
import { MatIcon } from "@angular/material/icon";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { errorText } from "../media/media-model";
import { politely } from "../politely";
import { WordPressSite } from "../wordpress-site";
import { CommentCard } from "./comment-card";
import { COUNTED_STATUSES, type CommentFilter, type CommentPage, type StatusTotal, commentsRequest, commentsViewParams,
  filterChips, filterName, readCommentsView, sameCommentsView } from "./comments-model";

/**
 * Comments, read-only (docs/BRIEF-WP-REST-USERS-COMMENTS.md, Comments 2차): an M3 vertical list of cards, newest
 * first, as WordPress lists them for this account. The status chips (wp-admin's All · Mine · Pending · Approved · Spam
 * · Trash) exist only when WordPress answered their counts; refused, there are no chips and the list is WordPress's
 * default (approved). A chosen status WordPress refuses is shown as that refusal, never quietly dropped.
 */
@Component({
  imports: [MatButton, MatIconButton, MatChipListbox, MatChipOption, MatIcon, MatPaginator, MatProgressBar, MatTooltip,
    CommentCard],
  templateUrl: "./comments-page.html",
  styleUrls: ["../posts/posts-page.css", "./comments-page.css"],
})
export class CommentsPage {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  protected readonly view = computed(() => readCommentsView(key => this.query().get(key)), {equal: sameCommentsView});
  protected readonly myId = computed(() => {
    const id = this.site.me()?.user?.id;
    return typeof id === "number" && id > 0 ? id : null;
  });
  protected readonly searchDraft = signal("");
  private searchTimer: ReturnType<typeof setTimeout> | undefined;

  protected readonly listing = signal<CommentPage | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  private generation = 0;

  /** Status counts; null until answered, or when WordPress refused them (then no chips). */
  private readonly totals = signal<StatusTotal[] | null>(null);
  private readonly mineTotal = signal<number | null>(null);
  private totalsGeneration = 0;
  protected readonly chips = computed(() => this.totals() ? filterChips(this.totals()!, this.mineTotal()) : []);
  protected readonly showFilter = computed(() => this.totals() !== null || this.view().filter !== "");
  protected readonly filterName = filterName;
  /** No status asked is WordPress's default, approved: the Approved chip is the one shown chosen. */
  protected readonly shownFilter = computed(() => this.view().filter || "approve");

  constructor() {
    effect(() => this.searchDraft.set(this.view().search));
    effect(() => {
      const id = this.site.connectionId(), view = this.view(), me = this.myId();
      untracked(() => void this.load(id, view, me));
    });
    effect(() => {
      const id = this.site.connectionId(), me = this.myId();
      untracked(() => void this.loadTotals(id, me));
    });
  }

  private async load(id: number | null, view = this.view(), me = this.myId(), fresh = false): Promise<void> {
    const generation = ++this.generation;
    this.listing.set(null);
    this.error.set("");
    const request = commentsRequest(view, me);
    if (id === null || request === null) { this.loading.set(false); return; }
    this.loading.set(true);
    try {
      const listing = await politely(() => invoke<CommentPage>("wp_comments_list", {connectionId: id, ...request, fresh}));
      if (generation === this.generation) this.listing.set(listing);
    } catch (error) {
      if (generation !== this.generation) return;
      if ((error as {code?: string})?.code === "rest_comment_invalid_page_number" && view.page > 1) {
        this.setQuery(commentsViewParams({page: 1}));
        return;
      }
      this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  /** The chips' counts. What an earlier answer showed is dropped first, so a refusal never leaves old counts. */
  private async loadTotals(id: number | null, me: number | null): Promise<void> {
    const generation = ++this.totalsGeneration;
    this.totals.set(null);
    this.mineTotal.set(null);
    if (id === null) return;
    const current = () => generation === this.totalsGeneration && id === this.site.connectionId();
    try {
      const totals = await politely(() => invoke<StatusTotal[]>("wp_comments_totals",
        {connectionId: id, statuses: [...COUNTED_STATUSES]}));
      if (!current()) return;
      this.totals.set(totals);
      if (me === null) return;
      const mine = await politely(() => invoke<StatusTotal[]>("wp_comments_totals",
        {connectionId: id, statuses: ["all"], query: {author: [me]}}));
      if (current()) this.mineTotal.set(mine[0]?.total ?? null);
    } catch {
      // Refused (no moderation rights) or not answered: no chips. Mine alone failing keeps the others.
    }
  }

  private setQuery(params: Record<string, string | null>): void {
    void this.router.navigate(["/wordpress/comments"], {queryParams: {...this.currentQuery(), ...params}});
  }
  private currentQuery(): Record<string, string> {
    const query: Record<string, string> = {};
    for (const key of this.query().keys) query[key] = this.query().get(key)!;
    return query;
  }
  protected choose(filter: CommentFilter): void { this.setQuery(commentsViewParams({filter, page: 1})); }
  protected typeSearch(text: string): void {
    this.searchDraft.set(text);
    clearTimeout(this.searchTimer);
    this.searchTimer = setTimeout(() => this.applySearch(), 400);
  }
  protected applySearch(): void {
    clearTimeout(this.searchTimer);
    const text = this.searchDraft().trim();
    if (text !== this.view().search) this.setQuery(commentsViewParams({search: text, page: 1}));
  }
  protected clearSearch(): void { this.searchDraft.set(""); this.applySearch(); }
  protected changePage(event: PageEvent): void { this.setQuery(commentsViewParams({page: event.pageIndex + 1})); }
  /** Asks WordPress again from the start: edit first even if the list was refused it before, counts anew. */
  protected refresh(): void {
    const id = this.site.connectionId();
    void this.load(id, this.view(), this.myId(), true);
    void this.loadTotals(id, this.myId());
  }
}
