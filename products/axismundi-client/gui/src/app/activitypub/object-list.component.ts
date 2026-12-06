import { Component, DestroyRef, ElementRef, computed, effect, inject, input, linkedSignal, output, resource, signal, viewChild } from "@angular/core";
import { DatePipe } from "@angular/common";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { MatProgressBar } from "@angular/material/progress-bar";
import { invoke } from "@tauri-apps/api/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import { ApImageComponent } from "./ap-image.component";
import { ActivitypubBodyComponent } from "./activitypub-body.component";
import { type CollectionPage, type CollectionRef, type IdentityResult, type ItemView, hostOf, totalLabel } from "./actor-list";
import { displayImages, imageRequestAllowed, readStatus } from "./collection-resource";
import { type AttachmentView, CLAMP_AT, type ObjectResult, type ObjectRow, PUBLIC, type TagGroups, appendObjectRows, applyObjects,
  attachmentsOf, objectKind, pendingObjectIds, tagGroups, textMode } from "./object-list";

export type ObjectListTarget = {connectionId: number; viewer: string; role: "liked"; url: string};

/**
 * One Object collection (liked) as a feed column of cards. Members, order and cursor come from the server. A card is
 * a list row, not the Object: long bodies clamp, an omitted body says so, and Open reads the Object by id.
 *
 * Declared attachments load like the document view's default ("declared"): images the Object names in `attachment`
 * load, undeclared `<img>` in the body do not. `sensitive` (a Mastodon extension) is not in the row projection yet;
 * it will gate these when it is, and its absence is no reason to hold back the standard properties.
 */
@Component({
  selector: "app-object-list",
  imports: [MatButton, MatIconButton, MatIcon, MatMenu, MatMenuItem, MatMenuTrigger, MatProgressBar, ActivitypubBodyComponent,
    ApImageComponent, DatePipe],
  templateUrl: "./object-list.component.html",
  styleUrl: "./object-list.component.css",
})
export class ObjectListComponent {
  readonly target = input.required<ObjectListTarget>();
  /** Read the Object by id (proxy single read), as its view or as Raw. */
  readonly openObject = output<{id: string; raw: boolean}>();
  readonly openActor = output<string>();

  private readonly pageUrls = linkedSignal({source: this.target, computation: target => [target.url]});
  private readonly pages = linkedSignal({source: this.target, computation: (): CollectionPage[] => []});
  private readonly loadingIndex = computed(() => this.pages().length < this.pageUrls().length ? this.pages().length : null);
  private readonly pageRequest = resource({
    params: () => {
      const index = this.loadingIndex();
      return index === null ? undefined : {target: this.target(), index, url: this.pageUrls()[index]};
    },
    loader: async ({params}) => ({params, page: await invoke<CollectionPage>("ap_collection_page", {
      connectionId: params.target.connectionId, viewer: params.target.viewer, url: params.url, locales: navigator.languages,
    })}),
  });
  private readonly resolved = linkedSignal({source: this.target, computation: (): ObjectResult[] => []});
  /**
   * Ids whose resolve call failed as a whole (IPC or network, not a per-Object status). They leave the pending queue so
   * the next batch still goes out, show as failed, and Retry puts them back.
   */
  private readonly failed = linkedSignal({source: this.target, computation: () => new Set<string>()});
  protected readonly batchError = linkedSignal({source: this.target, computation: (): unknown => null});
  protected readonly rows = computed((): ObjectRow[] => {
    const failed = this.failed();
    return applyObjects(this.pages().reduce((rows, page) => appendObjectRows(rows, page.members), [] as ObjectRow[]),
      this.resolved()).map(row => row.state === "pending" && failed.has(row.id) ? {...row, state: "failed"} : row);
  });
  private readonly lastPage = computed(() => this.pages().at(-1));
  /** A collection root without members points at its first page. */
  protected readonly nextUrl = computed(() => {
    const page = this.lastPage();
    return page ? (page.members.length || !page.first ? page.next : page.first) : null;
  });
  protected readonly total = computed(() => this.pages().find(page => page.totalItems !== null)?.totalItems ?? null);
  protected readonly totalLabel = computed(() => totalLabel(this.total(), this.rows().length));
  protected readonly loading = computed(() => this.pageRequest.isLoading() || this.loadingIndex() !== null && !this.pageRequest.error());
  protected readonly pageError = computed(() => this.pageRequest.error());

  private readonly objectBatch = computed(() => this.pageRequest.isLoading() ? [] : pendingObjectIds(this.rows()));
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

  /** Rows the reader expanded (long body) or revealed (content warning), by id. */
  protected readonly expanded = linkedSignal({source: this.target, computation: () => new Set<string>()});
  protected readonly revealed = linkedSignal({source: this.target, computation: () => new Set<string>()});

