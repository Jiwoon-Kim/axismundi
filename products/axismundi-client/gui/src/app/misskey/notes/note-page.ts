import { Location } from "@angular/common";
import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, Router } from "@angular/router";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { invoke } from "@tauri-apps/api/core";
import { MisskeyMfm } from "../mfm/mfm";
import { MisskeyReactButton } from "../reactions/react-button";
import { MisskeyReacting } from "../reactions/reacting";
import { MisskeyReactionsViewer } from "../reactions/reactions-viewer";
import { MisskeyServer } from "../misskey-server";
import { MisskeyNoteContent } from "./note-content";
import { MisskeyNoteSub } from "./note-sub";
import { MisskeyAvatar, MisskeyUserName } from "./note-parts";
import {
  acct, appearNote, conversationOrder, hasConversation, isPureRenote, type MisskeyNote, relativeTime, userName, visibilityMark,
} from "./note-model";

/**
 * Misskey web's note page (pages/note.vue) with MkNoteDetailed: the note at full size, with what it answers above.
 * The note it answers is shown at once; the notes before that, and the replies below, come when asked ("Show
 * conversation", "Show replies"), as Misskey web asks for them only then. Each reply shows its own replies, a few
 * levels down (MkNoteSub).
 *
 * NON-STANDARD, for now: only the Replies tab (Renotes and Reactions come with those features), no reactions, no
 * "notes before/after by this user" buttons, and no remote-content caution with its link to the original.
 */
@Component({
  imports: [MatButton, MatIconButton, MatIcon, MatProgressBar, MisskeyAvatar, MisskeyUserName, MisskeyMfm, MisskeyNoteContent, MisskeyNoteSub,
    MisskeyReactionsViewer, MisskeyReactButton],
  templateUrl: "./note-page.html",
  styleUrl: "./note-page.css",
})
export class MisskeyNotePage {
  protected readonly server = inject(MisskeyServer);
  private readonly router = inject(Router);
  private readonly location = inject(Location);
  private readonly params = toSignal(inject(ActivatedRoute).paramMap, {requireSync: true});
  private readonly id = computed(() => this.params().get("id") ?? "");
  protected readonly note = signal<MisskeyNote | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  /** Null until answered; the loading flags say a request is out, so an empty list only ever means none. */
  protected readonly conversation = signal<MisskeyNote[] | null>(null);
  protected readonly replies = signal<MisskeyNote[] | null>(null);
  protected readonly conversationLoading = signal(false);
  protected readonly repliesLoading = signal(false);
  protected readonly sideError = signal("");
  private generation = 0;
  private readonly inApp = ((this.location.getState() as {navigationId?: number} | null)?.navigationId ?? 1) > 1;

  private readonly reacting = inject(MisskeyReacting);
  /** The note reacted to, with this account's reactions since it was shown. */
  protected readonly appear = computed(() => { const note = this.note(); return note ? this.reacting.view(appearNote(note)) : null; });
  protected readonly renote = computed(() => { const note = this.note(); return !!note && isPureRenote(note); });
  protected readonly hasConversation = computed(() => { const a = this.appear(); return !!a && hasConversation(a); });

  constructor() {
    effect(() => {
      const connectionId = this.server.connectionId(), id = this.id();
      untracked(() => this.load(connectionId, id));
    });
  }

  private load(connectionId: number | null, id: string): void {
    const generation = ++this.generation;
    this.note.set(null);
    this.conversation.set(null);
    this.replies.set(null);
    this.conversationLoading.set(false);
    this.repliesLoading.set(false);
    this.error.set("");
    this.sideError.set("");
    if (connectionId === null || !id) { this.loading.set(false); return; }
    this.loading.set(true);
    invoke<MisskeyNote>("misskey_note", {connectionId, noteId: id}).then(note => {
      if (generation === this.generation) this.note.set(note);
    }, error => {
      if (generation === this.generation) this.error.set(String(error));
    }).finally(() => { if (generation === this.generation) this.loading.set(false); });
  }

  /** MkNoteDetailed's loadConversation: the notes before the one this answers, top down. */
  protected loadConversation(): void {
    const a = this.appear(), connectionId = this.server.connectionId(), generation = this.generation;
    if (!a?.replyId || connectionId === null) return;
    this.conversationLoading.set(true);
    invoke<MisskeyNote[]>("misskey_conversation", {connectionId, noteId: a.replyId}).then(notes => {
      if (generation === this.generation) this.conversation.set(conversationOrder(notes));
    }, error => { if (generation === this.generation) this.sideError.set(String(error)); })
      .finally(() => { if (generation === this.generation) this.conversationLoading.set(false); });
  }

  /** MkNoteDetailed's loadReplies: thirty. */
  protected loadReplies(): void {
    const a = this.appear(), connectionId = this.server.connectionId(), generation = this.generation;
    if (!a || connectionId === null) return;
    this.repliesLoading.set(true);
    invoke<MisskeyNote[]>("misskey_children", {connectionId, noteId: a.id}).then(notes => {
      if (generation === this.generation) this.replies.set(notes);
    }, error => { if (generation === this.generation) this.sideError.set(String(error)); })
      .finally(() => { if (generation === this.generation) this.repliesLoading.set(false); });
  }

  protected name(note: MisskeyNote): string { return userName(note.user); }
  protected handle(note: MisskeyNote): string { return acct(note.user); }
  protected visibility(note: MisskeyNote) { return visibilityMark(note); }
  /** MkTime's detail mode: the date and time, then how long ago. */
  protected detailTime(createdAt: string): string {
    return `${new Date(createdAt).toLocaleString()} (${relativeTime(createdAt, this.server.now())})`;
  }

  protected back(): void {
    if (this.inApp) this.location.back();
    else void this.router.navigate(["/misskey/timeline"]);
  }
}
