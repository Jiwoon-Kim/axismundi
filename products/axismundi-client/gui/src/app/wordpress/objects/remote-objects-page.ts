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
import { MatTooltip } from "@angular/material/tooltip";
import { errorText } from "../media/media-model";
import { politely } from "../politely";
import { WordPressSite } from "../wordpress-site";
import { objectActorName, objectIcon, objectStatusLabel, objectTitle } from "./local-objects-model";
import { CACHE_STATES, MAX_REMOTE_TYPES, REMOTE_OBJECT_TYPES, type CacheState, type RemoteObjectPage, type WpRemoteObject, cacheState,
  cacheStateLabel, readRemoteObjectsView, remoteObjectsRequest, remoteObjectsViewParams, sameRemoteObjectsView } from "./remote-objects-model";

/**
 * Remote Objects, WordPress route (docs/BRIEF-WP-OBJECTS.md §5): the remote object cache as server operations data,
 * for manage_options only. These ids are other servers'; a row is what this site keeps to answer fetch, import and
 * proxyUrl reads, with its refresh record. Collections are relayed, never stored, so they are not here. Read-only.
 */
@Component({
  imports: [DatePipe, RouterLink, RouterOutlet, MatButton, MatIconButton, MatIcon, MatPaginator, MatProgressBar, MatTooltip],
  templateUrl: "./remote-objects-page.html",
  styleUrls: ["../posts/posts-page.css", "../actors/actors-page.css", "../activities/activities-page.css", "./objects-page.css"],
})
export class RemoteObjectsPage {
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
  protected readonly view = computed(() => readRemoteObjectsView(key => this.query().get(key)), {equal: sameRemoteObjectsView});

  protected readonly listing = signal<RemoteObjectPage | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  /** The moment the listing was read: cache states are judged against it, as the server judged its filter. */
  private readonly readAt = signal(new Date());
  private generation = 0;

  protected readonly types = REMOTE_OBJECT_TYPES;
  protected readonly typeFull = computed(() => this.view().types.length >= MAX_REMOTE_TYPES);
  protected readonly stateOptions: {value: CacheState | ""; label: string}[] = [{value: "", label: "Any state"},
    ...CACHE_STATES.map(value => ({value, label: cacheStateLabel(value)}))];
  protected readonly title = objectTitle;
  protected readonly icon = (item: WpRemoteObject) => objectIcon({type: item.type, media: item.media, status: item.status});
  protected readonly actorName = objectActorName;
  protected readonly statusLabel = objectStatusLabel;
  protected readonly state = (item: WpRemoteObject) => cacheState(item.cache, this.readAt());
  protected readonly stateLabel = cacheStateLabel;
  protected readonly filtered = computed(() => {
    const view = this.view();
    return !!(view.search || view.host || view.attributedTo || view.types.length || view.state);
  });

  constructor() {
    effect(() => {
      const id = this.site.connectionId(), view = this.view();
      untracked(() => void this.load(id, view));
    });
  }

  private async load(id: number | null, view = this.view()): Promise<void> {
    const generation = ++this.generation;
    this.listing.set(null);
    this.error.set("");
    if (id === null) { this.loading.set(false); return; }
    this.loading.set(true);
    try {
      const listing = await politely(() => invoke<RemoteObjectPage>("ax_remote_objects_list", {connectionId: id, ...remoteObjectsRequest(view)}));
      if (generation !== this.generation) return;
      this.readAt.set(new Date());
      this.listing.set(listing);
    } catch (error) {
      if (generation !== this.generation) return;
      this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  private setQuery(params: Record<string, string | null>): void {
    void this.router.navigate(["/wordpress/remote-objects"], {queryParams: {...this.currentQuery(), ...params}});
  }
  protected currentQuery(): Record<string, string> {
    const query: Record<string, string> = {};
    for (const key of this.query().keys) query[key] = this.query().get(key)!;
    return query;
  }
  protected submitSearch(event: Event, value: string): void {
    event.preventDefault();
    this.setQuery(remoteObjectsViewParams({search: value, page: 1}));
  }
  protected chooseHost(host: string): void { this.setQuery(remoteObjectsViewParams({host, page: 1})); }
  protected chooseActor(attributedTo: string): void { this.setQuery(remoteObjectsViewParams({attributedTo, page: 1})); }
  protected changePage(event: PageEvent): void { this.setQuery(remoteObjectsViewParams({page: event.pageIndex + 1})); }
  protected chooseState(state: CacheState | ""): void { this.setQuery(remoteObjectsViewParams({state, page: 1})); }
  protected toggleType(type: string): void {
    const types = this.view().types;
    if (!types.includes(type) && types.length >= MAX_REMOTE_TYPES) return;
    this.setQuery(remoteObjectsViewParams({types: types.includes(type) ? types.filter(item => item !== type) : [...types, type], page: 1}));
  }
  protected clearFilters(): void {
    this.setQuery({search: null, host: null, attributedTo: null, type: null, state: null, page: null});
  }
  protected refresh(): void { void this.load(this.site.connectionId(), this.view()); }
}
