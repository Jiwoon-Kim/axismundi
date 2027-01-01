import { Component, computed, inject, input } from "@angular/core";
import { RouterLink } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MisskeyServer } from "../misskey-server";
import { MisskeyNoteContent } from "./note-content";
import { MisskeyNoteSub } from "./note-sub";
import { MisskeyAvatar, MisskeyNoteHeader } from "./note-parts";
import { appearNote, isPureRenote, type MisskeyNote, relativeTime, userName } from "./note-model";

/**
 * MkNote: one note in a timeline. A reply shows the note it answers above it (MkNoteSub); a pure renote shows
 * "Renoted by" with the renote's own time, then the renoted note. The time in the header opens the note.
 * NON-STANDARD, for now: reactions are not shown (they come with reacting), and the footer's buttons are counts
 * only, as nothing is written yet.
 */
@Component({
  selector: "app-misskey-note",
  imports: [RouterLink, MatIcon, MisskeyAvatar, MisskeyNoteHeader, MisskeyNoteContent, MisskeyNoteSub],
  templateUrl: "./note-card.html",
  styleUrl: "./note-card.css",
})
export class MisskeyNoteCard {
  readonly note = input.required<MisskeyNote>();
  private readonly server = inject(MisskeyServer);
  protected readonly renote = computed(() => isPureRenote(this.note()));
  protected readonly appear = computed(() => appearNote(this.note()));
  protected readonly renoter = computed(() => userName(this.note().user));
  protected readonly renoteTime = computed(() => relativeTime(this.note().createdAt, this.server.now()));
}
