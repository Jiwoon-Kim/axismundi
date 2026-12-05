import { Component, afterRenderEffect, computed, effect, inject, input, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MatButton } from "@angular/material/button";
import { MatProgressBar } from "@angular/material/progress-bar";
import { errorText } from "../media/media-model";
import { politely } from "../politely";
import { WordPressSite } from "../wordpress-site";
import { CommentCard } from "./comment-card";
import { type CommentPage, type WpComment, buildThread } from "./comments-model";

const PER_PAGE = 100;
const MAX_PAGES = 5;

/**
 * The comments under a post (docs/BRIEF-WP-REST-USERS-COMMENTS.md, 스레드): WordPress's comments on `post`, oldest
 * first, as a tree from `parent`. These are the post's WordPress comments only; ActivityPub replies to the same
 * object are another relation and never appear or count here. A reply whose parent is not readable stays, at the top.
 */
@Component({
  selector: "app-comment-thread",
  imports: [MatButton, MatProgressBar, CommentCard],
  template: `
    <h3 id="comments-heading">Comments @if (total() !== null) { <span class="count">{{ total() }}</span> }</h3>
    @if (loading()) { <mat-progress-bar mode="indeterminate" aria-label="Loading comments" /> }
    @if (error()) {
      <p class="state" role="alert">{{ error() }} <button matButton type="button" (click)="reload()">Retry</button></p>
    } @else if (!loading() && !entries().length) {
      <p class="state">No comments.</p>
    }
    <ul aria-labelledby="comments-heading">
      @for (entry of entries(); track entry.comment.id) {
        <li [style.margin-inline-start.px]="entry.depth * 24">
          <app-comment-card [comment]="entry.comment" [showPost]="false" [replyTo]="entry.replyTo" [orphan]="entry.orphan"
            [highlight]="entry.comment.id === highlight()" />
        </li>
      }
    </ul>
    @if (truncated()) { <p class="state">Only the first {{ shownCount() }} comments are shown.</p> }`,
  styles: `
    :host { display: block; margin-block-start: 32px; }
    h3 { display: flex; align-items: baseline; gap: 8px; margin: 0 0 12px; font: var(--mat-sys-title-medium); }
    .count { font: var(--mat-sys-label-large); color: var(--mat-sys-on-surface-variant); }
    ul { display: flex; flex-direction: column; gap: 8px; margin: 0; padding: 0; list-style: none; }
    .state { margin: 0; padding: 8px 0; color: var(--mat-sys-on-surface-variant); }`,
})
export class CommentThread {
  private readonly site = inject(WordPressSite);
  readonly post = input.required<number>();
  /** A comment to bring into view and mark (the feed's post link carries it as `?comment=`). */
  readonly highlight = input<number | null>(null);

  private readonly comments = signal<WpComment[]>([]);
  protected readonly total = signal<number | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly truncated = signal(false);
  protected readonly entries = computed(() => buildThread(this.comments()));
  protected readonly shownCount = computed(() => this.comments().length);
  private generation = 0;
  private scrolledTo: number | null = null;

  constructor() {
    effect(() => {
      const id = this.site.connectionId(), post = this.post();
      untracked(() => void this.load(id, post));
    });
    afterRenderEffect(() => {
      const target = this.highlight();
      if (target === null || target === this.scrolledTo || !this.entries().some(entry => entry.comment.id === target)) return;
      this.scrolledTo = target;
      document.getElementById(`comment-${target}`)?.scrollIntoView({block: "center"});
    });
  }

  protected reload(): void { void this.load(this.site.connectionId(), this.post()); }

  private async load(id: number | null, post: number): Promise<void> {
    const generation = ++this.generation;
    this.comments.set([]);
    this.total.set(null);
    this.error.set("");
    this.truncated.set(false);
    this.scrolledTo = null;
    if (id === null || !Number.isInteger(post) || post <= 0) return;
    this.loading.set(true);
    const items: WpComment[] = [];
    try {
      for (let page = 1; page <= MAX_PAGES; page++) {
        const found = await politely(() => invoke<CommentPage>("wp_comments_list",
          {connectionId: id, page, perPage: PER_PAGE, query: {post, order: "asc"}}));
        if (generation !== this.generation) return;
        items.push(...found.items);
        this.total.set(found.total);
        this.comments.set([...items]);
        if (page >= found.totalPages) break;
        if (page === MAX_PAGES) this.truncated.set(true);
      }
    } catch (error) {
      if (generation === this.generation) this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }
}
