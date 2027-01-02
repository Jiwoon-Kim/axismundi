import { Component, computed, inject, input } from "@angular/core";
import { RouterLink } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MisskeyMfm } from "../mfm/mfm";
import { MastodonBlurhash } from "../../mastodon/timeline/mastodon-blurhash";
import { MisskeyServer } from "../misskey-server";
import { acct, type MisskeyNote, type MisskeyUser, relativeTime, userName, visibilityMark } from "./note-model";

/**
 * MkAvatar: the account's picture in a circle, over its blurhash. Redirects are followed: misskey.io's `avatarUrl` is
 * its media proxy, which answers 307 to the original (each hop is still checked by the image loader).
 */
@Component({
  selector: "app-misskey-avatar",
  imports: [ApImageComponent, MastodonBlurhash],
  template: `<app-mastodon-blurhash [hash]="user().avatarBlurhash" />
    @if (user().avatarUrl; as url) { <app-ap-image [url]="url" [followRedirects]="true" [connectionId]="server.connectionId()" /> }`,
  styles: `:host { position: relative; display: block; flex: none; overflow: hidden; border-radius: 50%;
    inline-size: var(--misskey-avatar, 58px); block-size: var(--misskey-avatar, 58px); background: var(--mat-sys-surface-container-high); }`,
})
export class MisskeyAvatar {
  readonly user = input.required<MisskeyUser>();
  protected readonly server = inject(MisskeyServer);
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
