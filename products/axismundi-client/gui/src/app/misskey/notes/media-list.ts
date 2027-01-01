import { Component, computed, inject, input, signal } from "@angular/core";
import { MatDialog } from "@angular/material/dialog";
import { MatIcon } from "@angular/material/icon";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { AudioPlayer } from "../../mastodon/media/audio-player";
import { openMediaViewer } from "../../mastodon/media/media-viewer";
import type { ViewerItem } from "../../mastodon/media/media-viewer-model";
import { VideoPlayer } from "../../mastodon/media/video-player";
import { MastodonBlurhash } from "../../mastodon/timeline/mastodon-blurhash";
import { bytes, gridClass, mediaOf, type MisskeyDriveFile, startsHidden } from "./note-model";

/**
 * MkMediaList: a note's files as Misskey web lays them out. Files a browser cannot show are banners above; the rest
 * in a grid of one to four, or two columns for more. A file marked sensitive starts hidden under its blurhash with
 * "Sensitive / Click to show", and a click shows it (Misskey's defaults: no confirmation, no data saver). A shown
 * image opens the shared media viewer with the note's images; videos and sounds play in place, as Misskey's lightbox
 * takes images only. NON-STANDARD: the players are the Mastodon route's, verified there, not Misskey's own.
 */
@Component({
  selector: "app-misskey-media-list",
  imports: [MatIcon, ApImageComponent, MastodonBlurhash, VideoPlayer, AudioPlayer],
  templateUrl: "./media-list.html",
  styleUrl: "./media-list.css",
})
export class MisskeyMediaList {
  readonly files = input.required<MisskeyDriveFile[]>();
  readonly connectionId = input<number | null>(null);
  private readonly dialogs = inject(MatDialog);
  protected readonly media = computed(() => mediaOf(this.files()));
  protected readonly grid = computed(() => gridClass(this.media().grid.length));
  /** Sensitive files shown by a click, by id. */
  private readonly shown = signal<ReadonlySet<string>>(new Set());
  protected readonly bytes = bytes;

  protected hidden(file: MisskeyDriveFile): boolean {
    return startsHidden(file) && !this.shown().has(file.id);
  }

  protected show(file: MisskeyDriveFile): void {
    this.shown.update(shown => new Set([...shown, file.id]));
  }

  protected hide(file: MisskeyDriveFile): void {
    this.shown.update(shown => new Set([...shown].filter(id => id !== file.id)));
  }

  /** A single picture keeps its own shape up to Misskey's height limit (the "expand" appearance). */
  protected single(file: MisskeyDriveFile): string | null {
    const {width, height} = file.properties;
    if (this.media().grid.length !== 1 || !width || !height) return null;
    return `inline-size: min(100%, calc(min(360px, 50vh) * ${width} / ${height})); aspect-ratio: ${width} / ${height}`;
  }

  protected open(file: MisskeyDriveFile): void {
    const images = this.media().grid.filter(item => item.kind === "image" && !this.hidden(item.file)).map(item => item.file);
    const index = images.findIndex(image => image.id === file.id);
    if (index < 0) return;
    const items: ViewerItem[] = images.map(image => ({
      kind: "image", url: image.url, previewUrl: image.thumbnailUrl, description: image.comment,
      width: image.properties.width, height: image.properties.height, blurhash: image.blurhash, duration: null,
    }));
    openMediaViewer(this.dialogs, {items, index, connectionId: this.connectionId(), followRedirects: true});
  }
}
