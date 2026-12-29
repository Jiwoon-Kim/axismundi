import { Component, inject, signal } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MAT_DIALOG_DATA, MatDialog, MatDialogActions, MatDialogClose, MatDialogContent, MatDialogRef, MatDialogTitle } from "@angular/material/dialog";
import { MatIcon } from "@angular/material/icon";
import { MatOption, MatSelect, MatSelectTrigger } from "@angular/material/select";
import { errorText } from "../admin/admin-model";
import { NotificationFeed } from "./notification-feed";
import { POLICY_OPTIONS, POLICY_ROWS, type PolicyField, type PolicyValue } from "./notification-model";

export function openPolicyDialog(dialogs: MatDialog) {
  return dialogs.open(PolicyDialog, {width: "36rem", maxWidth: "calc(100vw - 2rem)", autoFocus: "dialog"});
}

/**
 * The server half of Mastodon web's notification settings: "Manage notifications from…" (policy_controls.tsx), read
 * from and written to `/api/v2/notifications/policy`. Each change is sent at once, as Mastodon web sends it; "Ignore"
 * asks first (ignore_notifications_modal). Mastodon web's other settings in that modal (unread highlight, the quick
 * filter bar, desktop alerts, sounds, grouping) are its own display choices, not the account's, and are not here.
 */
@Component({
  selector: "app-mastodon-policy-dialog",
  imports: [MatButton, MatDialogTitle, MatDialogContent, MatDialogActions, MatDialogClose, MatSelect, MatSelectTrigger, MatOption],
  template: `
    <h2 mat-dialog-title>Notification settings</h2>
    <mat-dialog-content>
      <h3>Manage notifications from…</h3>
      @if (feed.policy(); as policy) {
        @for (row of rows; track row.field) {
          <div class="row">
            <div class="text"><strong [id]="'policy-' + row.field">{{ row.title }}</strong><span>{{ row.hint }}</span></div>
            <mat-select [value]="policy[row.key]" [attr.aria-labelledby]="'policy-' + row.field" [disabled]="busy() !== null"
              panelWidth="20rem" (selectionChange)="change(row.field, $event.value, $event.source)">
              <mat-select-trigger>{{ optionText(policy[row.key]) }}</mat-select-trigger>
              @for (o of options; track o.value) {
                <mat-option [value]="o.value"><span class="option">{{ o.text }}<small>{{ o.meta }}</small></span></mat-option>
              }
            </mat-select>
          </div>
        }
      }
      @if (error()) { <p class="error" role="alert">{{ error() }}</p> }
    </mat-dialog-content>
    <!-- Angular Material / M3 dialog actions: text buttons at the end (Mastodon web's filled "Done" sits at the start). -->
    <mat-dialog-actions align="end"><button matButton mat-dialog-close>Done</button></mat-dialog-actions>
  `,
  styles: `
    h3 { margin: 0 0 8px; font: var(--mat-sys-title-medium); color: var(--mat-sys-on-surface); }
    .row { display: flex; align-items: center; gap: 16px; padding-block: 8px; }
    .text { flex: 1; display: grid; }
    .text strong { font: var(--mat-sys-title-small); color: var(--mat-sys-on-surface); }
    .text span { font: var(--mat-sys-body-medium); color: var(--mat-sys-on-surface-variant); }
    mat-select { flex: none; inline-size: 7.5rem; border: 1px solid var(--mat-sys-outline); border-radius: var(--mat-sys-corner-small); }
    /* The panel is placed against the trigger, so the box's padding sits inside the trigger: the panel then starts
       at the box's own edge rather than at the text. */
    mat-select ::ng-deep .mat-mdc-select-trigger { padding: 8px 12px; box-sizing: border-box; }
    .option { display: grid; padding-block: 4px; }
    .option small { font: var(--mat-sys-body-small); color: var(--mat-sys-on-surface-variant); }
    .error { color: var(--mat-sys-error); }
  `,
})
export class PolicyDialog {
  protected readonly feed = inject(NotificationFeed);
  private readonly dialogs = inject(MatDialog);
  protected readonly rows = POLICY_ROWS;
  protected readonly options = POLICY_OPTIONS;
  protected readonly busy = signal<PolicyField | null>(null);
  protected readonly error = signal("");
  /** The closed select shows the choice alone; its hint is in the open list, as Mastodon web's dropdown. */
  protected optionText(value: PolicyValue): string {
    return POLICY_OPTIONS.find(o => o.value === value)?.text ?? value;
  }

  protected change(field: PolicyField, value: PolicyValue, select: MatSelect): void {
    if (value !== "drop") { this.send(field, value, select); return; }
    // As Mastodon web: Ignore is confirmed first, with "Filter instead" beside it.
    const row = POLICY_ROWS.find(r => r.field === field)!;
    this.dialogs.open(IgnoreDialog, {data: row.ignore, width: "30rem", maxWidth: "calc(100vw - 2rem)"}).afterClosed()
      .subscribe((answer: PolicyValue | undefined) => {
        if (answer) this.send(field, answer, select);
        else select.value = this.feed.policy()?.[row.key];
      });
  }

  private send(field: PolicyField, value: PolicyValue, select: MatSelect): void {
    this.busy.set(field);
    this.error.set("");
    const key = POLICY_ROWS.find(r => r.field === field)!.key;
    this.feed.setPolicy(field, value).catch(error => {
      this.error.set(errorText(error, "notifications"));
      select.value = this.feed.policy()?.[key];
    }).finally(() => {
      this.busy.set(null);
      // The select shows what the server now holds ("Filter instead" lands here as filter).
      select.value = this.feed.policy()?.[key];
    });
  }
}

/** Mastodon web's ignore_notifications_modal, in its words. Closes with the value to send, or nothing. */
@Component({
  selector: "app-mastodon-ignore-dialog",
  imports: [MatButton, MatIcon, MatDialogTitle, MatDialogContent, MatDialogActions],
  template: `
    <h2 mat-dialog-title>{{ title }}</h2>
    <mat-dialog-content>
      <ul>
        <li><mat-icon aria-hidden="true">inventory_2</mat-icon>You can review filtered notifications separately</li>
        <li><mat-icon aria-hidden="true">person_alert</mat-icon>You'll still be able to accept, reject, or report users</li>
        <li><mat-icon aria-hidden="true">shield_question</mat-icon>Filtering helps avoid potential confusion</li>
      </ul>
      <p>Mastodon cannot inform users that you've ignored their notifications. Ignoring notifications will not stop the messages themselves from being sent.</p>
    </mat-dialog-content>
    <mat-dialog-actions>
      <button matButton type="button" (click)="ref.close('filter')">Filter instead</button>
      <span class="spacer"></span>
      <button matButton type="button" (click)="ref.close()">Cancel</button>
      <button matButton type="button" class="destructive" (click)="ref.close('drop')">Ignore notifications</button>
    </mat-dialog-actions>
  `,
  styles: `
    ul { list-style: none; margin: 0 0 16px; padding: 0; display: grid; gap: 12px; }
    li { display: flex; align-items: center; gap: 12px; }
    p { margin: 0; color: var(--mat-sys-on-surface-variant); }
    .spacer { flex: 1; }
    .destructive { --mat-button-text-label-text-color: var(--mat-sys-error); }
  `,
})
export class IgnoreDialog {
  protected readonly title: string = inject(MAT_DIALOG_DATA);
  protected readonly ref = inject(MatDialogRef<IgnoreDialog, PolicyValue>);
}
