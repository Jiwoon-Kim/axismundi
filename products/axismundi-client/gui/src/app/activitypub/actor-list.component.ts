import { Component, DestroyRef, ElementRef, computed, effect, inject, input, linkedSignal, resource, signal, viewChild } from "@angular/core";
import { MatButton } from "@angular/material/button";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatProgressBar } from "@angular/material/progress-bar";
import { ApImageComponent } from "./ap-image.component";
import { invoke } from "@tauri-apps/api/core";
import { type CollectionResource, displayImages, readStatus } from "./collection-resource";
import { ACTOR_PROFILES, type ActorRow, type CollectionPage, type IdentityResult, type Presentation, actorKind, appendRows, applyIdentities, disambiguators, handle, pendingIds, totalLabel } from "./actor-list";

function rowImages(row: ActorRow): {icon: string | null; banner: string | null} {
  const images = displayImages(row.view?.mediaRefs ?? []);
  return {
    icon: images.find(image => image.role === "icon")?.url ?? null,
    banner: images.find(image => image.role === "image")?.url ?? null,
  };
}

export type ActorListTarget = {connectionId: number; viewer: string; role: "following" | "followers"; url: string};

/**
 * M3 list-detail over one Actor collection. Members, order and cursor come from the server;
 * the presentation only changes which item properties are requested.
 */
@Component({
  selector: "app-actor-list",
  imports: [MatButton, MatButtonToggle, MatButtonToggleGroup, MatProgressBar, ApImageComponent],
  templateUrl: "./actor-list.component.html",
  styleUrl: "./actor-list.component.css",
  host: {"[class.has-detail]": "selected() !== null"},
})
export class ActorListComponent {
  readonly target = input.required<ActorListTarget>();

  /** Navigation state kept in one object so tabs and splits can hold several later. */
  protected readonly state = linkedSignal({
    source: this.target,
    computation: () => ({presentation: "list" as Presentation, selected: null as string | null, raw: false}),
  });
  protected readonly presentation = computed(() => this.state().presentation);
  protected readonly selected = computed(() => this.state().selected);

  /** Page URLs as the server gave them; a presentation change reloads the same URLs. */
  private readonly pageUrls = linkedSignal({source: this.target, computation: target => [target.url]});
  private readonly pages = linkedSignal({source: () => [this.target(), this.presentation()],
    computation: (): CollectionPage[] => []});
  private readonly loadingIndex = computed(() => this.pages().length < this.pageUrls().length ? this.pages().length : null);
  private readonly pageRequest = resource({
    params: () => {
      const index = this.loadingIndex();
      const target = this.target();
      return index === null ? undefined : {target, index, url: this.pageUrls()[index], presentation: this.presentation()};
    },
    loader: async ({params}) => ({params, page: await invoke<CollectionPage>("ap_collection_page", {
      connectionId: params.target.connectionId, viewer: params.target.viewer, url: params.url,
      itemProperties: ACTOR_PROFILES[params.presentation], locales: navigator.languages,
    })}),
  });
  /** R2 results for this target; they survive a presentation change (Rust caches them too). */
  private readonly resolved = linkedSignal({source: this.target, computation: (): IdentityResult[] => []});
  protected readonly rows = computed((): ActorRow[] => applyIdentities(
    this.pages().reduce((rows, page) => appendRows(rows, page.members), [] as ActorRow[]), this.resolved()));
  protected readonly lastPage = computed(() => this.pages().at(-1));
  /** A collection root without members points at its first page. */
  protected readonly nextUrl = computed(() => {
    const page = this.lastPage();
    return page ? (page.members.length || !page.first ? page.next : page.first) : null;
  });
  protected readonly total = computed(() => this.pages().find(page => page.totalItems !== null)?.totalItems ?? null);
  protected readonly totalLabel = computed(() => totalLabel(this.total(), this.rows().length));
  protected readonly loading = computed(() => this.pageRequest.isLoading() || this.loadingIndex() !== null && !this.pageRequest.error());
  protected readonly pageError = computed(() => this.pageRequest.error());
  protected readonly labels = computed(() => disambiguators(this.rows()));

