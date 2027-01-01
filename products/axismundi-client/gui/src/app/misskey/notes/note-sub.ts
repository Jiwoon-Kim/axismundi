import { Component, effect, inject, input, signal, untracked } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MisskeyServer } from "../misskey-server";
import { MisskeyNoteContent } from "./note-content";
import { MisskeyAvatar, MisskeyNoteHeader } from "./note-parts";
import { type MisskeyNote, SUB_DEPTH } from "./note-model";

/**
 * MkNoteSub: a note shown small, above the note it is answered by or below the note it answers. `detail` is a reply
 * under a note in detail: it asks for its own replies (`notes/children`, five) and shows them indented, down to
 * MkNoteSub's depth limit. A note that is gone (null) reads "Deleted note".
 */
@Component({
  selector: "app-misskey-note-sub",
  imports: [MisskeyAvatar, MisskeyNoteHeader, MisskeyNoteContent],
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
      }
      @if (error()) { <p class="error" role="alert">{{ error() }}</p> }
    } @else {
      <p class="deleted">Deleted note</p>
    }`,
  styles: `:host { display: block; padding: 16px 32px; font-size: 0.9em; position: relative; }
    :host(.children) { padding: 10px 0 0 16px; }
    .nested { margin-block-start: 10px; border-inline-start: 0.5px solid var(--mat-sys-outline-variant); }
    .main { display: flex; }
    app-misskey-avatar { --misskey-avatar: 38px; margin-inline-end: 8px; }
    .body { flex: 1; min-inline-size: 0; }
    app-misskey-note-header { margin-block-end: 2px; }
    .deleted { margin: 0; padding: 8px; text-align: center; opacity: 0.7; border: 1px dashed var(--mat-sys-outline-variant); border-radius: 8px; }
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
  protected readonly replies = signal<MisskeyNote[]>([]);
  protected readonly error = signal("");

  constructor() {
    effect(() => {
      const note = this.note(), connectionId = this.server.connectionId();
      // NON-STANDARD: MkNoteSub asks at its depth limit too and never shows the answer; here that request is not made.
      if (!this.detail() || !note || connectionId === null || this.depth() >= SUB_DEPTH) return;
      untracked(() => {
        invoke<MisskeyNote[]>("misskey_children", {connectionId, noteId: note.id, deep: true})
          .then(replies => this.replies.set(replies), error => this.error.set(String(error)));
      });
    });
  }
}
