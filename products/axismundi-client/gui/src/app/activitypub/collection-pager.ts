import { DestroyRef, type ElementRef, type Signal, computed, effect, inject, linkedSignal, resource, signal } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import type { CollectionPage } from "./actor-list";

export type PagerTarget = {connectionId: number; viewer: string; url: string};

/** A read document as a Raw menu offers it: by its own id and kind, in read order. */
export type ReadDocument = {id: string; kind: CollectionPage["kind"]};

/**
 * The paging every collection view shares: the pages the server gave, in order, followed by `first` (from a root
 * without members) and `next`, one page at a time, by button or when the sentinel scrolls into view. Rows are the
 * caller's: this only holds pages, so Actor rows, Object cards and Activity rows all page the same way inside one
 * container. Call from an injection context (a component field initializer).
 */
export function collectionPager(options: {
  target: Signal<PagerTarget>;
  /** The profile's item properties; a change reloads the same page URLs. */
  itemProperties?: () => readonly string[] | undefined;
  sentinel: Signal<ElementRef<HTMLElement> | undefined>;
  /** A response already read for this target (the document that was opened): paging starts from it, not a re-read. */
  initial?: (target: PagerTarget) => CollectionPage | null | undefined;
}) {
  const {target, sentinel} = options;
  const properties = computed(() => options.itemProperties?.() ?? null, {equal: (a, b) => a?.join() === b?.join()});
  const seed = (current: PagerTarget) => options.initial?.(current) ?? null;
  /** A seed without members points at its first page, as a read root would. */
  const pageUrls = linkedSignal({source: target, computation: current => {
    const first = seed(current);
    return first && !first.members.length && first.first ? [current.url, first.first] : [current.url];
  }});
  const pages = linkedSignal({source: () => [target(), properties()] as const,
    computation: ([current]): CollectionPage[] => { const first = seed(current); return first ? [first] : []; }});
  const loadingIndex = computed(() => pages().length < pageUrls().length ? pages().length : null);
  const request = resource({
    params: () => {
      const index = loadingIndex();
      return index === null ? undefined : {target: target(), index, url: pageUrls()[index], properties: properties()};
    },
    loader: async ({params}) => ({params, page: await invoke<CollectionPage>("ap_collection_page", {
      connectionId: params.target.connectionId, viewer: params.target.viewer, url: params.url,
      ...(params.properties ? {itemProperties: params.properties} : {}), locales: navigator.languages,
    })}),
  });
  const lastPage = computed(() => pages().at(-1));
  /** A collection root without members points at its first page. */
  const nextUrl = computed(() => {
    const page = lastPage();
    return page ? (page.members.length || !page.first ? page.next : page.first) : null;
  });
  /**
   * Pages before the one that was opened, earliest first, reached by following the server's `prev` (a page opened on
   * its own may sit anywhere in the collection). Only the IRI the server gave is followed; no page number is guessed.
   */
  const before = linkedSignal({source: () => [target(), properties()] as const, computation: (): CollectionPage[] => []});
  const wantedPrev = linkedSignal({source: target, computation: (): string | null => null});
  const prevRequest = resource({
    params: () => {
      const url = wantedPrev();
      return url ? {target: target(), url, properties: properties()} : undefined;
    },
    loader: async ({params}) => ({params, page: await invoke<CollectionPage>("ap_collection_page", {
      connectionId: params.target.connectionId, viewer: params.target.viewer, url: params.url,
      ...(params.properties ? {itemProperties: params.properties} : {}), locales: navigator.languages,
    })}),
  });
  const prevUrl = computed(() => {
    const earliest = before()[0] ?? pages()[0];
    return earliest?.kind === "page" ? earliest.prev : null;
  });
  const prevLoading = computed(() => prevRequest.isLoading());
  const prevError = computed(() => prevRequest.error());
  const total = computed(() => [...before(), ...pages()].find(page => page.totalItems !== null)?.totalItems ?? null);
  const loading = computed(() => request.isLoading() || loadingIndex() !== null && !request.error());
  const pageError = computed(() => request.error());
  const members = computed(() => [...before(), ...pages()].flatMap(page => page.members));
  /**
   * The server states a count and lists no one: no member, no page to follow. Mastodon's likes and shares are always
   * like this. Not empty (the count may be large) and not an error.
   */
  const countOnly = computed(() => !loading() && !pageError() && !nextUrl() && members().length === 0
    && (total() ?? 0) > 0);

  const next = (): void => {
    const url = nextUrl();
    if (!url || loading()) return;
    pageUrls.update(urls => urls.includes(url) ? urls : [...urls, url]);
  };
  const previous = (): void => {
    const url = prevUrl();
    if (url && !prevLoading()) wantedPrev.set(url);
  };
  const autoNext = signal(false);

  effect(() => {
    if (!prevRequest.hasValue()) return;
    const {params, page} = prevRequest.value();
    if (params.target !== target() || params.properties !== properties() || params.url !== wantedPrev()) return;
    before.update(list => [page, ...list]);
    wantedPrev.set(null);
  });

  // Each completed page joins the list; a stale response is dropped.
  effect(() => {
    if (!request.hasValue()) return;
    const {params, page} = request.value();
    if (params.target !== target() || params.properties !== properties() || params.index !== pages().length) return;
    pages.update(list => [...list, page]);
    const first = page.members.length || !page.first ? null : page.first;
    if (first) pageUrls.update(urls => urls.length === params.index + 1 ? [...urls, first] : urls);
  });
  const observer = new IntersectionObserver(entries => autoNext.set(entries.some(entry => entry.isIntersecting)));
  // Re-observe after every page, so a reading from before the rows were drawn never loads one more page.
  effect(() => {
    pages().length;
    observer.disconnect();
    autoNext.set(false);
    const element = sentinel()?.nativeElement;
    if (element) observer.observe(element);
  });
  // Infinite scroll and the button open the same `next`.
  effect(() => { if (autoNext() && !loading()) next(); });
  inject(DestroyRef).onDestroy(() => observer.disconnect());

  return {
    pages: pages.asReadonly(), members,
    /**
     * What was read so far, in read order, by each response's own `id` and kind: a Raw menu reads that, one document
     * each. Not the request URL, which may carry this client's `itemProperties` projection query.
     */
    readDocuments: computed((): ReadDocument[] => [
      ...pages().map((page, index) => ({id: page.id ?? pageUrls()[index], kind: page.kind})),
      // Earlier pages were read after the opened one, the nearest first.
      ...before().filter(page => page.id).reverse().map(page => ({id: page.id!, kind: page.kind})),
    ]),
    nextUrl, total, loading, pageError, countOnly, prevUrl, prevLoading, prevError, previous,
    /** True while a page request is in flight: row resolution waits so it batches across the page. */
    pageLoading: computed(() => request.isLoading()),
    next, retry: () => request.reload(),
  };
}

export type CollectionPager = ReturnType<typeof collectionPager>;
