import { Component, computed, effect, input, resource } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { emojiObjectUrl } from "./mfm-model";

/**
 * MkCustomEmoji: one custom emoji, by the image URL its caller resolved, through the Rust image loader (no
 * credentials, raster and size checks), never a direct `img.src`. `:name:` as text until the image arrives, and
 * after a failure or without a URL, as Misskey shows an emoji it cannot load. Shared by note text and, later,
 * reaction chips.
 */
@Component({
  selector: "app-misskey-custom-emoji",
  template: `@if (src(); as src) { <img [src]="src" [alt]="alt()" [title]="alt()" draggable="false" /> } @else { <span>{{ alt() }}</span> }`,
  styles: `:host { display: inline; }
    img { block-size: 2em; vertical-align: middle; transition: transform 0.2s ease; }
    img:hover { transform: scale(1.2); }
    :host(.normal) img { block-size: 1.25em; vertical-align: -0.25em; }
    :host(.normal) img:hover { transform: none; }`,
})
export class MisskeyCustomEmoji {
  readonly name = input.required<string>();
  readonly url = input<string | null>(null);
  readonly connectionId = input<number | null>(null);
  protected readonly alt = computed(() => `:${this.name()}:`);
  private readonly image = resource({
    params: () => { const url = this.url(); return url ? {url, followRedirects: false, connectionId: this.connectionId()} : undefined; },
    loader: ({params, abortSignal}) => emojiObjectUrl(() => invoke<ArrayBuffer>("read_ap_image", params), abortSignal),
  });
  protected readonly src = computed(() => this.image.hasValue() ? this.image.value() ?? null : null);

  constructor() {
    effect(onCleanup => {
      const src = this.src();
      if (src) onCleanup(() => URL.revokeObjectURL(src));
    });
  }
}