  private readonly identityBatch = computed(() => this.pageRequest.isLoading() ? [] : pendingIds(this.rows()));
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

  protected readonly detail = resource({
    params: () => {
      const id = this.selected();
      const target = this.target();
      return id ? {connectionId: target.connectionId, actorId: target.viewer, objectId: id} : undefined;
    },
    loader: async ({params}) => ({id: params.objectId, result: await invoke<CollectionResource>("collection_resource", {...params, locales: navigator.languages})}),
  });
  protected readonly detailView = computed(() => {
    const value = this.detail.hasValue() ? this.detail.value() : undefined;
    return value?.id === this.selected() ? value?.result : undefined;
  });
  protected readonly selectedRow = computed(() => this.rows().find(row => row.id === this.selected()) ?? null);

  /** Remote images wait for consent; the toggle covers the whole list. */
  protected readonly showImages = linkedSignal({source: this.target, computation: () => false});
  protected readonly imageAllowed = (url: string | null): url is string =>
    !!url && (this.showImages() || URL.parse(url)?.origin === URL.parse(this.target().viewer)?.origin);
  protected readonly hiddenImages = computed(() => !this.showImages() && this.rows().some(row => {
    const {icon, banner} = rowImages(row);
    return [icon, banner].some(url => url && !this.imageAllowed(url));
  }));
  protected readonly handle = handle;
  protected readonly actorKind = actorKind;
  protected readonly rowImages = rowImages;
  protected readonly readStatus = readStatus;

  private readonly sentinel = viewChild<ElementRef<HTMLElement>>("sentinel");
  private readonly autoNext = signal(false);

  constructor() {
    // Each completed page joins the accumulated list; a stale response is dropped.
    effect(() => {
      if (!this.pageRequest.hasValue()) return;
      const {params, page} = this.pageRequest.value();
      if (params.target !== this.target() || params.presentation !== this.presentation()
        || params.index !== this.pages().length) return;
      this.pages.update(pages => [...pages, page]);
      const next = page.members.length || !page.first ? null : page.first;
      if (next) this.pageUrls.update(urls => urls.length === params.index + 1 ? [...urls, next] : urls);
    });
    effect(() => {
      if (!this.identities.hasValue()) return;
      const {params, results} = this.identities.value();
      if (params.target !== this.target()) return;
      this.resolved.update(previous => [...previous, ...results]);
    });
    const observer = new IntersectionObserver(entries => this.autoNext.set(entries.some(entry => entry.isIntersecting)));
    // Re-observe after every page: the first callback reports the sentinel in the new layout, so a
    // visibility reading from before the rows were drawn never loads one more page.
    effect(() => {
      this.pages().length;
      observer.disconnect();
      this.autoNext.set(false);
      const element = this.sentinel()?.nativeElement;
      if (element) observer.observe(element);
    });
    // Infinite scroll and the button open the same `next`.
    effect(() => { if (this.autoNext() && !this.loading()) this.next(); });
    inject(DestroyRef).onDestroy(() => observer.disconnect());
  }

  protected next(): void {
    const url = this.nextUrl();
    if (!url || this.loading()) return;
    this.pageUrls.update(urls => urls.includes(url) ? urls : [...urls, url]);
  }
  protected retry(): void {
    this.pageRequest.reload();
  }
  protected setPresentation(presentation: Presentation): void {
    this.state.update(state => ({...state, presentation}));
  }
  protected select(id: string): void {
    this.state.update(state => ({...state, selected: id, raw: false}));
  }
  protected toggleRaw(): void {
    this.state.update(state => ({...state, raw: !state.raw}));
  }
  protected back(): void {
    this.state.update(state => ({...state, selected: null}));
  }
}
