import { Component, ElementRef, Injector, afterNextRender, afterRenderEffect, computed, inject, input, signal, viewChild } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MatMenuTrigger } from "@angular/material/menu";
import type { MastodonTag } from "../timeline/timeline-model";
import { HashtagMenu } from "./hashtag-menu";

/**
 * The tags under a post, after Mastodon web's StatusHashtagBar (components/status/hashtag_bar.tsx): one line of chips,
 * each opening the hashtag menu, and "+N" for the ones that do not fit, which shows them all.
 *
 * NON-STANDARD: Mastodon web lists only the tags its text does not already show (computeHashtagBarForStatus), and
 * moves a last line of tags out of the text into the bar, deciding again on the translated text. Here every tag the
 * server recorded for the post is listed and the text is left as it is: `tags` is the post's own list, a link in the
 * text refers to one of them, and the bar stays the same whatever the text (a translation, a remote server's markup).
 */
@Component({
  selector: "app-mastodon-hashtag-bar",
  imports: [MatButton, MatMenuTrigger, HashtagMenu],
  template: `@if (tags().length) {
    <div class="wrapper" #wrapper>
      <div class="list" #list [class.all]="all()" [style.max-inline-size]="all() || maxWidth() === null ? null : maxWidth() + 'px'">
        @for (tag of unique(); track tag.name; let index = $index) {
          <button matButton="tonal" type="button" class="chip" [matMenuTriggerFor]="menu.panel()"
            [attr.inert]="!all() && hiddenFrom() >= 0 && index >= hiddenFrom() ? '' : null">#{{ tag.name }}</button>
          <app-mastodon-hashtag-menu #menu [name]="tag.name" />
        }
      </div>
      @if (hiddenCount() && !all()) {
        <button matButton="tonal" type="button" class="chip" (click)="showAll()">+{{ hiddenCount() }}</button>
      }
    </div>
  }`,
  // The one line of chips must not widen the card: as a grid item the bar would take the whole line as its minimum,
  // and then it never sees a narrower width to measure.
  styles: `:host { display: block; min-inline-size: 0; }
    .wrapper, .list { display: flex; gap: 4px; flex-wrap: nowrap; }
    .wrapper { padding-block: 2px; }
    /* The "+N" button lines up with the chips, which sit in the list's 2px padding. */
    .wrapper > .chip { margin-block: 2px; }
    .list { padding: 2px; overflow: hidden; position: relative; }
    .list.all { flex-wrap: wrap; overflow: visible; }
    .chip { flex-shrink: 0; --mat-button-tonal-container-height: 28px; --mat-button-tonal-horizontal-padding: 10px;
      font-weight: 700; }
    app-mastodon-hashtag-menu { display: contents; }`,
})
export class HashtagBar {
  readonly tags = input<readonly MastodonTag[]>([]);
  /** Each name once, for the chips' keys; the server sends each tag once anyway. */
  protected readonly unique = computed(() => {
    const seen = new Set<string>();
    return this.tags().filter(tag => !seen.has(tag.name) && seen.add(tag.name));
  });
  protected readonly all = signal(false);
  protected readonly hiddenFrom = signal(-1);
  protected readonly hiddenCount = signal(0);
  protected readonly maxWidth = signal<number | null>(null);
  private readonly wrapper = viewChild<ElementRef<HTMLElement>>("wrapper");
  private readonly list = viewChild<ElementRef<HTMLElement>>("list");
  private readonly injector = inject(Injector);

  constructor() {
    // Mastodon web's useOverflowButton: the chips that fit beside the "+N" button, measured again on resize.
    afterRenderEffect(onCleanup => {
      const list = this.list()?.nativeElement, wrapper = this.wrapper()?.nativeElement;
      this.unique();
      // Once "+N" shows, fewer chips fit beside it: measured again.
      this.hiddenCount();
      if (!list || !wrapper || this.all()) return;
      const measure = () => this.measure(list);
      const observer = new ResizeObserver(measure);
      observer.observe(wrapper);
      observer.observe(list);
      measure();
      onCleanup(() => observer.disconnect());
    });
  }

  /**
   * NON-STANDARD: Mastodon web leaves focus on the "+N" button it removes, so it falls to the page. Here it moves to
   * the first chip that was hidden, where the keyboard was going.
   */
  protected showAll(): void {
    const first = this.hiddenFrom();
    this.all.set(true);
    afterNextRender(() => {
      const chips = this.list()?.nativeElement.querySelectorAll<HTMLElement>(".chip");
      chips?.[first]?.focus();
    }, {injector: this.injector});
  }

  private measure(list: HTMLElement): void {
    const limit = (list.parentElement?.offsetWidth ?? 0) - (list.nextElementSibling?.scrollWidth ?? 0) - 4;
    const reset = () => { this.hiddenFrom.set(-1); this.hiddenCount.set(0); this.maxWidth.set(null); };
    if (limit <= 0) { reset(); return; }
    const chips = [...list.children].filter((child): child is HTMLElement => child instanceof HTMLElement && child.classList.contains("chip"));
    let visible = 0, width = 0;
    for (const chip of chips) {
      // The list is the chips' offset parent.
      const right = chip.offsetLeft + chip.offsetWidth;
      if (right > limit) break;
      visible++;
      width = right;
    }
    if (visible === chips.length) { reset(); return; }
    this.hiddenFrom.set(visible);
    this.hiddenCount.set(chips.length - visible);
    this.maxWidth.set(width);
  }
}
