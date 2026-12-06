import { Component, computed, inject, resource } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MAT_DIALOG_DATA, MatDialog, MatDialogActions, MatDialogClose, MatDialogContent, MatDialogTitle } from "@angular/material/dialog";
import { MatProgressBar } from "@angular/material/progress-bar";
import { invoke } from "@tauri-apps/api/core";
import { type CollectionResource, readStatus } from "./collection-resource";

/**
 * A document as received, for inspection beside what the view renders. Either a response the screen already holds
 * (`raw`, no request), or one resource read by id as the acting Actor (`read`): a single proxy read of that URL,
 * never several pages stitched into one document.
 */
export type RawDialogInput = {title: string; id: string} & (
  | {raw: string | null}
  | {read: {connectionId: number; actorId: string}});

export function openRawDialog(dialogs: MatDialog, data: RawDialogInput) {
  return dialogs.open(RawDialogComponent, {data, width: "48rem", maxWidth: "calc(100vw - 2rem)", autoFocus: "dialog"});
}

/** Pretty-prints JSON; anything that does not parse is shown exactly as received. */
function pretty(raw: string): string {
  try { return JSON.stringify(JSON.parse(raw), null, 2); } catch { return raw; }
}

@Component({
  selector: "app-ap-raw-dialog",
  imports: [MatButton, MatDialogTitle, MatDialogContent, MatDialogActions, MatDialogClose, MatProgressBar],
  template: `
    <h2 mat-dialog-title>Raw · {{ data.title }}</h2>
    <mat-dialog-content>
      <p class="id">{{ data.id }}</p>
      @if (request.isLoading()) { <mat-progress-bar mode="indeterminate" aria-label="Reading document" /> }
      @if (request.error(); as error) { <p class="error" role="alert">{{ readStatus(error) }}</p> }
      @if (text(); as text) { <pre tabindex="0">{{ text }}</pre> }
      @else if (!request.isLoading() && !request.error()) { <p class="id">No document body.</p> }
    </mat-dialog-content>
    <mat-dialog-actions align="end"><button matButton mat-dialog-close>Close</button></mat-dialog-actions>
  `,
  styles: `
    .id { color: var(--mat-sys-on-surface-variant); font: var(--mat-sys-body-small); overflow-wrap: anywhere; margin: 0 0 8px; }
    .error { color: var(--mat-sys-error); font: var(--mat-sys-body-small); }
    pre { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; font-size: 12px; }
  `,
})
export class RawDialogComponent {
  protected readonly data: RawDialogInput = inject(MAT_DIALOG_DATA);
  protected readonly readStatus = readStatus;
  protected readonly request = resource({
    params: () => "read" in this.data ? {...this.data.read, objectId: this.data.id} : undefined,
    loader: ({params}) => invoke<CollectionResource>("collection_resource", {...params, locales: navigator.languages}),
  });
  protected readonly text = computed(() => {
    const raw = "raw" in this.data ? this.data.raw : this.request.hasValue() ? this.request.value().raw : null;
    return raw == null ? null : pretty(raw);
  });
}
