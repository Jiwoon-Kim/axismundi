import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe } from "@angular/common";
import { ActivatedRoute, NavigationEnd, Router, RouterLink, RouterOutlet } from "@angular/router";
import { filter, map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatIcon } from "@angular/material/icon";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatDialog } from "@angular/material/dialog";
import { MatTooltip } from "@angular/material/tooltip";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { type ActorDetail, actorName, webUrl } from "../actors/actors-model";
import { type ActorPick, type ActorPickerInput, ActorPickerDialog } from "../actors/actor-picker-dialog";
import { errorText } from "../media/media-model";
import { politely } from "../politely";
import { WordPressSite } from "../wordpress-site";
import { ACTIVITY_TYPES, MAX_TYPES, type ActivityCollectionKind, type ActivityOrigin, type ActivityPage, type WpActivity, activitiesRequest,
  activitiesViewParams, activityActorName, activityTime, activityVerb, collectionSummary, objectLabel, readActivitiesView,
  sameActivitiesView, statusLabel } from "./activities-model";

/**
 * The Activity ledger, WordPress route (docs/BRIEF-WP-ACTIVITIES.md): ActivityPub collections seen as a CMS sees
 * them. Which rows come back is WordPress's decision for this session (manage_options sees all; otherwise the Actors it
 * can act as, plus what public outboxes publish). Origin and Actor/collection are independent filters: a row in an
 * outbox and an inbox at once (local delivery, self-addressing) is one row. Read-only: Activities come from C2S.
 */
@Component({
  imports: [DatePipe, RouterLink, RouterOutlet, MatButton, MatIconButton, MatButtonToggle, MatButtonToggleGroup, MatIcon,
    MatPaginator, MatProgressBar, MatTooltip, ContactAvatar],
  templateUrl: "./activities-page.html",
  styleUrls: ["../posts/posts-page.css", "../actors/actors-page.css", "./activities-page.css"],
})
export class ActivitiesPage {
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
  protected readonly view = computed(() => readActivitiesView(key => this.query().get(key)), {equal: sameActivitiesView});

  protected readonly listing = signal<ActivityPage | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  private generation = 0;
  protected readonly editing = signal(false);

  /**
   * The Actor the filter names. Nothing is preloaded: a ledger may hold thousands of Actors, so the filter is a search
   * dialog and only the chosen Actor is read (by uuid, when the view comes from a URL).
   */
  protected readonly filterActor = signal<ActorPick | null>(null);
  protected readonly filterActorName = computed(() => {
    const uuid = this.view().actor, chosen = this.filterActor();
    return !uuid ? "" : chosen?.uuid === uuid ? chosen.name : uuid;
  });

  protected readonly types = ACTIVITY_TYPES;
  /** A type chip that cannot be added: the request already names as many types as the server takes. */
  protected readonly typeFull = computed(() => this.view().types.length >= MAX_TYPES);
  protected readonly originOptions: {value: ActivityOrigin; label: string}[] = [{value: "", label: "All origins"},
    {value: "local", label: "Local"}, {value: "remote", label: "Remote"}];
  protected readonly statusOptions = [{value: "", label: "Active"}, {value: "undone", label: "Undone"}, {value: "any", label: "Any status"}];
  protected readonly actorName = activityActorName;
  protected readonly verb = activityVerb;
  protected readonly objectLabel = objectLabel;
  protected readonly time = activityTime;
  protected readonly statusLabel = statusLabel;
  protected readonly icon = (activity: WpActivity) => webUrl(activity.actor.icon);
  protected readonly collections = (activity: WpActivity) => collectionSummary(activity, this.view().actor);

  constructor() {
    effect(() => {
      const id = this.site.connectionId();
      untracked(() => this.editing.set(false));
    });
    effect(() => {
      const id = this.site.connectionId(), uuid = this.view().actor;
      untracked(() => void this.nameFilterActor(id, uuid));
    });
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
      const listing = await politely(() => invoke<ActivityPage>("ax_activities_list", {connectionId: id, ...activitiesRequest(view, fresh)}));
      if (generation !== this.generation) return;
      this.listing.set(listing);
      this.editing.set(listing.edit);
    } catch (error) {
      if (generation !== this.generation) return;
      this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  private async nameFilterActor(id: number | null, uuid: string): Promise<void> {
    if (!uuid || id === null || this.filterActor()?.uuid === uuid) return;
    try {
      const detail = await invoke<ActorDetail>("ax_actor_get", {connectionId: id, uuid});
      if (this.view().actor === uuid) this.filterActor.set({uuid, name: actorName(detail.actor)});
    } catch {
      // The filter still works by uuid; it shows the uuid instead of a name.
    }
  }

  protected pickActor(): void {
    const connectionId = this.site.connectionId();
    if (connectionId === null) return;
    const data: ActorPickerInput = {connectionId, origin: "local", selected: this.view().actor, title: "Show activities of"};
    this.dialogs.open<ActorPickerDialog, ActorPickerInput, ActorPick>(ActorPickerDialog, {data, width: "560px",
      autoFocus: "first-tabbable"})
      .afterClosed().subscribe(pick => {
        if (!pick) return;
        this.filterActor.set(pick.uuid ? pick : null);
        this.chooseActor(pick.uuid);
      });
  }

  private setQuery(params: Record<string, string | null>): void {
    void this.router.navigate(["/wordpress/activities"], {queryParams: {...this.currentQuery(), ...params}});
  }
  protected currentQuery(): Record<string, string> {
    const query: Record<string, string> = {};
    for (const key of this.query().keys) query[key] = this.query().get(key)!;
    return query;
  }
  protected changePage(event: PageEvent): void { this.setQuery(activitiesViewParams({page: event.pageIndex + 1})); }
  protected chooseActor(actor: string): void { this.setQuery(activitiesViewParams({actor, page: 1})); }
  protected chooseCollection(collection: ActivityCollectionKind): void { this.setQuery(activitiesViewParams({collection, page: 1})); }
  protected chooseOrigin(origin: ActivityOrigin): void { this.setQuery(activitiesViewParams({origin, page: 1})); }
  protected chooseStatus(status: string): void { this.setQuery(activitiesViewParams({status, page: 1})); }
  protected toggleType(type: string): void {
    const types = this.view().types;
    if (!types.includes(type) && types.length >= MAX_TYPES) return;
    this.setQuery(activitiesViewParams({types: types.includes(type) ? types.filter(item => item !== type) : [...types, type], page: 1}));
  }
  protected refresh(): void {
    this.editing.set(false);
    void this.load(this.site.connectionId(), this.view(), true);
  }
}
