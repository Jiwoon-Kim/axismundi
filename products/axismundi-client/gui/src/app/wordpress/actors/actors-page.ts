import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { NgTemplateOutlet } from "@angular/common";
import { ActivatedRoute, NavigationEnd, Router, RouterLink, RouterOutlet } from "@angular/router";
import { filter, map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatIcon } from "@angular/material/icon";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { sanitizeCommentHtml } from "../comments/comment-card";
import { errorText } from "../media/media-model";
import { politely } from "../politely";
import { WordPressSite } from "../wordpress-site";
import { ACTOR_TYPES, type ActorImport, type ActorLayout, type ActorOrigin, type ActorPage, type WpActor,
  actorHandle, actorKind, actorName, actorsRequest, groupByType, actorsViewParams, importResource, readActorsView, sameActorsView, statusLabel,
  webUrl } from "./actors-model";

/**
 * The Actor ledger, WordPress route (docs/BRIEF-WP-ACTORS-DIRECTORY.md): local and remote Actors are one ledger, so
 * one list; origin and type only filter it. What WordPress lets this account see decides the rows (edit for
 * manage_options, else the public view); the status filter and Import appear only when it answered in edit.
 * Opening a row shows the ledger's facts; the Actor itself is read on the ActivityPub route, by its id.
 * With a collection (a Following opened from Collections) only its members are listed, by type then name, under a
 * heading per type (docs/BRIEF-COLLECTION-MEMBER-QUERY.md).
 */
@Component({
  imports: [NgTemplateOutlet, RouterLink, RouterOutlet, MatButton, MatIconButton, MatButtonToggle, MatButtonToggleGroup,
    MatIcon, MatPaginator, MatProgressBar, MatTooltip, ContactAvatar],
  templateUrl: "./actors-page.html",
  styleUrls: ["../posts/posts-page.css", "./actors-page.css"],
})
export class ActorsPage {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  private readonly url = toSignal(this.router.events.pipe(filter(event => event instanceof NavigationEnd), map(() => this.router.url)),
    {initialValue: this.router.url});
  protected readonly openUuid = computed(() => {
    this.url();
    return this.route.firstChild?.snapshot.paramMap.get("uuid") ?? null;
  });
  protected readonly sidePane = this.site.twoPanes;
  protected readonly view = computed(() => readActorsView(key => this.query().get(key)), {equal: sameActorsView});
  /** What is asked of WordPress: the view without its layout, so switching list and grid reads nothing again. */
  private readonly requested = computed(() => ({...this.view(), layout: "list" as const}), {equal: sameActorsView});
  protected readonly searchDraft = signal("");
  private searchTimer: ReturnType<typeof setTimeout> | undefined;

  protected readonly listing = signal<ActorPage | null>(null);
  protected readonly typeGroups = computed(() => groupByType(this.listing()?.items ?? []));
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  private generation = 0;
  /** WordPress answered this connection in edit at least once since the last refresh: the edit-only controls show. */
  protected readonly editing = signal(false);

  protected readonly importOpen = signal(false);
  protected readonly importDraft = signal("");
  protected readonly importing = signal(false);
  protected readonly importError = signal("");
  protected readonly importValid = computed(() => importResource(this.importDraft()) !== null);

  protected readonly types = ACTOR_TYPES;
  /** Edit only; "" is the server's default (public and disabled). */
  protected readonly statusOptions = [{value: "", label: "Public and disabled"}, {value: "public", label: "Public"},
    {value: "disabled", label: "Disabled"}, {value: "tombstone", label: "Deleted"}, {value: "any", label: "Any status"}];
  protected readonly actorName = actorName;
  protected readonly actorHandle = actorHandle;
  protected readonly actorKind = actorKind;
  protected readonly statusLabel = statusLabel;
  protected readonly icon = (actor: WpActor) => webUrl(actor.icon);
  protected readonly banner = (actor: WpActor) => webUrl(actor.image);

  constructor() {
    effect(() => {
      this.site.connectionId();
      untracked(() => { this.editing.set(false); this.importOpen.set(false); });
    });
    effect(() => this.searchDraft.set(this.view().search));
    effect(() => {
      const id = this.site.connectionId(), view = this.requested();
      untracked(() => void this.load(id, view));
    });
  }

