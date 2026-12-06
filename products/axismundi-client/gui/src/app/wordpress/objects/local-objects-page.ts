import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe } from "@angular/common";
import { ActivatedRoute, NavigationEnd, Router, RouterLink, RouterOutlet } from "@angular/router";
import { filter, map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatDialog } from "@angular/material/dialog";
import { MatTooltip } from "@angular/material/tooltip";
import { type ActorPick, type ActorPickerInput, ActorPickerDialog } from "../actors/actor-picker-dialog";
import { errorText } from "../media/media-model";
import { politely } from "../politely";
import { WordPressSite } from "../wordpress-site";
import { LOCAL_OBJECT_TYPES, MAX_OBJECT_TYPES, type LocalObjectPage, type ObjectAudience, type WpLocalObject, audienceIcon,
  audienceLabel, coAuthors, localObjectsRequest, localObjectsViewParams, objectActorName, objectIcon, objectStatusLabel,
  objectTitle, readLocalObjectsView, sameLocalObjectsView } from "./local-objects-model";

/**
 * Local Objects, WordPress route (docs/BRIEF-WP-OBJECTS.md §4): the local object ledger as a CMS reads it. A row
 * exists whatever Activities carried it — an object uploadMedia made and nothing has sent yet is listed too. Which rows
 * come back is the server's decision for this WordPress user (addressing and attribution against the Actors it can act
 * as); the filter narrows by attribution, never by "who reads as". Read-only.
 */
@Component({
  imports: [DatePipe, RouterLink, RouterOutlet, MatButton, MatIconButton, MatIcon, MatPaginator, MatProgressBar, MatTooltip],
  templateUrl: "./local-objects-page.html",
  styleUrls: ["../posts/posts-page.css", "../actors/actors-page.css", "../activities/activities-page.css", "./objects-page.css"],
})
export class LocalObjectsPage {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly dialogs = inject(MatDialog);
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  private readonly url = toSignal(this.router.events.pipe(filter(event => event instanceof NavigationEnd), map(() => this.router.url)),
    {initialValue: this.router.url});
  protected readonly openUuid = computed(() => {
    this.url();
    return this.route.firstChild?.snapshot.paramMap.get("uuid") ?? null;
  });
  protected readonly sidePane = this.site.twoPanes;
  protected readonly view = computed(() => readLocalObjectsView(key => this.query().get(key)), {equal: sameLocalObjectsView});

  protected readonly listing = signal<LocalObjectPage | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  private generation = 0;

  /** The Actor the filter names (by URI). Chosen in the dialog, or named from the rows when the view comes from a URL. */
  protected readonly filterActor = signal<ActorPick | null>(null);
  protected readonly filterActorName = computed(() => {
    const uri = this.view().attributedTo;
    if (!uri) return "";
    const chosen = this.filterActor();
    if (chosen?.id === uri) return chosen.name;
    for (const item of this.listing()?.items ?? []) {
      const actor = item.attributed_to.find(entry => entry.id === uri);
      if (actor) return objectActorName(actor);
    }
    return objectActorName({id: uri});
  });

  protected readonly types = LOCAL_OBJECT_TYPES;
  protected readonly typeFull = computed(() => this.view().types.length >= MAX_OBJECT_TYPES);
  protected readonly audienceOptions: {value: ObjectAudience | ""; label: string}[] = [{value: "", label: "Any audience"},
    {value: "public", label: "Public"}, {value: "followers", label: "Followers"}, {value: "direct", label: "Direct"}];
  protected readonly statusOptions = [{value: "", label: "Active"}, {value: "deleted", label: "Deleted"}, {value: "any", label: "Any status"}];
  protected readonly title = objectTitle;
  protected readonly icon = objectIcon;
  protected readonly actorName = objectActorName;
  protected readonly audienceLabel = audienceLabel;
  protected readonly audienceIcon = audienceIcon;
  protected readonly statusLabel = objectStatusLabel;
  protected readonly others = (item: WpLocalObject) => coAuthors(item)?.length ?? 0;

  constructor() {
    effect(() => {
      const id = this.site.connectionId(), view = this.view();
      untracked(() => void this.load(id, view));
    });
  }

  private async load(id: number | null, view = this.view(), fresh = false): Promise<void> {
    const generation = ++this.generation;
    this.listing.set(null);
    this.error.set("");
    if (id === null) { this.loading.set(false); return; }
    this.loading.set(true);
    try {
      const listing = await politely(() => invoke<LocalObjectPage>("ax_local_objects_list", {connectionId: id, ...localObjectsRequest(view, fresh)}));
      if (generation !== this.generation) return;
      this.listing.set(listing);
    } catch (error) {
      if (generation !== this.generation) return;
      this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  protected pickActor(): void {
    const connectionId = this.site.connectionId();
    if (connectionId === null) return;
    const data: ActorPickerInput = {connectionId, origin: "", selected: this.filterActor()?.uuid ?? "", title: "Attributed to"};
    this.dialogs.open<ActorPickerDialog, ActorPickerInput, ActorPick>(ActorPickerDialog, {data, width: "560px",
      autoFocus: "first-tabbable"})
      .afterClosed().subscribe(pick => {
        if (!pick) return;
        this.filterActor.set(pick.uuid ? pick : null);
        this.chooseActor(pick.id ?? "");
      });
  }

  private setQuery(params: Record<string, string | null>): void {
    void this.router.navigate(["/wordpress/objects"], {queryParams: {...this.currentQuery(), ...params}});
  }
  protected currentQuery(): Record<string, string> {
    const query: Record<string, string> = {};
    for (const key of this.query().keys) query[key] = this.query().get(key)!;
    return query;
  }
  protected changePage(event: PageEvent): void { this.setQuery(localObjectsViewParams({page: event.pageIndex + 1})); }
  protected chooseActor(attributedTo: string): void { this.setQuery(localObjectsViewParams({attributedTo, page: 1})); }
  protected chooseAudience(audience: ObjectAudience | ""): void { this.setQuery(localObjectsViewParams({audience, page: 1})); }
  protected chooseStatus(status: string): void { this.setQuery(localObjectsViewParams({status, page: 1})); }
  protected toggleType(type: string): void {
    const types = this.view().types;
    if (!types.includes(type) && types.length >= MAX_OBJECT_TYPES) return;
    this.setQuery(localObjectsViewParams({types: types.includes(type) ? types.filter(item => item !== type) : [...types, type], page: 1}));
  }
  protected refresh(): void { void this.load(this.site.connectionId(), this.view(), true); }
}
