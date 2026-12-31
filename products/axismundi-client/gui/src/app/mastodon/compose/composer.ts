import { Service, computed, effect, inject, signal, untracked } from "@angular/core";
import { Router } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { MatDialog, type MatDialogRef } from "@angular/material/dialog";
import { MatSnackBar } from "@angular/material/snack-bar";
import { firstValueFrom } from "rxjs";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import { ConfirmDialog, type Confirm } from "../confirm-dialog";
import { HomeFeed } from "../timeline/home-feed";
import { insertGlyph, insertShortcode } from "./emoji-picker-model";
import type { MastodonStatus } from "../timeline/timeline-model";
import {
  type Draft, type MastodonComposeSetup, type Visibility, changed, composeErrors, newDraft, newStatus, replyDraft, visibilityOf,
} from "./compose-model";

export type ComposeError = "empty" | "too-long";

/**
 * Mastodon web's composer (reducers/slices/composer.ts, reducers/compose.js) for the shown connection: one draft,
 * hidden, showing or minimized. Showing is a modal dialog (ComposeDialog: a basic dialog, full screen in a compact or
 * short window); minimized leaves the draft in a small bar at the window's end corner (ComposeBar) and the app usable.
 * Another connection drops the draft, as its account is another.
 */
@Service()
export class Composer {
  private readonly server = inject(MastodonServer);
  private readonly dialogs = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  private readonly router = inject(Router);
  private readonly home = inject(HomeFeed);

  readonly display = signal<"hidden" | "showing" | "minimized">("hidden");
  readonly draft = signal<Draft>(newDraft("public", null));
  /** The text the draft started with (a reply's mentions): only a change from it is a draft worth keeping. */
  private initialText = "";
  /** Mastodon web's idempotencyKey: new for every change, so the same post sent again is not posted twice. */
  private key = crypto.randomUUID();
  readonly submitting = signal(false);
  readonly errors = signal<ComposeError[]>([]);
  readonly setup = signal<MastodonComposeSetup | null>(null);
  /** Set to move focus into the text (Mastodon web's requestComposerFocus); the dialog clears it. */
  readonly focusRequest = signal(0);
  /** Where the caret goes after an insertion (Mastodon web's caretPosition), with a count so the same place repeats. */
  readonly caretRequest = signal<{at: number; n: number} | null>(null);
  readonly changed = computed(() => changed(this.draft(), this.initialText));
  private dialog: MatDialogRef<unknown> | null = null;
  private loadedFor: number | null = null;
  private generation = 0;
  /** Which draft is shown: a post's answer that comes after its draft was closed (or another opened) leaves this one. */
  private serial = 0;

  constructor() {
    effect(() => {
      const id = this.server.connectionId();
      untracked(() => this.settle(id));
    });
  }

  private settle(id: number | null): void {
    if (id === this.loadedFor) return;
    this.loadedFor = id;
    this.generation++;
    this.hide();
    this.setup.set(null);
  }

  /**
   * The account's posting defaults. A language unset falls back, as Mastodon's preferred_posting_language does, to
   * the person's locale. NON-STANDARD: the API does not give the account's locale, so this app's language stands in.
   */
  private preferred(): {visibility: Visibility; language: string | null} {
    const me = this.server.summary()?.me;
    const locale = navigator.language.split("-")[0]?.toLowerCase() || null;
    return {visibility: visibilityOf(me?.privacy), language: me?.language || locale};
  }

  /** "New post": a fresh draft, unless one is in progress (Mastodon web asks first, then starts over). */
  async openNew(): Promise<void> {
    const {visibility, language} = this.preferred();
    await this.start(newDraft(visibility, language));
  }

  /** Reply: the replied post's mentions, visibility, language and warning (Mastodon web's COMPOSE_REPLY). */
  async openReply(status: MastodonStatus): Promise<void> {
    const {visibility, language} = this.preferred();
    await this.start(replyDraft(status, this.server.summary()?.me?.id ?? null, visibility, language));
  }

  private async start(draft: Draft): Promise<void> {
    if (this.changed()) {
      this.show();
      const ok = await this.confirmDiscard();
      if (!ok) { this.focusRequest.update(n => n + 1); return; }
    }
    this.serial++;
    this.submitting.set(false);
    this.draft.set(draft);
    this.initialText = draft.text;
    this.key = crypto.randomUUID();
    this.errors.set([]);
    this.show();
    this.focusRequest.update(n => n + 1);
    this.loadSetup();
  }

  /** Typing clears the errors it can mend (Mastodon web: the text clears both, a warning clears "empty"). */
  edit(change: Partial<Pick<Draft, "text" | "spoilerText">>): void {
    this.draft.update(draft => ({...draft, ...change}));
    this.key = crypto.randomUUID();
    if (change.text !== undefined) this.errors.set([]);
    else if (change.spoilerText) this.errors.update(errors => errors.filter(error => error !== "empty"));
  }

  /** Mastodon web's insertEmojiCompose: a custom emoji's shortcode at the caret, the caret after it. */
  insertShortcode(shortcode: string, position: number): void {
    const inserted = insertShortcode(this.draft().text, position, shortcode);
    this.edit({text: inserted.text});
    this.caretRequest.update(request => ({at: inserted.caret, n: (request?.n ?? 0) + 1}));
  }

