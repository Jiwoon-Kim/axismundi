import { Component, inject } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MAT_DIALOG_DATA, MatDialogActions, MatDialogClose, MatDialogContent, MatDialogTitle } from "@angular/material/dialog";

/** `cancel` names the button that goes back ("Cancel" when not given). */
export type Confirm = {title: string; message: string; button: string; cancel?: string};

/** Mastodon web's confirmation_modal: a title, an optional message, Cancel and the action. Closes with true to go ahead. */
@Component({
  selector: "app-mastodon-confirm-dialog",
  imports: [MatButton, MatDialogTitle, MatDialogContent, MatDialogActions, MatDialogClose],
  template: `
    <h2 mat-dialog-title>{{ data.title }}</h2>
    @if (data.message) { <mat-dialog-content><p>{{ data.message }}</p></mat-dialog-content> }
    <mat-dialog-actions align="end">
      <button matButton mat-dialog-close>{{ data.cancel ?? "Cancel" }}</button>
      <button matButton [mat-dialog-close]="true">{{ data.button }}</button>
    </mat-dialog-actions>
  `,
})
export class ConfirmDialog {
  protected readonly data: Confirm = inject(MAT_DIALOG_DATA);
}
