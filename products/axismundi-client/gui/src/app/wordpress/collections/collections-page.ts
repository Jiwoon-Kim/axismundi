import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { NgTemplateOutlet } from "@angular/common";
import { RouterLink } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { type ActorPage, actorName } from "../actors/actors-model";
import { errorText } from "../media/media-model";
import { politely } from "../politely";
import { WordPressSite } from "../wordpress-site";
import { type CollectionPage, groupByOwner, ownerLabel, roleLabel, statusLabel } from "./collections-model";

const PER_PAGE = 50;

/**
 * The collection registry (BRIEF-COLLECTIONS-CMS.md): site- and Actor-owned collections, grouped by owner. Post and
 * Object collections (replies, likes, shares) belong on their owner's screen, not in this list. Read only. An Actor's
 * Following opens its members on the Actors screen; other roles have no member query yet.
 */
@Component({
  imports: [NgTemplateOutlet, RouterLink, MatButton, MatIconButton, MatIcon, MatPaginator, MatProgressBar, MatTooltip],
  templateUrl: "./collections-page.html",
  styleUrls: ["../posts/posts-page.css", "./collections-page.css"],
})
export class CollectionsPage {
  protected readonly site = inject(WordPressSite);
  protected readonly page = signal(1);
  protected readonly listing = signal<CollectionPage | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  /** Local Actor names from the Actors ledger; an Actor it does not return is named by its id. */
  private readonly actorNames = signal<ReadonlyMap<string, string>>(new Map());
  protected readonly groups = computed(() => groupByOwner(this.listing()?.items ?? []));
  protected readonly roleLabel = roleLabel;
  protected readonly statusLabel = statusLabel;
  protected readonly perPage = PER_PAGE;
  private generation = 0;

  constructor() {
    // Another site starts on its first page: a page number from the last one may not exist there.
    effect(() => {
      this.site.connectionId();
      untracked(() => { this.page.set(1); this.listing.set(null); });
    });
    effect(() => {
      const id = this.site.connectionId(), page = this.page();
      untracked(() => void this.load(id, page));
    });
    effect(() => {
      const id = this.site.connectionId();
      untracked(() => void this.loadNames(id));
    });
  }

  protected ownerName(owner: Parameters<typeof ownerLabel>[0]): string {
    return ownerLabel(owner, this.actorNames());
  }

  private async load(id: number | null, page: number): Promise<void> {
    // The last good page stays on screen while the next one loads, so a failed page move keeps its way back.
    const generation = ++this.generation;
    this.error.set("");
    if (id === null) { this.loading.set(false); return; }
    this.loading.set(true);
    try {
      const listing = await politely(() => invoke<CollectionPage>("ax_collections_list", {connectionId: id, page, perPage: PER_PAGE}));
      if (generation === this.generation) this.listing.set(listing);
    } catch (error) {
      if (generation === this.generation) this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  private async loadNames(id: number | null): Promise<void> {
    this.actorNames.set(new Map());
    if (id === null) return;
    try {
      const actors = await invoke<ActorPage>("ax_actors_list", {connectionId: id, page: 1, perPage: 100, query: {origin: "local"}});
      if (id === this.site.connectionId()) {
        this.actorNames.set(new Map(actors.items.filter(actor => actor.uuid).map(actor => [actor.uuid!, actorName(actor)])));
      }
    } catch {
      // Names are a convenience: without them each Actor is shown by its id.
    }
  }

  protected changePage(event: PageEvent): void { this.page.set(event.pageIndex + 1); }
  /** After a failed page move: back to the page that last loaded (or the first). */
  protected backToShown(): void { this.page.set(this.listing()?.page ?? 1); }
  protected refresh(): void { void this.load(this.site.connectionId(), this.page()); }
}