  /** Mastodon web's insertEmojiCompose for a Unicode emoji: the sequence at the caret, the caret after it. */
  insertGlyph(glyph: string, position: number): void {
    const inserted = insertGlyph(this.draft().text, position, glyph);
    this.edit({text: inserted.text});
    this.caretRequest.update(request => ({at: inserted.caret, n: (request?.n ?? 0) + 1}));
  }

  /** As Mastodon web's changeComposeVisibility: another post, so another idempotency key. */
  setVisibility(visibility: Visibility): void {
    this.draft.update(draft => ({...draft, visibility}));
    this.key = crypto.randomUUID();
  }

  /**
   * NON-STANDARD: Mastodon web keeps the idempotency key when only the language changes; that makes a retry after a
   * lost answer return the post with its old language, so here the key changes with every field that is sent.
   */
  setLanguage(language: string): void {
    this.draft.update(draft => ({...draft, language}));
    this.key = crypto.randomUUID();
  }

  /** Mastodon web's minimizeComposerToggle. */
  minimize(): void {
    if (this.display() !== "showing") return;
    this.display.set("minimized");
    this.dialog?.close();
  }

  expand(): void {
    if (this.display() !== "minimized") return;
    this.show();
    this.focusRequest.update(n => n + 1);
  }

  /** Escape: minimize a draft worth keeping, close an empty one (closeOrMinimizeComposer). */
  closeOrMinimize(): void {
    if (this.changed()) this.minimize(); else void this.close();
  }

  /** Close: a draft worth keeping is deleted only once confirmed (closeComposer, COMPOSER_DRAFT_DELETE). */
  async close(): Promise<void> {
    if (this.changed() && !(await this.confirmDiscard())) { this.focusRequest.update(n => n + 1); return; }
    this.hide();
  }

  private hide(): void {
    this.serial++;
    this.display.set("hidden");
    this.dialog?.close();
    this.dialog = null;
    const {visibility, language} = this.preferred();
    this.draft.set(newDraft(visibility, language));
    this.initialText = "";
    this.errors.set([]);
    this.submitting.set(false);
  }

  private async confirmDiscard(): Promise<boolean> {
    const data: Confirm = {title: "Discard draft", message: "You have a draft already in progress. What would you like to do?",
      button: "Delete draft", cancel: "Continue draft"};
    const ref = this.dialogs.open<ConfirmDialog, Confirm, boolean>(ConfirmDialog, {data, autoFocus: "dialog"});
    return (await firstValueFrom(ref.afterClosed())) === true;
  }

  private show(): void {
    this.display.set("showing");
    if (this.dialog) return;
    // Imported here: the dialog's module imports this service.
    void import("./compose-dialog").then(({openComposeDialog}) => {
      if (this.display() !== "showing" || this.dialog) return;
      const ref = openComposeDialog(this.dialogs);
      this.dialog = ref;
      // Mastodon web's overlay click: minimize a draft, close an empty one.
      ref.backdropClick().subscribe(() => this.closeOrMinimize());
      ref.afterClosed().subscribe(() => {
        if (this.dialog === ref) this.dialog = null;
        // Closed by the overlay itself (not by this service): keep the draft if it is one, as Escape does.
        if (this.display() === "showing") {
          if (this.changed()) this.display.set("minimized"); else this.hide();
        }
      });
    });
  }

  private loadSetup(): void {
    const connectionId = this.server.connectionId();
    if (connectionId === null || this.setup()) return;
    const generation = this.generation;
    void invoke<MastodonComposeSetup>("mastodon_compose_setup", {connectionId}).then(setup => {
      if (generation === this.generation) this.setup.set(setup);
    }, () => { /* The limits fall back to Mastodon's own (500, 23); the server still checks. */ });
  }

  /** Publish (submitComposer, submitCompose): checked here first, then sent once per change of the draft. */
  submit(): void {
    const connectionId = this.server.connectionId();
    if (connectionId === null || this.submitting()) return;
    const setup = this.setup();
    const errors = composeErrors(this.draft(), setup?.maxCharacters ?? 500, setup?.charactersReservedPerUrl ?? 23);
    this.errors.set(errors);
    if (errors.length) return;
    // The answer belongs to this connection and this draft. Another connection's account takes nothing from it; a
    // draft closed meanwhile (or another opened) is not closed by it, though the post it made is still shown.
    const draft = this.draft(), generation = this.generation, serial = this.serial;
    this.submitting.set(true);
    void invoke<MastodonStatus>("mastodon_post_status", {connectionId, status: newStatus(draft), idempotencyKey: this.key})
      .then(status => {
        if (generation !== this.generation) return;
        if (serial === this.serial) this.hide();
        this.home.published(status);
        const message = status.visibility === "direct" ? "Message sent" : "Post published";
        this.snackBar.open(message, "Open", {duration: 10000}).onAction().subscribe(() => {
          void this.router.navigate(["/mastodon/statuses", status.id]);
        });
      }, error => {
        if (generation !== this.generation) return;
        // The same draft may be sent again with the same key: unchanged, it is the same post.
        if (serial === this.serial) this.submitting.set(false);
        this.snackBar.open(errorText(error, "this post"), "Dismiss", {duration: 8000});
      });
  }
}
