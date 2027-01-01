import { Component, computed, inject, input, signal } from "@angular/core";
import { NgTemplateOutlet } from "@angular/common";
import { RouterLink } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MisskeyServer } from "../misskey-server";
import { MisskeyMfm } from "../mfm/mfm";
import { parseMfm, urlsOf } from "../mfm/mfm-model";
import { MisskeyMediaList } from "./media-list";
import { MisskeyAvatar, MisskeyNoteHeader } from "./note-parts";
import { cwLabel, type MisskeyNote, pollState, shouldCollapse } from "./note-model";

/**
 * A note's own content as MkNote, MkNoteDetailed and MkNoteSub show it: the content warning with its button, then
 * the text, the files, the poll and a quoted note. `sub` is MkSubNoteContent: files and poll folded in a disclosure,
 * a quote as "RN: ...". `fold` is MkNote's "Show more" for a long note in a timeline.
 * The text and the warning are MFM (MisskeyMfm). NON-STANDARD: URL previews are not shown.
 */
@Component({
  selector: "app-misskey-note-content",
  imports: [NgTemplateOutlet, RouterLink, MatIcon, MisskeyMfm, MisskeyMediaList, MisskeyAvatar, MisskeyNoteHeader],
  templateUrl: "./note-content.html",
  styleUrl: "./note-content.css",
})
export class MisskeyNoteContent {
  readonly note = input.required<MisskeyNote>();
  readonly sub = input(false);
  readonly fold = input(false);
  protected readonly server = inject(MisskeyServer);
  protected readonly showContent = signal(false);
  private readonly unfolded = signal(false);
  protected readonly cwLabel = computed(() => cwLabel(this.note()));
  protected readonly long = computed(() => {
    const note = this.note();
    return this.fold() && shouldCollapse(note, note.text ? urlsOf(parseMfm(note.text)).length : 0);
  });
  protected readonly collapsed = computed(() => this.long() && !this.unfolded());
  protected readonly poll = computed(() => { const poll = this.note().poll; return poll ? pollState(poll, this.server.now()) : null; });
  protected readonly pollResults = signal(false);
  /** A quote: a renote that adds text, files or a poll of its own. */
  protected readonly quote = computed(() => this.note().renoteId ? this.note().renote : null);

  protected toggleFold(): void { this.unfolded.update(open => !open); }

  protected percent(votes: number, total: number): string {
    return total ? `${(votes / total) * 100}%` : "0%";
  }
}
