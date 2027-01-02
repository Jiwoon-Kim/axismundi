import { Component, inject, input, type OnInit, signal } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { invoke } from "@tauri-apps/api/core";
import { MisskeyServer } from "../misskey-server";
import { MisskeyNoteSub } from "./note-sub";
import { MisskeyAvatar, MisskeyNoteHeader } from "./note-parts";
import { isPureRenote, type MisskeyNote, type MisskeyNoteList } from "./note-model";

/**
 * MkNoteDetailed's Renotes tab: who shared the note, and what was said with it. `notes/renotes` sends both in one list.
 *
 * NON-STANDARD: Misskey web draws an account card for either, so a quote looks like a plain renote. Here a pure renote
 * is a row with the account, and a quote is shown with its text. They stay in one list, in the server's order: split in
 * two, a page of quotes only would read as "no renotes" while the server still has some. Whether more remain comes from
 * the page as it was received.
 */
@Component({
  selector: "app-misskey-note-renotes",
  imports: [MatButton, MatIcon, MisskeyAvatar, MisskeyNoteHeader, MisskeyNoteSub],
  template: `@for (n of notes(); track n.id) {
      @if (pure(n)) {
        <div class="renote">
          <app-misskey-avatar [user]="n.user" [indicator]="true" />
          <mat-icon aria-label="Renote" title="Renote">repeat</mat-icon>
          <app-misskey-note-header [note]="n" />
        </div>
      } @else {
        <app-misskey-note-sub class="quote" [note]="n" />
      }
    }
    @if (loading()) {
      <p class="status" role="status">Loading…</p>
    } @else if (error() || more()) {
      <div class="load"><button matButton="filled" type="button" (click)="load()">{{ error() ? "Try again" : "Show more renotes" }}</button></div>
    } @else if (notes()?.length === 0) {
      <!-- The count covers renotes this account is not given (visibility, mutes). -->
      <p class="status">{{ note().renoteCount ? "No renotes to show" : "No renotes" }}</p>
    }
    @if (error()) { <p class="error" role="alert">{{ error() }}</p> }`,
  styles: `:host { display: block; } :host([hidden]) { display: none; }
    .renote, .quote { border-block-end: 1px solid var(--mat-sys-outline-variant); }
    .renote { display: flex; align-items: center; gap: 8px; padding: 12px 32px; font-size: 0.9em; }
    .renote app-misskey-avatar { --misskey-avatar: 38px; }
    .renote mat-icon { flex: none; font-size: 1.25em; inline-size: 1em; block-size: 1em; color: var(--mat-sys-tertiary); }
    .renote app-misskey-note-header { flex: 1; }
    .load { display: flex; justify-content: center; padding: 16px; }
    .status { margin: 16px; text-align: center; color: var(--mat-sys-on-surface-variant); }
    .error { margin: 16px; color: var(--mat-sys-error); }
    @container (max-width: 450px) { .renote { padding: 12px 16px; } }`,
})
export class MisskeyNoteRenotes implements OnInit {
  readonly note = input.required<MisskeyNote>();
  private readonly server = inject(MisskeyServer);
  /** Null until answered. */
  protected readonly notes = signal<MisskeyNote[] | null>(null);
  protected readonly more = signal(false);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly pure = isPureRenote;

  /** The note page makes this anew for another note or connection, so one start is enough. */
  ngOnInit(): void { this.load(); }

  /** The next page, below the last note received, whichever kind it was. */
  protected load(): void {
    const connectionId = this.server.connectionId();
    if (connectionId === null || this.loading()) return;
    const held = this.notes() ?? [];
    this.loading.set(true);
    this.error.set("");
    invoke<MisskeyNoteList>("misskey_renotes", {connectionId, noteId: this.note().id, untilId: held.at(-1)?.id}).then(page => {
      this.notes.set([...held, ...page.notes]);
      this.more.set(page.more);
    }, error => this.error.set(String(error)))
      .finally(() => this.loading.set(false));
  }
}
