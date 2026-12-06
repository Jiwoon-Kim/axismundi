import { Component, ElementRef, computed, effect, input, linkedSignal, output, resource, viewChild } from "@angular/core";
import { collectionPager } from "./collection-pager";
import { CollectionMoreComponent } from "./collection-more.component";
import { MatButton } from "@angular/material/button";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatProgressBar } from "@angular/material/progress-bar";
import { ApImageComponent } from "./ap-image.component";
import { invoke } from "@tauri-apps/api/core";
import { displayImages, readStatus } from "./collection-resource";
import { ACTOR_PROFILES, type ActorRow, type IdentityResult, type Presentation, activityActorRows, actorKind, appendRows, applyIdentities,
  disambiguators, handle, pendingActivityIds, pendingActorIds, pendingIds, totalLabel } from "./actor-list";
import type { ObjectResult } from "./object-list";

function rowImages(row: ActorRow): {icon: string | null; banner: string | null} {
  const images = displayImages(row.view?.mediaRefs ?? []);
  return {
    icon: images.find(image => image.role === "icon")?.url ?? null,
    banner: images.find(image => image.role === "image")?.url ?? null,
  };
}

export type ActorListTarget = {connectionId: number; viewer: string; role: "following" | "followers" | "likes" | "shares"; url: string};

/** Collections whose members are Activities shown by their actor. */
const ACTIVITY_ROLES = new Set<ActorListTarget["role"]>(["likes", "shares"]);

/**
 * Actors as a list or grid: an Actor collection (following, followers), or an Activity collection (an Object's likes,
 * shares) shown by each Activity's actor, one row per Activity. Members, order and cursor come from the server; the
 * presentation only changes which item properties an Actor collection requests. Choosing a row means "show me that
 * Actor": the page visits its profile (openActor), it is not a contact card beside the list.
 */
@Component({
  selector: "app-actor-list",
  imports: [CollectionMoreComponent, MatButton, MatButtonToggle, MatButtonToggleGroup, MatProgressBar, ApImageComponent],
  templateUrl: "./actor-list.component.html",
  styleUrl: "./actor-list.component.css",
})
export class ActorListComponent {
  readonly target = input.required<ActorListTarget>();
  readonly openActor = output<string>();

  /** Navigation state kept in one object so tabs and splits can hold several later. */
  protected readonly state = linkedSignal({
    source: this.target,
    computation: () => ({presentation: "list" as Presentation}),
  });
  protected readonly presentation = computed(() => this.state().presentation);

  private readonly sentinel = viewChild<ElementRef<HTMLElement>>("sentinel");
  /** Page URLs as the server gave them; a presentation change reloads the same URLs. */
  protected readonly activityRows = computed(() => ACTIVITY_ROLES.has(this.target().role));
  protected readonly pager = collectionPager({target: this.target, sentinel: this.sentinel,
    // Profiles name Actor properties; an Activity collection's members are Activities, so it asks for none.
    itemProperties: () => this.activityRows() ? undefined : ACTOR_PROFILES[this.presentation()]});
  /** R2 results for this target; they survive a presentation change (Rust caches them too). */
  private readonly resolved = linkedSignal({source: this.target, computation: (): IdentityResult[] => []});
  /** Referenced Activities read by id (an Activity collection only). */
  private readonly activities = linkedSignal({source: this.target, computation: (): ObjectResult[] => []});
  private readonly activityMap = computed(() => new Map(this.activities().map(result => [result.id, result])));
  protected readonly rows = computed((): ActorRow[] => this.activityRows()
    ? activityActorRows(this.pager.members(), this.activityMap(), new Map(this.resolved().map(result => [result.id, result])))
    : applyIdentities(appendRows([], this.pager.members()), this.resolved()));
  protected readonly totalLabel = computed(() => totalLabel(this.pager.total(), this.rows().length));
  protected readonly labels = computed(() => disambiguators(this.rows()));

  private readonly activityBatch = computed(() => !this.activityRows() || this.pager.pageLoading() ? []
    : pendingActivityIds(this.pager.members(), this.activityMap()));
  private readonly activityRequest = resource({
    params: () => {
      const ids = this.activityBatch();
      return ids.length ? {target: this.target(), ids} : undefined;
    },
    // A failed call marks its ids unavailable instead of leaving rows loading.
    loader: async ({params}) => ({params, results: await invoke<ObjectResult[]>("ap_resolve_objects", {
      connectionId: params.target.connectionId, viewer: params.target.viewer, ids: params.ids, locales: navigator.languages,
    }).catch((): ObjectResult[] => params.ids.map(id => ({state: "unavailable", id, status: null})))}),
  });
  private readonly identityBatch = computed(() => this.pager.pageLoading() || this.activityRequest.isLoading() ? []
    : this.activityRows() ? pendingActorIds(this.rows()) : pendingIds(this.rows()));
  private readonly identities = resource({
    params: () => {
      const ids = this.identityBatch();
      return ids.length ? {target: this.target(), ids} : undefined;
    },
    loader: async ({params}) => ({params, results: await invoke<IdentityResult[]>("ap_resolve_identities", {
      connectionId: params.target.connectionId, viewer: params.target.viewer, ids: params.ids, locales: navigator.languages,
    })}),
  });
  protected readonly identityError = computed(() => this.identities.error());

  protected readonly handle = handle;
  protected readonly actorKind = actorKind;
  protected readonly rowImages = rowImages;
  protected readonly readStatus = readStatus;

  constructor() {
    effect(() => {
      if (!this.activityRequest.hasValue()) return;
      const {params, results} = this.activityRequest.value();
      if (params.target !== this.target()) return;
      this.activities.update(previous => [...previous, ...results]);
    });
    effect(() => {
      if (!this.identities.hasValue()) return;
      const {params, results} = this.identities.value();
      if (params.target !== this.target()) return;
      this.resolved.update(previous => [...previous, ...results]);
    });
  }

  protected setPresentation(presentation: Presentation): void {
    this.state.update(state => ({...state, presentation}));
  }
  protected select(id: string): void {
    this.openActor.emit(id);
  }
}