  protected readonly objectKind = objectKind;
  protected readonly textMode = textMode;
  protected readonly readStatus = readStatus;
  protected readonly clampAt = CLAMP_AT;
  /** Per row, computed once per rows change: fresh arrays per check would re-render every body. */
  private readonly rowParts = computed(() => new Map(this.rows().map(row =>
    [row.id, {attachments: attachmentsOf(row.view), tags: tagGroups(row.view), long: !!row.view && this.textLength(row.view) > CLAMP_AT}] as const)));
  protected attachments(row: ObjectRow): readonly AttachmentView[] {
    return this.rowParts().get(row.id)?.attachments ?? [];
  }
  protected tags(row: ObjectRow): TagGroups {
    return this.rowParts().get(row.id)?.tags ?? {mentions: [], links: []};
  }
  /** Width / height as CSS aspect-ratio, so the placeholder already has the image's shape. */
  protected ratio(attachment: AttachmentView): string | null {
    return attachment.width && attachment.height ? `${attachment.width} / ${attachment.height}` : null;
  }
  protected readonly public = PUBLIC;
  /** Addressing fields that have values. `?? []` keeps a card drawable against an older backend. */
  protected addressingOf(view: ItemView): [string, string[]][] {
    return ([["To", view.to], ["Cc", view.cc], ["Audience", view.audience]] as [string, string[] | undefined][])
      .filter((field): field is [string, string[]] => !!field[1]?.length);
  }
  protected readonly hostOf = hostOf;

  /** Authors (attributedTo) by the same identity path as the Actor lists: proxy, cached for a minute. */
  private readonly authorBatch = computed(() => {
    const known = new Set(this.authorResults().map(result => result.id));
    const ids = [...new Set(this.rows().flatMap(row => row.view?.attributedTo ?? []))].filter(id => !known.has(id));
    return this.objects.isLoading() || this.pageRequest.isLoading() ? [] : ids.slice(0, 20);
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
  protected authorLabel(id: string): {name: string; handle: string | null; icon: string | null; initial: string} {
    const result = this.authors().get(id);
    const view = result?.state === "available" ? result.view : null;
    const host = hostOf(id);
    const name = view?.name || view?.preferredUsername || id;
    return {name, initial: (view?.name || view?.preferredUsername || host || "?").charAt(0).toUpperCase(),
      icon: displayImages(view?.mediaRefs ?? []).find(image => image.role === "icon")?.url ?? null,
      handle: view?.preferredUsername ? `@${view.preferredUsername}${host ? "@" + host : ""}` : host};
  }
  /** Clamp by the text a reader sees, not by markup: a few hashtag links must not make a short post "long". */
  private textLength(view: ItemView): number {
    const text = view.contentMediaType === "text/html"
      ? new DOMParser().parseFromString(view.content ?? "", "text/html").body.textContent ?? ""
      : view.content ?? "";
    return text.length;
  }
  protected isLong(row: ObjectRow): boolean {
    return this.rowParts().get(row.id)?.long ?? false;
  }

  protected readonly allowImage = (url: string, declared: boolean) => imageRequestAllowed(url, "declared", () => declared);

  private readonly sentinel = viewChild<ElementRef<HTMLElement>>("sentinel");
  private readonly autoNext = signal(false);

  constructor() {
    effect(() => {
      if (!this.pageRequest.hasValue()) return;
      const {params, page} = this.pageRequest.value();
      if (params.target !== this.target() || params.index !== this.pages().length) return;
      this.pages.update(pages => [...pages, page]);
      const next = page.members.length || !page.first ? null : page.first;
      if (next) this.pageUrls.update(urls => urls.length === params.index + 1 ? [...urls, next] : urls);
    });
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
    const observer = new IntersectionObserver(entries => this.autoNext.set(entries.some(entry => entry.isIntersecting)));
    effect(() => {
      this.pages().length;
      observer.disconnect();
      this.autoNext.set(false);
      const element = this.sentinel()?.nativeElement;
      if (element) observer.observe(element);
    });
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
  /** Failed Objects go back to pending and are requested again. */
  protected retryObjects(): void {
    this.batchError.set(null);
    this.failed.set(new Set());
  }
  protected toggle(set: typeof this.expanded, id: string): void {
    set.update(ids => {
      const next = new Set(ids);
      if (!next.delete(id)) next.add(id);
      return next;
    });
  }
  protected open(id: string, raw = false): void {
    this.openObject.emit({id, raw});
  }
  /** replies · likes · shares, in that order, for the ones the Object names. */
  protected counters(view: ItemView | null): {label: string; icon: string; ref: CollectionRef}[] {
    const entries: [string, string, CollectionRef | null | undefined][] =
      [["Replies", "chat_bubble", view?.replies], ["Likes", "favorite", view?.likes], ["Shares", "repeat", view?.shares]];
    return entries.flatMap(([label, icon, ref]) => ref ? [{label, icon, ref}] : []);
  }
  /** The date a card shows: deleted, else updated, else published. */
  protected cardDate(row: ObjectRow): {value: string; label: string} | null {
    if (row.deleted) return {value: row.deleted, label: "Deleted"};
    if (row.view?.updated) return {value: row.view.updated, label: "Updated"};
    return row.view?.published ? {value: row.view.published, label: "Published"} : null;
  }
  protected visit(id: string): void {
    this.openActor.emit(id);
  }
  /** Hashtag and other web links open in the system browser, as body links do. */
  protected external(href: string | null): void {
    const url = href ? URL.parse(href) : null;
    if (url && (url.protocol === "https:" || url.protocol === "http:")) void openUrl(url.href).catch(() => {});
  }
}
