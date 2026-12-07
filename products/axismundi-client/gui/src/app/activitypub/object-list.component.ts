import { Component, ElementRef, computed, effect, input, linkedSignal, output, resource, viewChild } from "@angular/core";
import { collectionPager } from "./collection-pager";
import { CollectionMoreComponent } from "./collection-more.component";
import { MatButton } from "@angular/material/button";
import { MatProgressBar } from "@angular/material/progress-bar";
import { invoke } from "@tauri-apps/api/core";
import { type AuthorLabel, ObjectCardComponent } from "./object-card.component";
import { type CollectionRef, type IdentityResult, hostOf, totalLabel } from "./actor-list";
import { displayImages, readStatus } from "./collection-resource";
import { type ObjectResult, type ObjectRow, appendObjectRows, applyObjects, pendingObjectIds } from "./object-list";

export type ObjectListTarget = {connectionId: number; viewer: string; role: "liked" | "replies"; url: string};
/** A collection an Object card points at, to be read in place (a dialog), not navigated to. */
export type CollectionOpen = {role: "replies" | "likes" | "shares"; of: string; ref: CollectionRef};

/**
 * One Object collection (liked) as a feed column of cards. Members, order and cursor come from the server. A card is
 * a list row, not the Object: long bodies clamp, an omitted body says so, and Open reads the Object by id.
 *
 * Declared attachments load like the document view's default ("declared"): images the Object names in `attachment`
 * load, undeclared `<img>` in the body do not. Nothing is hidden behind a content warning: how `summary` and
 * `sensitive` (a Mastodon extension, not in the row projection) gate a card is decided later.
 */
@Component({
  selector: "app-object-list",
  imports: [CollectionMoreComponent, MatButton, MatProgressBar, ObjectCardComponent],
  templateUrl: "./object-list.component.html",
  styleUrl: "./object-list.component.css",
})
export class ObjectListComponent {
  readonly target = input.required<ObjectListTarget>();
  /** Read the Object by id (proxy single read), as its view or as Raw. */
  readonly openObject = output<{id: string; raw: boolean}>();
  readonly openActor = output<string>();
  /** A counter: read that collection (replies as cards, likes and shares as Actors). Never a Like action. */
  readonly openCollection = output<CollectionOpen>();

  private readonly sentinel = viewChild<ElementRef<HTMLElement>>("sentinel");
  protected readonly pager = collectionPager({target: this.target, sentinel: this.sentinel});
  private readonly resolved = linkedSignal({source: this.target, computation: (): ObjectResult[] => []});
  /**
   * Ids whose resolve call failed as a whole (IPC or network, not a per-Object status). They leave the pending queue so
   * the next batch still goes out, show as failed, and Retry puts them back.
   */
  private readonly failed = linkedSignal({source: this.target, computation: () => new Set<string>()});
  protected readonly batchError = linkedSignal({source: this.target, computation: (): unknown => null});
  protected readonly rows = computed((): ObjectRow[] => {
    const failed = this.failed();
    return applyObjects(appendObjectRows([], this.pager.members()), this.resolved()).map(row => row.state === "pending" && failed.has(row.id) ? {...row, state: "failed"} : row);
  });
  protected readonly totalLabel = computed(() => totalLabel(this.pager.total(), this.rows().length));

  private readonly objectBatch = computed(() => this.pager.pageLoading() ? [] : pendingObjectIds(this.rows()));
  private readonly objects = resource({
    params: () => {
      const ids = this.objectBatch();
      return ids.length ? {target: this.target(), ids} : undefined;
    },
    // A failed call settles as a value, so its ids can be set aside without the resource sitting in error.
    loader: async ({params}) => {
      try {
        return {params, results: await invoke<ObjectResult[]>("ap_resolve_objects", {
          connectionId: params.target.connectionId, viewer: params.target.viewer, ids: params.ids, locales: navigator.languages,
        }), error: null};
      } catch (error) {
        return {params, results: [] as ObjectResult[], error: error ?? "Request failed"};
      }
    },
  });

  /** Authors (attributedTo) by the same identity path as the Actor lists: the disk Actor cache first, then the proxy. */
  private readonly authorBatch = computed(() => {
    const known = new Set(this.authorResults().map(result => result.id));
    const ids = [...new Set(this.rows().flatMap(row => row.view?.attributedTo ?? []))].filter(id => !known.has(id));
    return this.objects.isLoading() || this.pager.pageLoading() ? [] : ids.slice(0, 20);
  });
  private readonly authorResults = linkedSignal({source: this.target, computation: (): IdentityResult[] => []});
  private readonly authorRequest = resource({
    params: () => {
      const ids = this.authorBatch();
      return ids.length ? {target: this.target(), ids} : undefined;
    },
    loader: async ({params}) => ({params, results: await invoke<IdentityResult[]>("ap_resolve_identities", {
      connectionId: params.target.connectionId, viewer: params.target.viewer, ids: params.ids, locales: navigator.languages,
    })}),
  });
  private readonly authors = computed(() => new Map(this.authorResults().map(result => [result.id, result])));
  protected readonly readStatus = readStatus;
  protected readonly authorLabel = (id: string): AuthorLabel => {
    const result = this.authors().get(id);
    const view = result?.state === "available" ? result.view : null;
    const host = hostOf(id);
    const name = view?.name || view?.preferredUsername || id;
    return {name, initial: (view?.name || view?.preferredUsername || host || "?").charAt(0).toUpperCase(),
      icon: displayImages(view?.mediaRefs ?? []).find(image => image.role === "icon")?.url ?? null,
      handle: view?.preferredUsername ? `@${view.preferredUsername}${host ? "@" + host : ""}` : host};
  };

  constructor() {
    effect(() => {
      if (!this.authorRequest.hasValue()) return;
      const {params, results} = this.authorRequest.value();
      if (params.target !== this.target()) return;
      this.authorResults.update(previous => [...previous, ...results]);
    });
    effect(() => {
      if (!this.objects.hasValue()) return;
      const {params, results, error} = this.objects.value();
      if (params.target !== this.target()) return;
      if (error) {
        this.batchError.set(error);
        this.failed.update(ids => new Set([...ids, ...params.ids]));
      } else {
        this.resolved.update(previous => [...previous, ...results]);
      }
    });
  }

  /** Failed Objects go back to pending and are requested again. */
  protected retryObjects(): void {
    this.batchError.set(null);
    this.failed.set(new Set());
  }
  protected visit(id: string): void {
    this.openActor.emit(id);
  }
}
