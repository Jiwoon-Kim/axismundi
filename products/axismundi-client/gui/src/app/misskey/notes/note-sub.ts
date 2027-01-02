import { Component, effect, inject, input, signal, untracked } from "@angular/core";
import { RouterLink } from "@angular/router";
import { MatButton } from "@angular/material/button";
import { invoke } from "@tauri-apps/api/core";
import { MisskeyServer } from "../misskey-server";
import { MisskeyNoteContent } from "./note-content";
import { MisskeyAvatar, MisskeyNoteHeader } from "./note-parts";
import { type MisskeyNote, type MisskeyNoteList, SUB_DEPTH } from "./note-model";

/**
 * MkNoteSub: a note shown small, above the note it is answered by or below the note it answers. `detail` is a reply
 * under a note in detail: its own replies (`notes/children`, five at a time) show indented below it, down to
 * MkNoteSub's depth limit, where a link opens the note to read on. A note that is gone (null) reads "Original note unavailable".
 *
 * NON-STANDARD: MkNoteSub asks for the replies of every reply shown, by itself, so one page of replies can set off
 * hundreds of requests (311 measured for a thread of 310 notes) and stops at five without a word. Here a branch is
 * read only when it is opened: one press, one request, and "Show more replies" stands while the server has more.
 * `repliesCount` only offers to open a branch (and the link at the depth limit); it leaves out quotes and counts
 * replies this account cannot see, so the answer, not the count, says what there is.
 */
@Component({
  selector: "app-misskey-note-sub",
  imports: [RouterLink, MatButton, MisskeyAvatar, MisskeyNoteHeader, MisskeyNoteContent],
  template: `@if (note(); as n) {
      <div class="main">
        <app-misskey-avatar [user]="n.user" />
        <div class="body">
          <app-misskey-note-header [note]="n" />
          <app-misskey-note-content [note]="n" [sub]="true" />
        </div>
      </div>
      @if (depth() < depthLimit) {
        @for (reply of replies(); track reply.id) {
          <app-misskey-note-sub class="nested" [note]="reply" [detail]="true" [depth]="depth() + 1" [attr.data-note]="reply.id" />
        }
        @if (detail()) {
          @if (loading()) {
            <p class="status" role="status">Loading…</p>
          } @else if (replies() ? more() : n.repliesCount) {
            <button matButton type="button" class="more" (click)="load()">{{ replies() ? "Show more replies" : "Show replies" }}</button>
          } @else if (replies()?.length === 0) {
            <p class="status">No replies to show</p>
          }
        }
      } @else if (n.repliesCount) {
        <a matButton class="more" [routerLink]="['/misskey/notes', n.id]">View thread continuation</a>
      }
      @if (error()) { <p class="error" role="alert">{{ error() }}</p> }
    } @else {
      <p class="deleted">Original note unavailable</p>
    }`,
  styles: `:host { display: block; padding: 16px 32px; font-size: 0.9em; position: relative; }
    :host(.children) { padding: 10px 0 0 16px; }
    .nested { margin-block-start: 10px; border-inline-start: 0.5px solid var(--mat-sys-outline-variant); }
    .main { display: flex; }
    app-misskey-avatar { --misskey-avatar: 38px; margin-inline-end: 8px; }
    .body { flex: 1; min-inline-size: 0; }
    app-misskey-note-header { margin-block-end: 2px; }
    .deleted { margin: 0; padding: 8px; text-align: center; opacity: 0.7; border: 1px dashed var(--mat-sys-outline-variant); border-radius: 8px; }
    .more { margin-block-start: 4px; }
    .status { margin: 8px 0 0 12px; color: var(--mat-sys-on-surface-variant); }
    .error { margin: 4px 0 0; color: var(--mat-sys-error); }
    @container (max-width: 450px) { :host { padding: 14px 16px; } :host(.children) { padding: 10px 0 0 8px; } }`,
  host: {"[class.children]": "depth() > 1"},
})
export class MisskeyNoteSub {
  readonly note = input.required<MisskeyNote | null>();
  readonly detail = input(false);
  readonly depth = input(1);
  protected readonly depthLimit = SUB_DEPTH;
  private readonly server = inject(MisskeyServer);
  /** Null until this branch is opened. */
  protected readonly replies = signal<MisskeyNote[] | null>(null);
  protected readonly more = signal(false);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  /** Raised when another note or connection takes this place, so that a late answer is not put under it. */
  private generation = 0;

  constructor() {
    effect(() => {
      this.note(); this.server.connectionId();
      untracked(() => {
        this.generation++;
        this.replies.set(null);
        this.more.set(false);
        this.loading.set(false);
        this.error.set("");
      });
    });
  }

  /** The next five replies, below those shown. */
  protected load(): void {
    const note = this.note(), connectionId = this.server.connectionId(), generation = this.generation;
    if (!note || connectionId === null || this.loading()) return;
    const held = this.replies() ?? [];
    this.loading.set(true);
    this.error.set("");
    invoke<MisskeyNoteList>("misskey_children", {connectionId, noteId: note.id, deep: true, untilId: held.at(-1)?.id}).then(page => {
      if (generation !== this.generation) return;
      this.replies.set([...held, ...page.notes]);
      this.more.set(page.more);
    }, error => { if (generation === this.generation) this.error.set(String(error)); })
      .finally(() => { if (generation === this.generation) this.loading.set(false); });
  }
}
