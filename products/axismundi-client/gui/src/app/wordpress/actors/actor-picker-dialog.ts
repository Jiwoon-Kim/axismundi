import { Component, inject, signal } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { MAT_DIALOG_DATA, MatDialogActions, MatDialogClose, MatDialogContent, MatDialogRef, MatDialogTitle } from "@angular/material/dialog";
import { MatButton } from "@angular/material/button";
import { MatFormField, MatLabel } from "@angular/material/form-field";
import { MatInput } from "@angular/material/input";
import { MatIcon } from "@angular/material/icon";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { errorText } from "../media/media-model";
import { type ActorOrigin, type ActorPage, type WpActor, actorHandle, actorKind, actorName, webUrl } from "./actors-model";

export interface ActorPickerInput {connectionId: number; origin: ActorOrigin; selected: string; title: string}
/** The chosen Actor; `{uuid: ""}` clears the choice; closing without a result keeps it. */
/** `id` is the Actor URI (absent on "clear"): filters keyed by URI, such as attributedTo, need it. */
export interface ActorPick {uuid: string; name: string; id?: string}

const PER_PAGE = 20;

/**
 * Pick one Actor from the ledger by searching it on the server, one page at a time: the ledger may hold thousands of
 * Actors (a Mastodon-sized instance), so nothing is preloaded and nothing is filtered on the client.
 */
@Component({
  selector: "app-actor-picker-dialog",
  imports: [MatDialogTitle, MatDialogContent, MatDialogActions, MatDialogClose, MatButton, MatFormField, MatLabel, MatInput, MatIcon,
    MatPaginator, MatProgressBar, ContactAvatar],
  templateUrl: "./actor-picker-dialog.html",
  styleUrl: "./actor-picker-dialog.css",
})
export class ActorPickerDialog {
  protected readonly data: ActorPickerInput = inject(MAT_DIALOG_DATA);
  private readonly dialog = inject<MatDialogRef<ActorPickerDialog, ActorPick>>(MatDialogRef);

  protected readonly search = signal("");
  protected readonly page = signal(1);
  protected readonly listing = signal<ActorPage | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly chosen = signal<ActorPick | null>(null);
  protected readonly perPage = PER_PAGE;
  private generation = 0;

  protected readonly actorName = actorName;
  protected readonly actorHandle = actorHandle;
  protected readonly actorKind = actorKind;
  protected readonly icon = (actor: WpActor) => webUrl(actor.icon);

  constructor() {
    void this.load();
  }

  protected submitSearch(value: string): void {
    this.search.set(value.trim());
    this.page.set(1);
    void this.load();
  }

  protected changePage(event: PageEvent): void {
    this.page.set(event.pageIndex + 1);
    void this.load();
  }

  private async load(): Promise<void> {
    const generation = ++this.generation;
    this.loading.set(true);
    this.error.set("");
    try {
      const query = {origin: this.data.origin || null, search: this.search() || null};
      const page = await invoke<ActorPage>("ax_actors_list",
        {connectionId: this.data.connectionId, page: this.page(), perPage: PER_PAGE, query, fresh: false});
      if (generation === this.generation) this.listing.set(page);
    } catch (error) {
      if (generation === this.generation) { this.listing.set(null); this.error.set(errorText(error)); }
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  protected isChosen(actor: WpActor): boolean {
    return (this.chosen()?.uuid ?? this.data.selected) === actor.uuid;
  }

  protected choose(actor: WpActor): void { this.chosen.set({uuid: actor.uuid, name: actorName(actor), id: actor.id}); }
  protected confirm(): void { const pick = this.chosen(); if (pick) this.dialog.close(pick); }
  protected confirmWith(actor: WpActor): void { this.dialog.close({uuid: actor.uuid, name: actorName(actor), id: actor.id}); }
  protected clear(): void { this.dialog.close({uuid: "", name: ""}); }
}
