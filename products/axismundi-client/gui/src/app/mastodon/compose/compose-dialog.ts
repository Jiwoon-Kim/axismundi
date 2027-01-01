import { Component, ElementRef, computed, effect, inject, signal, untracked, viewChild } from "@angular/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { type MatDialog, type MatDialogRef } from "@angular/material/dialog";
import { MatIcon } from "@angular/material/icon";
import { MatDivider } from "@angular/material/divider";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { CustomEmojis } from "./custom-emojis";
import { EmojiPickerSource } from "./emoji-picker-source";
import { EmojiPicker, type EmojiPick } from "./emoji-picker";
import { MatTooltip } from "@angular/material/tooltip";
import { MastodonText } from "../timeline/mastodon-content";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MastodonServer } from "../mastodon-server";
import { authorName } from "../timeline/timeline-model";
import {
  composeTitle, countedLength, chooseVisibility, languageList, publishLabel, searchLanguages, visibilityOf, visibilityText,
} from "./compose-model";
import { Composer } from "./composer";

/**
 * Mastodon web's composer form (features/compose/form.tsx) in an M3 dialog: a basic dialog, or a full-screen one in
 * a compact window (under 600px wide) or a short one (under 500px high, as Mastodon web's NARROW_HEIGHT). Header with
 * minimize and close; the visibility and language buttons; the replied post and the content warning above the text;
 * hints; the counter and Publish.
 *
 * NON-STANDARD: Mastodon web's toolbar also has "Who can quote", and its footer media and poll buttons; none of those
 * is written by this app yet, so they are not shown. Its emoji picker is laid out as the
 * Axismundi emoji plugin's here (emoji-picker.ts). Its text also suggests mentions, hashtags and emoji as
 * they are typed; that is not here either.
 */
@Component({
  selector: "app-mastodon-compose-dialog",
  imports: [MatButton, MatIconButton, MatIcon, MatDivider, MatMenu, MatMenuItem, MatMenuTrigger, MatTooltip, MastodonText,
    ApImageComponent, EmojiPicker],
  templateUrl: "./compose-dialog.html",
  styleUrl: "./compose-dialog.css",
  // The picker reads this server's custom emoji and this connection's Recent.
  providers: [{provide: EmojiPickerSource, useExisting: CustomEmojis}],
  host: {"(keydown.escape)": "escape($event)"},
})
export class ComposeDialog {
  protected readonly composer = inject(Composer);
  private readonly server = inject(MastodonServer);
  private readonly textarea = viewChild.required<ElementRef<HTMLTextAreaElement>>("text");
  protected readonly authorName = authorName;
  protected readonly visibilityText = visibilityText;
  protected readonly connectionId = computed(() => this.server.connectionId());
  protected readonly draft = this.composer.draft;
  protected readonly title = computed(() => composeTitle(this.draft()));
  protected readonly publish = computed(() => publishLabel(this.draft()));
  protected readonly direct = computed(() => this.draft().visibility === "direct");
  protected readonly cwFocused = signal(false);
  protected readonly count = computed(() => {
    const setup = this.composer.setup(), draft = this.draft();
    return {current: countedLength(draft.text, draft.spoilerText, setup?.charactersReservedPerUrl ?? 23), max: setup?.maxCharacters ?? 500};
  });
  /** The replied post's text, for the two-line quote above the draft (Mastodon web's ComposeReply). */
  protected readonly replyText = computed(() => {
    const status = this.draft().replyTo;
    return status ? new DOMParser().parseFromString(status.content, "text/html").body.textContent?.trim() ?? "" : "";
  });
  /** Mastodon web's followers-only reply hint: replying to another account's followers-only post. */
  protected readonly followersReply = computed(() => {
    const status = this.draft().replyTo;
    return status?.visibility === "private" && status.account.id !== this.server.summary()?.me?.id ? status.account.acct : null;
  });
  /** The current language and the account's own first, then the server's list by name. */
  protected readonly languages = computed(() =>
    languageList(this.composer.setup()?.languages ?? [], this.draft().language, this.server.summary()?.me?.language ?? null));
  protected readonly languageQuery = signal("");
  protected readonly languageResults = computed(() => searchLanguages(this.languages(), this.languageQuery()));
  private readonly languageSearch = viewChild<ElementRef<HTMLInputElement>>("languageSearch");
  protected readonly languageName = computed(() => {
    const code = this.draft().language;
    return this.composer.setup()?.languages.find(language => language.code === code)?.name ?? code ?? "";
  });

