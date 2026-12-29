import { Component, ElementRef, effect, input, viewChild } from "@angular/core";
import { decodeBlurhash } from "./blurhash";

/** Decoded at this size and stretched by CSS, as Mastodon web: a blur needs no more pixels. */
const SIZE = 32;

/**
 * A Mastodon `blurhash` drawn as a blurred stand-in. Fills its positioned parent; draws nothing for a missing or
 * malformed hash. It never loads anything, so it may stand where sensitive media stay hidden.
 */
@Component({
  selector: "app-mastodon-blurhash",
  // Fixed attributes, not bindings: setting a canvas's width after it was drawn clears it.
  template: `<canvas #canvas width="32" height="32" aria-hidden="true"></canvas>`,
  styles: `:host { display: contents; }
    canvas { position: absolute; inset: 0; inline-size: 100%; block-size: 100%; display: block; }`,
})
export class MastodonBlurhash {
  readonly hash = input<string | null>(null);
  private readonly canvas = viewChild.required<ElementRef<HTMLCanvasElement>>("canvas");

  constructor() {
    effect(() => {
      const canvas = this.canvas().nativeElement;
      const context = canvas.getContext("2d");
      if (!context) return;
      const pixels = this.hash() ? decodeBlurhash(this.hash()!, SIZE, SIZE) : null;
      if (!pixels) {
        context.clearRect(0, 0, SIZE, SIZE);
        return;
      }
      const image = context.createImageData(SIZE, SIZE);
      image.data.set(pixels);
      context.putImageData(image, 0, 0);
    });
  }
}
