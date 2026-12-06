import { Component, computed, inject, input } from "@angular/core";
import { MatIconButton } from "@angular/material/button";
import { MatDialog } from "@angular/material/dialog";
import { MatIcon } from "@angular/material/icon";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import type { ReadDocument } from "./collection-pager";
import { openRawDialog } from "./raw-dialog.component";

/**
 * A collection container's more menu: Raw of the collection and of each page read so far, each one response read by
 * its own URL. Pages are never merged into one document. A context-menu shortcut can open this same menu later.
 */
@Component({
  selector: "app-ap-collection-more",
  imports: [MatIconButton, MatIcon, MatMenu, MatMenuItem, MatMenuTrigger],
  template: `
    <button matIconButton type="button" aria-label="Collection options" [matMenuTriggerFor]="menu"><mat-icon>more_vert</mat-icon></button>
    <mat-menu #menu="matMenu">
      @for (entry of entries(); track entry.id) {
        <button mat-menu-item type="button" (click)="raw(entry.id, entry.label)">Raw · {{ entry.label }}</button>
      }
    </mat-menu>
  `,
})
export class CollectionMoreComponent {
  /** Documents in read order; the root may come after a page that was opened on its own (`partOf`). */
  readonly documents = input.required<readonly ReadDocument[]>();
  readonly connectionId = input.required<number>();
  readonly viewer = input.required<string>();
  private readonly dialogs = inject(MatDialog);

  /**
   * Labelled by kind. Pages are numbered in the order they were read, not by the server's numbering, which is not
   * guessed from URLs.
   */
  protected readonly entries = computed(() => {
    let page = 0;
    return this.documents().map(document => ({id: document.id,
      label: document.kind === "collection" ? "Collection" : `Page ${++page} read`}));
  });
  protected raw(id: string, label: string): void {
    openRawDialog(this.dialogs, {title: label, id, read: {connectionId: this.connectionId(), actorId: this.viewer()}});
  }
}
