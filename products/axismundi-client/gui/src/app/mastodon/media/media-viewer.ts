import { Component, computed, effect, ElementRef, inject, resource, signal, viewChild } from "@angular/core";
import { MAT_DIALOG_DATA, MatDialog, MatDialogRef } from "@angular/material/dialog";
import { MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { invoke } from "@tauri-apps/api/core";
import { averageColor } from "../timeline/blurhash";
import { MastodonBlurhash } from "../timeline/mastodon-blurhash";
import { backdropColor, type ViewerData, wrapIndex, zoomable } from "./media-viewer-model";

/** Opens the viewer over the whole window; closing it gives focus back to what opened it (MatDialog's restoreFocus). */
export function openMediaViewer(dialogs: MatDialog, data: ViewerData): MatDialogRef<MediaViewer> {
  return dialogs.open(MediaViewer, {
    data, panelClass: "mastodon-media-viewer", backdropClass: "mastodon-media-viewer-backdrop", ariaLabel: "Media",
    width: "100vw", height: "100dvh", maxWidth: "100vw", maxHeight: "100dvh", autoFocus: "dialog", restoreFocus: true,
  });
}

async function blobUrl(params: {url: string; connectionId: number | null; full: boolean}): Promise<string> {
  return URL.createObjectURL(new Blob([await invoke<ArrayBuffer>("read_ap_image", {...params, followRedirects: false})]));
}

/**
 * Mastodon web's media modal (features/ui/components/media_modal.tsx) for images: one image at a time on a backdrop
 * from its blurhash, previous and next at the sides (and the arrow keys, wrapping), "Zoom to actual size" for an image
 * larger than the window (also by double-click), a click on the image showing or hiding the controls, a click beside
 * it closing, and numbered page dots. The preview the feed already showed stands in until the full image arrives.
 * It is handed a list of images and where to start; which media may open is the route's decision, not this view's.
 */
@Component({
  selector: "app-mastodon-media-viewer",
  templateUrl: "./media-viewer.html",
  styleUrl: "./media-viewer.css",
  imports: [MatIconButton, MatIcon, MatProgressBar, MatTooltip, MastodonBlurhash],
  host: {"(document:keydown)": "key($event)", "(window:resize)": "measure()"},
})
export class MediaViewer {
  private readonly data: ViewerData = inject(MAT_DIALOG_DATA);
  protected readonly ref = inject(MatDialogRef<MediaViewer>);
  protected readonly items = this.data.items;
  protected readonly index = signal(this.data.index);
  protected readonly item = computed(() => this.items[this.index()]!);
  protected readonly zoomed = signal(false);
  protected readonly navigationHidden = signal(false);
  protected readonly backdrop = computed(() => {
    const hash = this.item().blurhash;
    return backdropColor(hash ? averageColor(hash) : null);
  });
  private readonly view = signal({width: window.innerWidth, height: window.innerHeight});
  /**
   * The full image's own size, once it has arrived. Mastodon web reads `meta.original`; this client's media carry the
   * small copy's size (what the card reserves), so the loaded image is measured instead, which is the same number.
   */
  private readonly natural = signal<{width: number; height: number} | null>(null);
  protected readonly zoomable = computed(() => {
    const natural = this.natural();
    return natural ? zoomable(natural, this.view().width, this.view().height) : false;
  });
  private readonly stage = viewChild.required<ElementRef<HTMLElement>>("stage");
  private readonly rtl = getComputedStyle(document.body).direction === "rtl";

  private readonly preview = resource({
    params: () => {
      const url = this.item().previewUrl;
      return url && url !== this.item().url ? {url, connectionId: this.data.connectionId, full: false} : undefined;
    },
    loader: ({params}) => blobUrl(params),
  });
  private readonly full = resource({
    params: () => ({url: this.item().url, connectionId: this.data.connectionId, full: true}),
    loader: ({params}) => blobUrl(params),
  });
  private readonly fullSrc = computed(() => this.full.hasValue() ? this.full.value() : null);
  private readonly previewSrc = computed(() => this.preview.hasValue() ? this.preview.value() : null);
  protected readonly src = computed(() => this.fullSrc() ?? this.previewSrc());
  protected readonly loading = computed(() => this.full.isLoading());
  protected readonly failed = computed(() => this.full.status() === "error");

  constructor() {
    effect(onCleanup => {
      const src = this.fullSrc();
      if (src) onCleanup(() => URL.revokeObjectURL(src));
    });
    effect(onCleanup => {
      const src = this.previewSrc();
      if (src) onCleanup(() => URL.revokeObjectURL(src));
    });
  }

  protected go(index: number): void {
    this.index.set(wrapIndex(index, this.items.length));
    this.zoomed.set(false);
    this.natural.set(null);
  }

  protected step(by: number): void {
    if (this.items.length > 1) this.go(this.index() + by);
  }

  protected key(event: KeyboardEvent): void {
    // As Mastodon web: the arrow keys step (mirrored right-to-left); Escape is MatDialog's.
    if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey) return;
    const previous = this.rtl ? "ArrowRight" : "ArrowLeft", next = this.rtl ? "ArrowLeft" : "ArrowRight";
    if (event.key !== previous && event.key !== next) return;
    // An arrow key inside a zoomed image scrolls it, as it would any scrolled area.
    if (this.zoomed()) return;
    event.preventDefault();
    this.step(event.key === next ? 1 : -1);
  }

  protected loaded(image: HTMLImageElement): void {
    if (image.src === this.fullSrc()) this.natural.set({width: image.naturalWidth, height: image.naturalHeight});
  }

  protected measure(): void {
    this.view.set({width: window.innerWidth, height: window.innerHeight});
  }

  protected toggleZoom(event?: Event): void {
    event?.stopPropagation();
    if (!this.zoomable() && !this.zoomed()) return;
    this.zoomed.update(zoomed => !zoomed);
    if (!this.zoomed()) return;
    // NON-STANDARD: Mastodon web zooms toward the pointer and pans by dragging; here the actual-size image opens at its
    // centre in a scrolled area, which the wheel, the scroll bars and the keyboard move.
    requestAnimationFrame(() => {
      const stage = this.stage().nativeElement;
      stage.scrollTo({left: (stage.scrollWidth - stage.clientWidth) / 2, top: (stage.scrollHeight - stage.clientHeight) / 2});
    });
  }

  protected toggleNavigation(event: Event): void {
    event.stopPropagation();
    this.navigationHidden.update(hidden => !hidden);
  }

  protected close(): void {
    this.ref.close();
  }
}
