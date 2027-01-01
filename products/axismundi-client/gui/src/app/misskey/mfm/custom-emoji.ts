import { Component, Service, computed, effect, inject, input, resource } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { emojiObjectUrl, sharedRead } from "./mfm-model";

/** The bytes of emoji images being read, shared by connection and URL (a note's text, its reactions, the picker). */
@Service()
export class MisskeyEmojiBytes {
  private readonly pending = new Map<string, Promise<ArrayBuffer>>();

  read(url: string, connectionId: number | null): Promise<ArrayBuffer> {
    return sharedRead(this.pending, `${connectionId ?? ""} ${url}`,
      () => invoke<ArrayBuffer>("read_ap_image", {url, followRedirects: true, connectionId}));
  }
}

/**
 * MkCustomEmoji: one custom emoji, by the image URL its caller resolved, through the Rust image loader (no
 * credentials, raster and size checks, redirects followed as the browser would: some servers' emoji URLs answer 301),
 * never a direct `img.src`. While the image is read, an empty square of the emoji's height holds its place, named
 * `:name:` for assistive technology; `:name:` shows as text only after a failure or without a URL, as Misskey shows
 * an emoji it cannot load. Shared by note text, reaction chips and the picker.
 */
@Component({
  selector: "app-misskey-custom-emoji",
  template: `@if (src(); as src) { <img [src]="src" [alt]="alt()" [title]="alt()" draggable="false" /> }
    @else if (loading()) { <span class="pending" role="img" [attr.aria-label]="alt()"></span> }
    @else { <span>{{ alt() }}</span> }`,
  styles: `:host { display: inline; }
    .pending { display: inline-block; block-size: 2em; inline-size: 2em; vertical-align: middle; }
    :host(.normal) .pending { block-size: 1.25em; inline-size: 1.25em; vertical-align: -0.25em; }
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
  private readonly bytes = inject(MisskeyEmojiBytes);
  private readonly image = resource({
    params: () => { const url = this.url(); return url ? {url, connectionId: this.connectionId()} : undefined; },
    loader: ({params, abortSignal}) => emojiObjectUrl(() => this.bytes.read(params.url, params.connectionId), abortSignal),
  });
  protected readonly src = computed(() => this.image.hasValue() ? this.image.value() ?? null : null);
  protected readonly loading = computed(() => this.image.isLoading());

  constructor() {
    effect(onCleanup => {
      const src = this.src();
      if (src) onCleanup(() => URL.revokeObjectURL(src));
    });
  }
}
