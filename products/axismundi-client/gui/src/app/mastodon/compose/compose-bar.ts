import { Component, computed, inject } from "@angular/core";
import { MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatTooltip } from "@angular/material/tooltip";
import { composeTitle } from "./compose-model";
import { Composer } from "./composer";

/**
 * Mastodon web's minimized composer (trigger.tsx, composerMinimized): the header alone, at the window's end corner,
 * with the app usable around it. A click on it, or on Expand, opens the draft again.
 */
@Component({
  selector: "app-mastodon-compose-bar",
  imports: [MatIconButton, MatIcon, MatTooltip],
  template: `
    @if (composer.display() === "minimized") {
      <section class="bar" aria-label="Minimized composer" (click)="expand($event)">
        <h2>{{ title() }}</h2>
        <button matIconButton type="button" (click)="composer.expand()" aria-label="Expand composer" matTooltip="Expand composer">
          <mat-icon aria-hidden="true">open_in_full</mat-icon></button>
        <button matIconButton type="button" (click)="composer.close()" aria-label="Close" matTooltip="Close">
          <mat-icon aria-hidden="true">close</mat-icon></button>
      </section>
    }`,
  styles: `.bar { position: fixed; inset-inline-end: 16px; inset-block-end: 16px; z-index: 900; display: flex; align-items: center;
      gap: 4px; box-sizing: border-box; inline-size: min(280px, calc(100vw - 32px)); padding: 4px 4px 4px 16px;
      border-radius: var(--mat-sys-corner-large); background: var(--mat-sys-surface-container-high);
      box-shadow: var(--mat-sys-level3); color: var(--mat-sys-on-surface); cursor: pointer; }
    h2 { flex: 1 1 auto; margin: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font: var(--mat-sys-title-medium); }`,
})
export class ComposeBar {
  protected readonly composer = inject(Composer);
  protected readonly title = computed(() => composeTitle(this.composer.draft()));

  protected expand(event: Event): void {
    if (!(event.target as HTMLElement).closest("button")) this.composer.expand();
  }
}