  private pickedSinceOpen = false;

  constructor() {
    // After an insertion the caret goes after it (Mastodon web's caretPosition), once the text shows the new value.
    effect(() => {
      const request = this.composer.caretRequest();
      if (!request) return;
      setTimeout(() => this.textarea().nativeElement.setSelectionRange(request.at, request.at));
    });
    effect(() => {
      if (!this.composer.focusRequest()) return;
      untracked(() => queueMicrotask(() => this.textarea().nativeElement.focus({preventScroll: true})));
    });
  }

  /** Mastodon web's onEmojiPick: at the caret; the picker closes unless Ctrl or Cmd was held. */
  protected emojiPicked(pick: EmojiPick, trigger: MatMenuTrigger): void {
    const text = this.textarea().nativeElement;
    const at = text.selectionStart ?? text.value.length;
    if (pick.pick.kind === "custom") this.composer.insertShortcode(pick.pick.emoji.shortcode, at);
    else this.composer.insertGlyph(pick.pick.item.emoji, at);
    this.pickedSinceOpen = true;
    if (!pick.keepOpen) trigger.closeMenu();
  }

  /** Closed after a pick, the writing goes on in the text; closed without one, focus goes back to the button. */
  protected emojiClosed(): void {
    if (!this.pickedSinceOpen) return;
    this.pickedSinceOpen = false;
    setTimeout(() => {
      const text = this.textarea().nativeElement, at = this.composer.caretRequest()?.at ?? text.value.length;
      text.focus({preventScroll: true});
      text.setSelectionRange(at, at);
    });
  }

  /** Each opening starts with an empty search, focused (Mastodon's Combobox autoFocus). */
  protected languageOpened(): void {
    this.languageQuery.set("");
    setTimeout(() => this.languageSearch()?.nativeElement.focus());
  }

  /**
   * Typing stays in the search: the menu's own keys (typeahead, Home, End) would take the focus away. Arrow down goes
   * to the results and Enter picks the first, as Mastodon's Combobox; Escape and Tab are left to the menu.
   */
  protected languageKey(event: KeyboardEvent): void {
    if (event.key === "Escape" || event.key === "Tab") return;
    event.stopPropagation();
    const first = (event.target as HTMLElement).closest(".mat-mdc-menu-content")?.querySelector<HTMLElement>("[mat-menu-item]");
    if (event.key === "ArrowDown" && first) { event.preventDefault(); first.focus(); }
    if (event.key === "Enter") { event.preventDefault(); first?.click(); }
  }

  protected escape(event: Event): void {
    if (event.defaultPrevented) return;
    event.preventDefault();
    this.composer.closeOrMinimize();
  }

  protected choose(choice: "public" | "private" | "unlisted", event: Event): void {
    // Mastodon web keeps the menu open on these, so that the box can be ticked after a radio is chosen.
    event.stopPropagation();
    const preferred = visibilityOf(this.server.summary()?.me?.privacy);
    this.composer.setVisibility(chooseVisibility(this.draft().visibility, choice, preferred));
  }

  protected cwKey(event: KeyboardEvent): void {
    if (event.isComposing) return;
    if (event.key === "Enter") { event.preventDefault(); this.textarea().nativeElement.focus(); }
    else if (event.key === "Escape") { event.preventDefault(); (event.target as HTMLInputElement).blur(); }
  }
}

/** Opens the composer's dialog; the Composer service decides when (compose/composer.ts). */
export function openComposeDialog(dialogs: MatDialog): MatDialogRef<ComposeDialog> {
  return dialogs.open(ComposeDialog, {
    panelClass: "mastodon-compose-dialog",
    // Escape and the scrim go to the composer, which minimizes a draft and closes an empty one.
    disableClose: true,
    autoFocus: false,
    restoreFocus: true,
    ariaLabelledBy: "mastodon-compose-title",
  });
}
