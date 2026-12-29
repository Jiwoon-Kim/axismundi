import { Component, computed, effect, input, resource } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";

/**
 * One remote image through the Rust loader (no credentials, raster and size checks, redirects only
 * when the reader allowed them), shown from a short-lived blob URL. Never a direct `img.src`.
 * Fills its positioned parent; draws nothing until the bytes arrive or when the load fails. A caller that knows where
 * to crop sets `--ap-image-position` (an `object-position`) on an ancestor; it decides nothing else.
 */
@Component({
  selector: "app-ap-image",
  template: `@if (src(); as src) { <img [src]="src" [alt]="alt()" /> }`,
  styles: `:host { display: contents; } img { position: absolute; inset: 0; inline-size: 100%; block-size: 100%; object-fit: cover;
    object-position: var(--ap-image-position, 50% 50%); display: block; }`,
})
export class ApImageComponent {
  readonly url = input.required<string>();
  readonly alt = input("");
  readonly followRedirects = input(false);
  /** The connection showing the image: only its server may be on a private network. */
  readonly connectionId = input<number | null>(null);

  private readonly image = resource({
    params: () => ({url: this.url(), followRedirects: this.followRedirects(), connectionId: this.connectionId()}),
    loader: async ({params}) => URL.createObjectURL(new Blob([await invoke<ArrayBuffer>("read_ap_image", params)])),
  });
  protected readonly src = computed(() => this.image.hasValue() ? this.image.value() : null);

  constructor() {
    effect(onCleanup => {
      const src = this.src();
      if (src) onCleanup(() => URL.revokeObjectURL(src));
    });
  }
}
