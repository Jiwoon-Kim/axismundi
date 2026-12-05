import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, RouterLink } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { errorText } from "../media/media-model";
import { WordPressSite } from "../wordpress-site";
import { CommentCard } from "./comment-card";
import { type WpComment, commentAuthor } from "./comments-model";

/**
 * One comment on its own page (a link from elsewhere): the comment, and above it the comment it replies to when that
 * one can be read. The post it answers is the card's own link; the whole thread is under that post.
 */
@Component({
  imports: [RouterLink, MatIconButton, MatIcon, MatProgressBar, CommentCard],
  template: `
    <div class="bar">
      <a matIconButton routerLink="/wordpress/comments" aria-label="Back to comments"><mat-icon>arrow_back</mat-icon></a>
      <h1>Comment</h1>
    </div>
    @if (loading()) { <mat-progress-bar mode="indeterminate" aria-label="Loading" /> }
    <div class="scroll">
      @if (error()) {
        <p class="state" role="alert">{{ error() }}</p>
      } @else if (comment(); as item) {
        @if (parent(); as above) {
          <p class="label">In reply to {{ parentName() }}</p>
          <app-comment-card class="parent" [comment]="above" />
        } @else if (parentMissing()) {
          <p class="label">The comment this replies to cannot be shown.</p>
        }
        <app-comment-card [comment]="item" [openRoute]="false" />
      }
    </div>`,
  styles: `
    :host { display: flex; flex-direction: column; block-size: 100%; min-block-size: 0; }
    .bar { flex: none; display: flex; align-items: center; gap: 8px; padding: 8px 8px 4px; }
    h1 { margin: 0; font: var(--mat-sys-title-large); }
    .scroll { flex: 1; min-block-size: 0; overflow: auto; padding: 8px 16px 24px; }
    .scroll > * { box-sizing: border-box; max-inline-size: 840px; margin-inline: auto; }
    .parent { margin-block-end: 16px; opacity: 0.85; }
    .label { margin-block: 0 8px; font: var(--mat-sys-label-large); color: var(--mat-sys-on-surface-variant); }
    .state { margin: 0; padding: 16px 0; color: var(--mat-sys-on-surface-variant); }`,
})
export class CommentPage {
  private readonly site = inject(WordPressSite);
  private readonly params = toSignal(inject(ActivatedRoute).paramMap, {requireSync: true});
  private readonly id = computed(() => Number(this.params().get("id")));
  protected readonly comment = signal<WpComment | null>(null);
  protected readonly parent = signal<WpComment | null>(null);
  protected readonly parentMissing = signal(false);
  protected readonly parentName = computed(() => { const above = this.parent(); return above ? commentAuthor(above) : ""; });
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  private generation = 0;

  constructor() {
    effect(() => {
      const connectionId = this.site.connectionId(), id = this.id();
      untracked(() => void this.load(connectionId, id));
    });
  }

  private async load(connectionId: number | null, id: number): Promise<void> {
    const generation = ++this.generation;
    this.comment.set(null);
    this.parent.set(null);
    this.parentMissing.set(false);
    this.error.set("");
    if (connectionId === null || !Number.isInteger(id) || id <= 0) return;
    this.loading.set(true);
    try {
      const comment = await invoke<WpComment>("wp_comment_get", {connectionId, id});
      if (generation !== this.generation) return;
      this.comment.set(comment);
      const parentId = comment.parent ?? 0;
      if (parentId > 0) {
        try {
          const above = await invoke<WpComment>("wp_comment_get", {connectionId, id: parentId});
          if (generation === this.generation) this.parent.set(above);
        } catch {
          if (generation === this.generation) this.parentMissing.set(true);
        }
      }
    } catch (error) {
      if (generation === this.generation) this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }
}
