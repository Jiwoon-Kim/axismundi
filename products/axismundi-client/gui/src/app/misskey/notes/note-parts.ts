import { Component, computed, effect, inject, input, resource } from "@angular/core";
import { RouterLink } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MisskeyEmojiBytes } from "../mfm/custom-emoji";
import { MisskeyMfm } from "../mfm/mfm";
import { emojiObjectUrl } from "../mfm/mfm-model";
import { MastodonBlurhash } from "../../mastodon/timeline/mastodon-blurhash";
import { MisskeyServer } from "../misskey-server";
import { acct, decorationStyle, type MisskeyAvatarDecoration, type MisskeyNote, type MisskeyUser, onlineLabel, relativeTime, userName, visibilityMark } from "./note-model";

/**
 * One avatar decoration, twice the avatar's size around it. Its bytes are read as an emoji's are, so that the same
 * decoration on many rows is one request while it is being read. Nothing shows until it arrives, or when it fails.
 */
@Component({
  selector: "app-misskey-avatar-decoration",
  template: `@if (src(); as src) { <img [src]="src" alt="" draggable="false" [style.rotate]="look().rotate" [style.scale]="look().scale"
    [style.translate]="look().translate" /> }`,
  styles: `img { position: absolute; z-index: 1; inset-block-start: -50%; left: -50%; inline-size: 200%; max-inline-size: none; pointer-events: none; }`,
})
export class MisskeyAvatarDecorationImage {
  readonly decoration = input.required<MisskeyAvatarDecoration>();
  readonly connectionId = input<number | null>(null);
  protected readonly look = computed(() => decorationStyle(this.decoration()));
  private readonly bytes = inject(MisskeyEmojiBytes);
  private readonly image = resource({
    params: () => ({url: this.decoration().url, connectionId: this.connectionId()}),
    loader: ({params, abortSignal}) => emojiObjectUrl(() => this.bytes.read(params.url, params.connectionId), abortSignal),
  });
  protected readonly src = computed(() => this.image.hasValue() ? this.image.value() : null);

  constructor() {
    effect(onCleanup => {
      const src = this.src();
      if (src) onCleanup(() => URL.revokeObjectURL(src));
    });
  }
}

/**
 * MkAvatar: the account's picture in a circle, over its blurhash, with the decorations it wears. Redirects are
 * followed: misskey.io's `avatarUrl` is its media proxy, which answers 307 to the original (each hop is still checked
 * by the image loader). `indicator` adds MkUserOnlineIndicator's dot, where Misskey web does: the note in detail and
 * the account rows, not every note of a timeline. The dot is as of when the note was read.
 * NON-STANDARD: a cat account has no ears.
 */
@Component({
  selector: "app-misskey-avatar",
  imports: [ApImageComponent, MastodonBlurhash, MisskeyAvatarDecorationImage],
  template: `<div class="picture"><app-mastodon-blurhash [hash]="user().avatarBlurhash" />
      @if (user().avatarUrl; as url) { <app-ap-image [url]="url" [followRedirects]="true" [connectionId]="server.connectionId()" /> }</div>
    @for (decoration of user().avatarDecorations; track $index) {
      <app-misskey-avatar-decoration [decoration]="decoration" [connectionId]="server.connectionId()" />
    }
    @if (indicator() && online(); as label) {
      <span class="indicator" role="img" [class]="user().onlineStatus" [attr.aria-label]="label" [title]="label"></span>
    }`,
  styles: `:host { position: relative; display: block; flex: none;
      inline-size: var(--misskey-avatar, 58px); block-size: var(--misskey-avatar, 58px); }
    .picture { position: absolute; inset: 0; overflow: hidden; border-radius: 50%; background: var(--mat-sys-surface-container-high); }
    .indicator { position: absolute; z-index: 2; inset-block-end: 0; left: 0; inline-size: 20%; block-size: 20%; border-radius: 50%;
      box-shadow: 0 0 0 3px var(--mat-sys-surface); }
    /* Misskey's own colors. */
    .online { background: #58d4c9; } .active { background: #e4bc48; } .offline { background: #ea5353; } .unknown { background: #888; }`,
})
export class MisskeyAvatar {
  readonly user = input.required<MisskeyUser>();
  readonly indicator = input(false);
  protected readonly server = inject(MisskeyServer);
  protected readonly online = computed(() => onlineLabel(this.user()));
}

/** MkUserName: the display name, or the username, with that user's custom emoji (plain MFM). */
@Component({
  selector: "app-misskey-user-name",
  imports: [MisskeyMfm],
  template: `<app-misskey-mfm [text]="name()" [author]="user()" [emojis]="user().emojis" [plain]="true" />`,
})
export class MisskeyUserName {
  readonly user = input.required<MisskeyUser>();
  protected readonly name = computed(() => userName(this.user()));
}

/**
 * The end of MkNoteHeader, and of MkNote's "Renoted by" row, where it is about the renote and not the renoted note:
 * the time, which opens the note, then its visibility and "local only". Material Symbols stand in for Misskey's
 * Tabler icons.
 */
@Component({
  selector: "app-misskey-note-info",
  imports: [RouterLink, MatIcon],
  template: `<a [routerLink]="['/misskey/notes', note().id]" [title]="note().createdAt"><time [attr.datetime]="note().createdAt">{{ time() }}</time></a>
    @if (visibility(); as mark) { <mat-icon [attr.aria-label]="mark.label" [title]="mark.label">{{ mark.icon }}</mat-icon> }
    @if (note().localOnly) { <mat-icon aria-label="Local only" title="Local only">public_off</mat-icon> }`,
  styles: `:host { flex: none; display: flex; align-items: center; gap: 0.5em; margin-inline-start: auto; font-size: 0.9em;
      color: var(--mat-sys-on-surface-variant); }
    a { color: inherit; text-decoration: none; } a:hover { text-decoration: underline; }
    mat-icon { font-size: 1em; inline-size: 1em; block-size: 1em; }`,
})
export class MisskeyNoteInfo {
  readonly note = input.required<MisskeyNote>();
  private readonly server = inject(MisskeyServer);
  protected readonly time = computed(() => relativeTime(this.note().createdAt, this.server.now()));
  protected readonly visibility = computed(() => visibilityMark(this.note()));
}

/** MkNoteHeader: the name, the handle, and on the right the note's time and marks. */
@Component({
  selector: "app-misskey-note-header",
  imports: [MisskeyMfm, MisskeyNoteInfo],
  template: `<app-misskey-mfm class="name" [text]="name()" [author]="note().user" [emojis]="note().user.emojis" [plain]="true" />
    @if (note().user.isBot) { <span class="bot">bot</span> }
    <span class="acct">{{ handle() }}</span>
    <app-misskey-note-info [note]="note()" />`,
  styles: `:host { display: flex; align-items: baseline; gap: 0.5em; min-inline-size: 0; white-space: nowrap; }
    .name { flex-shrink: 1; overflow: hidden; text-overflow: ellipsis; font-weight: bold; }
    .bot { flex: none; padding: 0 6px; border: 1px solid var(--mat-sys-outline-variant); border-radius: 4px; font-size: 80%; }
    .acct { flex-shrink: 9999999; overflow: hidden; text-overflow: ellipsis; color: var(--mat-sys-on-surface-variant); }`,
})
export class MisskeyNoteHeader {
  readonly note = input.required<MisskeyNote>();
  protected readonly name = computed(() => userName(this.note().user));
  protected readonly handle = computed(() => acct(this.note().user));
}