  private async load(id: number | null, view = this.requested(), fresh = false): Promise<void> {
    const generation = ++this.generation;
    this.listing.set(null);
    this.error.set("");
    if (id === null) { this.loading.set(false); return; }
    this.loading.set(true);
    try {
      const listing = await politely(() => invoke<ActorPage>("ax_actors_list", {connectionId: id, ...actorsRequest(view, fresh)}));
      if (generation !== this.generation) return;
      this.listing.set(listing);
      // A member query is asked in edit for any account that may read the collection, so its answer says nothing
      // about managing the ledger: only an unscoped listing decides the edit-only controls.
      if (!view.collection) {
        this.editing.set(listing.edit);
        if (!listing.edit) this.importOpen.set(false);
      }
    } catch (error) {
      if (generation !== this.generation) return;
      this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  /** Summary is the Actor's HTML: sanitized like a comment, then shown as text only (two lines on a card). */
  protected summaryText(actor: WpActor): string {
    return actor.summary ? (sanitizeCommentHtml(actor.summary).textContent ?? "").trim() : "";
  }

  private setQuery(params: Record<string, string | null>): void {
    void this.router.navigate(["/wordpress/actors"], {queryParams: {...this.currentQuery(), ...params}});
  }
  protected currentQuery(): Record<string, string> {
    const query: Record<string, string> = {};
    for (const key of this.query().keys) query[key] = this.query().get(key)!;
    return query;
  }
  protected typeSearch(text: string): void {
    this.searchDraft.set(text);
    clearTimeout(this.searchTimer);
    this.searchTimer = setTimeout(() => this.applySearch(), 400);
  }
  protected applySearch(): void {
    clearTimeout(this.searchTimer);
    const text = this.searchDraft().trim();
    if (text !== this.view().search) this.setQuery(actorsViewParams({search: text, page: 1}));
  }
  protected clearSearch(): void { this.searchDraft.set(""); this.applySearch(); }
  protected changePage(event: PageEvent): void { this.setQuery(actorsViewParams({page: event.pageIndex + 1})); }
  protected chooseOrigin(origin: ActorOrigin): void { this.setQuery(actorsViewParams({origin, page: 1})); }
  protected toggleType(type: string): void {
    const types = this.view().types;
    this.setQuery(actorsViewParams({types: types.includes(type) ? types.filter(item => item !== type) : [...types, type], page: 1}));
  }
  protected chooseStatus(status: string): void { this.setQuery(actorsViewParams({status, page: 1})); }
  /** Back to the whole ledger. */
  protected clearCollection(): void { this.setQuery(actorsViewParams({collection: "", page: 1})); }
  /** List or grid stays on the open Actor: only the query changes. */
  protected chooseLayout(layout: ActorLayout): void {
    void this.router.navigate([], {relativeTo: this.route.firstChild ?? this.route, queryParams: actorsViewParams({layout}),
      queryParamsHandling: "merge"});
  }
  protected refresh(): void {
    this.editing.set(false);
    void this.load(this.site.connectionId(), this.requested(), true);
  }

  protected toggleImport(): void {
    this.importOpen.update(open => !open);
    this.importError.set("");
  }
  /** Import Actor: the server fetches it (WebFinger for a handle) and adds or refreshes its ledger row; then it opens. */
  protected async runImport(): Promise<void> {
    const id = this.site.connectionId(), resource = importResource(this.importDraft());
    if (id === null || resource === null || this.importing()) return;
    this.importing.set(true);
    this.importError.set("");
    try {
      const result = await invoke<ActorImport>("ax_actor_import", {connectionId: id, resource});
      if (id !== this.site.connectionId()) return;
      this.importDraft.set("");
      this.importOpen.set(false);
      await this.router.navigate(["/wordpress/actors", result.actor.uuid], {queryParams: this.currentQuery()});
      void this.load(id, this.requested(), true);
    } catch (error) {
      if (id === this.site.connectionId()) this.importError.set(errorText(error));
    } finally {
      this.importing.set(false);
    }
  }
}
