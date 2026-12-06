import { Component, computed, inject } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MAT_DIALOG_DATA, MatDialog, MatDialogActions, MatDialogClose, MatDialogContent, MatDialogRef, MatDialogTitle } from "@angular/material/dialog";
import { ActorListComponent, type ActorListTarget } from "./actor-list.component";
import { type CollectionOpen, ObjectListComponent, type ObjectListTarget } from "./object-list.component";

export type CollectionDialogInput = {connectionId: number; viewer: string; open: CollectionOpen};
/** Where the reader went from inside the dialog; the page carries it out once the dialog is closed. */
export type CollectionDialogResult = {actor: string} | {object: {id: string; raw: boolean}};

const TITLES: Record<CollectionOpen["role"], string> = {replies: "Replies", likes: "Likes", shares: "Shares"};

/**
 * A collection an Object card points at (replies, likes, shares), read in place over the list it was opened from.
 * The row shape comes from where it was opened, not from the response type: likes and shares are Activities shown
 * by their actor, replies are Objects shown as cards. Paging stays inside the dialog.
 */
export function openCollectionDialog(dialogs: MatDialog, data: CollectionDialogInput) {
  return dialogs.open<CollectionDialogComponent, CollectionDialogInput, CollectionDialogResult>(CollectionDialogComponent,
    {data, width: "40rem", maxWidth: "calc(100vw - 2rem)", autoFocus: "dialog"});
}

@Component({
  selector: "app-ap-collection-dialog",
  imports: [MatButton, MatDialogTitle, MatDialogContent, MatDialogActions, MatDialogClose, ActorListComponent, ObjectListComponent],
  template: `
    <h2 mat-dialog-title>{{ title }}@if (data.open.ref.totalItems !== null) { · {{ data.open.ref.totalItems }} }</h2>
    <mat-dialog-content>
      @if (actorTarget(); as target) {
        <app-actor-list [target]="target" (openActor)="close({actor: $event})" />
      } @else if (objectTarget(); as target) {
        <app-object-list [target]="target" (openActor)="close({actor: $event})" (openObject)="close({object: $event})"
          (openCollection)="nested($event)" />
      }
    </mat-dialog-content>
    <mat-dialog-actions align="end"><button matButton mat-dialog-close>Close</button></mat-dialog-actions>
  `,
})
export class CollectionDialogComponent {
  protected readonly data: CollectionDialogInput = inject(MAT_DIALOG_DATA);
  private readonly ref = inject<MatDialogRef<CollectionDialogComponent, CollectionDialogResult>>(MatDialogRef);
  private readonly dialogs = inject(MatDialog);
  protected readonly title = TITLES[this.data.open.role];

  protected readonly actorTarget = computed((): ActorListTarget | null => {
    const {open, connectionId, viewer} = this.data;
    return open.role !== "replies" && open.ref.id ? {connectionId, viewer, role: open.role, url: open.ref.id} : null;
  });
  protected readonly objectTarget = computed((): ObjectListTarget | null => {
    const {open, connectionId, viewer} = this.data;
    return open.role === "replies" && open.ref.id ? {connectionId, viewer, role: "replies", url: open.ref.id} : null;
  });

  protected close(result: CollectionDialogResult): void {
    this.ref.close(result);
  }
  /** A reply's own counters open over this one; where the reader goes from there closes both. */
  protected nested(open: CollectionOpen): void {
    openCollectionDialog(this.dialogs, {connectionId: this.data.connectionId, viewer: this.data.viewer, open})
      .afterClosed().subscribe(result => { if (result) this.close(result); });
  }
}
