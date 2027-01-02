import { Location } from "@angular/common";
import { afterNextRender, Component, computed, effect, ElementRef, inject, Injector, signal, untracked, viewChild } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, Router } from "@angular/router";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTabLink, MatTabNav, MatTabNavPanel } from "@angular/material/tabs";
import { invoke } from "@tauri-apps/api/core";
import { MisskeyMfm } from "../mfm/mfm";
import { MisskeyReactButton } from "../reactions/react-button";
import { MisskeyReacting } from "../reactions/reacting";
import { MisskeyReactionsViewer } from "../reactions/reactions-viewer";
import { MisskeyServer } from "../misskey-server";
import { MisskeyNoteContent } from "./note-content";
import { MisskeyNoteRenotes } from "./note-renotes";
import { MisskeyNoteSub } from "./note-sub";
import { MisskeyAvatar, MisskeyNoteInfo, MisskeyUserName } from "./note-parts";
import {
  acct, appearNote, conversationOrder, earlierNote, hasConversation, isPureRenote, type MisskeyNote, type MisskeyNoteList, relativeTime, userName, visibilityMark,
} from "./note-model";

/**
 * Misskey web's note page (pages/note.vue) with MkNoteDetailed: the note at full size, with what it answers above.
 * The note it answers is shown at once; the notes before that, and the replies below, come when asked ("Show
 * conversation", "Show replies"), as Misskey web asks for them only then. Each reply opens onto its own replies, a
 * few levels down (MkNoteSub).
 *
 * NON-STANDARD: Misskey web stops at ten notes above and thirty replies without a word. Here "Show earlier notes" and
 * "Show more replies" stand while the server has more, and are gone at the end.
 *
 * NON-STANDARD, for now: no Reactions tab, no "notes before/after by this user" buttons, and no remote-content caution with its link to the original.
 */
@Component({
  imports: [MatButton, MatIconButton, MatIcon, MatProgressBar, MatTabNav, MatTabLink, MatTabNavPanel, MisskeyAvatar, MisskeyUserName,
    MisskeyNoteInfo, MisskeyMfm, MisskeyNoteContent, MisskeyNoteSub, MisskeyNoteRenotes,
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
  /** Replies remain below the last one shown. */
  protected readonly moreReplies = signal(false);
  /** The note above the topmost one shown, when there is one to ask for. */
  protected readonly earlier = computed(() => earlierNote(this.conversation() ?? [], this.appear()?.reply));
  /** The topmost shown note answers one the server no longer gives. */
  protected readonly earlierGone = signal(false);
  private readonly injector = inject(Injector);
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  protected readonly tab = signal<"replies" | "renotes">("replies");
  /** The Renotes tab asks when it first opens, and keeps what it read when another tab shows. */
  protected readonly renotesOpened = signal(false);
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
    this.moreReplies.set(false);
    this.earlierGone.set(false);
    this.tab.set("replies");
    this.renotesOpened.set(false);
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

  /** MkNoteDetailed's loadConversation: the notes before the topmost one shown, top down. */
  protected loadConversation(): void {
    const a = this.appear(), connectionId = this.server.connectionId(), generation = this.generation;
    const held = this.conversation() ?? [], noteId = held[0]?.id ?? a?.replyId;
    if (!noteId || connectionId === null || this.conversationLoading()) return;
    this.conversationLoading.set(true);
    this.sideError.set("");
    invoke<MisskeyNote[]>("misskey_conversation", {connectionId, noteId}).then(notes => {
      if (generation !== this.generation) return;
      if (notes.length) this.keepPlace(noteId);
      this.earlierGone.set(!notes.length);
      this.conversation.set([...conversationOrder(notes), ...held]);
    }, error => { if (generation === this.generation) this.sideError.set(String(error)); })
      .finally(() => { if (generation === this.generation) this.conversationLoading.set(false); });
  }

  /** Notes put in above leave the one read where it is on screen: the browser's anchoring does not act at the top. */
  private keepPlace(noteId: string): void {
    const scroller = this.scroller().nativeElement;
    const top = () => scroller.querySelector(`[data-note="${CSS.escape(noteId)}"]`)?.getBoundingClientRect().top;
    const before = top();
    afterNextRender(() => {
      const after = top();
      if (before !== undefined && after !== undefined) scroller.scrollTop += after - before;
    }, {injector: this.injector});
  }

  /** MkNoteDetailed's loadReplies, thirty at a time, going on below the last one shown. */
  protected loadReplies(): void {
    const a = this.appear(), connectionId = this.server.connectionId(), generation = this.generation;
    if (!a || connectionId === null || this.repliesLoading()) return;
    const held = this.replies() ?? [];
    this.repliesLoading.set(true);
    this.sideError.set("");
    invoke<MisskeyNoteList>("misskey_children", {connectionId, noteId: a.id, untilId: held.at(-1)?.id}).then(page => {
      if (generation !== this.generation) return;
      this.replies.set([...held, ...page.notes]);
      this.moreReplies.set(page.more);
    }, error => { if (generation === this.generation) this.sideError.set(String(error)); })
      .finally(() => { if (generation === this.generation) this.repliesLoading.set(false); });
  }

  protected openTab(tab: "replies" | "renotes"): void {
    this.tab.set(tab);
    if (tab === "renotes") this.renotesOpened.set(true);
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
