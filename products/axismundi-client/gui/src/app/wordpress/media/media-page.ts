import { Component, DestroyRef, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe } from "@angular/common";
import { BreakpointObserver } from "@angular/cdk/layout";
import { Clipboard } from "@angular/cdk/clipboard";
import { map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { listen } from "@tauri-apps/api/event";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatChipListbox, MatChipOption } from "@angular/material/chips";
import { MatFormField, MatPrefix, MatSuffix } from "@angular/material/form-field";
import { MatInput } from "@angular/material/input";
import { MatCard } from "@angular/material/card";
import { MatIcon } from "@angular/material/icon";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { MatSnackBar } from "@angular/material/snack-bar";
import { MatTableModule } from "@angular/material/table";
import { MatToolbar } from "@angular/material/toolbar";
import { MatTooltip } from "@angular/material/tooltip";
import { ConnectionService } from "../../connection.service";
import { WordPressSite } from "../wordpress-site";
import { politely } from "../politely";
import { EXPANDED } from "../../shell/scaffold";
import { UploadQueueComponent } from "../../shell/upload-queue.component";
import { type QueueFile, type QueueItem, clearFinished, enqueue, settle } from "../../shell/upload-queue";
import { fileKind, formatBytes } from "../../files/files-model";
import { LIST_FIELDS, MEDIA_TYPES, type Me, type MediaItem, type MediaPage, type Upload, errorText, fileName, renditions,
  sourceUrl, thumbnailUrl, title, uploadAllowed, uploadOutcome } from "./media-model";

const VIEW_KEY = "axismundi.wordpress.media.view";
type View = "grid" | "list";
function readView(): View {
  try { return localStorage.getItem(VIEW_KEY) === "list" ? "list" : "grid"; } catch { return "grid"; }
}

/**
 * WordPress media library over wp/v2/media (docs/BRIEF-WP-REST-FIRST-SLICE.md). Laid out as the
 * WordPress apps lay out a site's media, not as a file browser: the site, then Media with search and
 * upload, the kinds as filter chips, a thumbnail grid first (a table as the list view), a page at a time
 * with the server's counts, and the selected item's details. Only the upload queue and file picking are
 * shared with JMAP Files.
 */
@Component({
  imports: [DatePipe, MatButton, MatButtonToggle, MatButtonToggleGroup, MatChipListbox, MatChipOption, MatFormField, MatIconButton,
    MatInput, MatPrefix, MatSuffix, MatCard, MatIcon, MatPaginator, MatProgressBar, MatSidenav, MatSidenavContainer, MatSidenavContent,
    MatTableModule, MatToolbar, MatTooltip, UploadQueueComponent],
  templateUrl: "./media-page.html",
  styleUrl: "./media-page.css",
})
export class WordpressMediaPage {
  private readonly connection = inject(ConnectionService);
  /** The WordPress shell's section drawer, opened from this header below the large size class. */
  protected readonly wpSite = inject(WordPressSite);
  private readonly snackBar = inject(MatSnackBar);
  private readonly clipboard = inject(Clipboard);
  protected readonly expanded = toSignal(inject(BreakpointObserver).observe(EXPANDED).pipe(map(state => state.matches)), {requireSync: true});
  protected readonly types = MEDIA_TYPES;
  /** Grid or list, remembered on this device; switching keeps the filter, the page and the selection. */
  protected readonly view = signal<View>(readView());
  protected setView(view: View): void {
    this.view.set(view);
    try { localStorage.setItem(VIEW_KEY, view); } catch { /* lasts for this window */ }
  }
  protected readonly columns = ["preview", "title", "type", "size", "date"];

  /** The connection whose WordPress this shows; a new one starts over. */
  private readonly connectionId = computed(() => {
    const connected = this.connection.connected();
    return connected?.wordpress ? connected.id : null;
  });
  /** The site's host; `connected().wordpress` is the signed-in user's name, not the site's. */
  protected readonly site = computed(() => {
    const server = this.connection.connected()?.server ?? "";
    try { return new URL(server).host; } catch { return server; }
  });

  // --- permission ---------------------------------------------------------------------------------
  protected readonly me = signal<Me | null>(null);
  /** Off only when WordPress said upload_files is false; not knowing leaves it to the upload's answer. */
  protected readonly canUpload = computed(() => this.connectionId() !== null && uploadAllowed(this.me()));

  // --- list ---------------------------------------------------------------------------------------
  protected readonly mediaType = signal("");
  /** Only what the signed-in user uploaded (author = the users/me id, already read for upload permission). */
  protected readonly mine = signal(false);
  protected readonly myId = computed(() => this.me()?.user?.id ?? null);
  /** The search sent to WordPress (`search`); the field's text becomes it on Enter or after a pause. */
  protected readonly search = signal("");
  protected readonly searchDraft = signal("");
  private searchTimer: ReturnType<typeof setTimeout> | undefined;
  protected readonly pageIndex = signal(0);
  protected readonly pageSize = signal(50);
  /** The page shown, tied to the connection it came from: another site's rows are never on screen. */
  protected readonly listing = signal<MediaPage | null>(null);
  protected readonly items = computed(() => this.listing()?.items ?? []);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  private generation = 0;

  // --- details ------------------------------------------------------------------------------------
  protected readonly detailsOpen = signal(false);
  protected readonly selectedId = signal<number | null>(null);
  /**
   * The selected row at once, then the attachment as wp_media_get returns it. A fetched copy is kept by
   * connection and id and only shown while both still match.
   */
  private readonly fetched = signal<ReadonlyMap<string, MediaItem>>(new Map());
  protected readonly detailError = signal("");
  protected readonly selected = computed(() => {
    const id = this.selectedId(), row = this.items().find(item => item.id === id) ?? null;
    return row ? this.fetched().get(`${this.connectionId()} ${row.id}`) ?? row : null;
  });
  /** Thumbnails that failed to load fall back to the kind icon. */
  protected readonly broken = signal<ReadonlySet<string>>(new Set());

  // --- uploads ------------------------------------------------------------------------------------
  protected readonly queue = signal<QueueItem[]>([]);
  /** Each queued file keeps the connection it was dropped on, so a retry after a switch goes to the same site. */
  private readonly queuedTo = new Map<string, number>();
  private keys = 0;
  private destroyed = false;

  protected readonly title = title;
  protected readonly fileName = fileName;
  protected readonly renditions = renditions;
  protected readonly sourceUrl = sourceUrl;
  protected readonly formatBytes = formatBytes;

  constructor() {
    effect(() => {
      const id = this.connectionId();
      untracked(() => {
        // Another site: nothing of the last one stays on screen while the new list loads.
        this.me.set(null);
        this.selectedId.set(null);
        this.pageIndex.set(0);
        this.search.set("");
        this.searchDraft.set("");
        this.listing.set(null);
        this.error.set("");
        this.fetched.set(new Map());
        this.detailError.set("");
        if (id === null) return;
        void invoke<Me>("wp_me", {connectionId: id}).then(me => { if (id === this.connectionId()) this.me.set(me); }, () => undefined);
      });
    });
    effect(() => {
      const id = this.connectionId(), page = this.pageIndex() + 1, perPage = this.pageSize(), mediaType = this.mediaType(),
        author = this.mine() ? this.myId() : null,
        search = this.search();
      untracked(() => void this.load(id, page, perPage, mediaType, search, author));
    });
    effect(() => {
      const id = this.selectedId(), open = this.detailsOpen(), connectionId = this.connectionId();
      if (!open || id === null || connectionId === null) return;
      untracked(() => void this.fetchDetail(connectionId, id));
    });
    const unlisten = listen<QueueFile[]>("compose-files-dropped", event => this.add(event.payload));
    inject(DestroyRef).onDestroy(() => { this.destroyed = true; clearTimeout(this.searchTimer); void unlisten.then(stop => stop()); this.release(this.queue().map(item => item.file.handle)); });
  }

  private async load(id: number | null, page: number, perPage: number, mediaType: string, search: string,
      author: number | null = null): Promise<void> {
    const generation = ++this.generation;
    if (id === null) return;
    this.loading.set(true);
    this.error.set("");
    try {
      const listing = await politely(() => invoke<MediaPage>("wp_media_list", {connectionId: id, page, perPage,
        query: {fields: LIST_FIELDS, ...(mediaType ? {mediaType} : {}), ...(search ? {search} : {}), ...(author ? {author} : {})}}));
      if (generation !== this.generation) return;
      this.listing.set(listing);
    } catch (error) {
      if (generation !== this.generation) return;
      // Past the last page (items removed meanwhile): go back to the first instead of showing an error.
      if ((error as {code?: string})?.code === "rest_post_invalid_page_number" && page > 1) { this.pageIndex.set(0); return; }
      this.listing.set(null);
      this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  /** Reads the attachment by id (wp_media_get) and shows it only if the same site and item are still selected. */
  private async fetchDetail(connectionId: number, id: number): Promise<void> {
    const key = `${connectionId} ${id}`;
    if (this.fetched().has(key)) return;
    this.detailError.set("");
    try {
      const item = await invoke<MediaItem>("wp_media_get", {connectionId, id});
      if (connectionId !== this.connectionId()) return;
      this.fetched.set(new Map(this.fetched()).set(key, item));
    } catch (error) {
      if (connectionId === this.connectionId() && id === this.selectedId()) this.detailError.set(errorText(error));
    }
  }

  protected refresh(): void {
    this.broken.set(new Set());
    this.fetched.set(new Map());
    void this.load(this.connectionId(), this.pageIndex() + 1, this.pageSize(), this.mediaType(), this.search(),
      this.mine() ? this.myId() : null);
  }
  protected page(event: PageEvent): void {
    this.pageSize.set(event.pageSize);
    this.pageIndex.set(event.pageIndex);
  }
  /** A new kind or search asks WordPress again from the first page. */
  protected setMine(on: boolean): void {
    if (on === this.mine()) return;
    this.selectedId.set(null);
    this.pageIndex.set(0);
    this.mine.set(on);
  }
  protected filter(value: string): void {
    if (value === this.mediaType()) return;
    this.selectedId.set(null);
    this.pageIndex.set(0);
    this.mediaType.set(value);
  }
  protected typeSearch(text: string): void {
    this.searchDraft.set(text);
    clearTimeout(this.searchTimer);
    this.searchTimer = setTimeout(() => this.applySearch(), 400);
  }
  protected applySearch(): void {
    clearTimeout(this.searchTimer);
    const text = this.searchDraft().trim();
    if (text === this.search()) return;
    this.selectedId.set(null);
    this.pageIndex.set(0);
    this.search.set(text);
  }
  protected clearSearch(): void { this.searchDraft.set(""); this.applySearch(); }
  protected select(item: MediaItem): void { this.selectedId.set(item.id); }
  protected details(item: MediaItem): void { this.selectedId.set(item.id); this.detailsOpen.set(true); }

  protected thumb(item: MediaItem, prefer?: readonly string[]): string | null {
    const url = thumbnailUrl(item, prefer);
    return url && !this.broken().has(url) ? url : null;
  }
  protected thumbFailed(url: string): void { this.broken.set(new Set(this.broken()).add(url)); }
  protected kindIcon(item: MediaItem): string {
    return fileKind({"@type": "File", id: String(item.id), parentId: null, name: fileName(item), mediaType: item.mime_type}).icon;
  }
  protected copy(url: string): void {
    this.snackBar.open(this.clipboard.copy(url) ? "Link copied" : "Could not copy the link", undefined, {duration: 2000});
  }

  // --- uploads ------------------------------------------------------------------------------------
  /**
   * The site is fixed when the picker opens: if the connection changes or the screen closes while it is
   * open, the picked files are released instead of going to another site.
   */
  protected async pick(): Promise<void> {
    const id = this.connectionId();
    if (id === null) return;
    const files = await invoke<QueueFile[]>("mail_attachment_pick");
    if (this.destroyed || id !== this.connectionId()) {
      this.release(files.map(file => file.handle));
      if (!this.destroyed && files.length) this.snackBar.open("The connection changed while choosing files. Nothing was uploaded.", "Dismiss", {duration: 6000});
      return;
    }
    this.add(files, id);
  }
  private add(files: QueueFile[], id = this.connectionId()): void {
    if (!files.length || id === null || id !== this.connectionId() || !this.canUpload()) { this.release(files.map(file => file.handle)); return; }
    const before = this.queue().length;
    this.queue.set(enqueue(this.queue(), files, () => `w${++this.keys}`));
    for (const item of this.queue().slice(before)) {
      this.queuedTo.set(item.key, id);
      void this.upload(item.key);
    }
  }
  private async upload(key: string): Promise<void> {
    const item = this.queue().find(entry => entry.key === key), connectionId = this.queuedTo.get(key);
    if (!item || connectionId === undefined) return;
    this.queue.set(settle(this.queue(), key, "uploading"));
    try {
      const outcome = uploadOutcome(await invoke<Upload>("wp_media_upload", {connectionId, handle: item.file.handle}));
      this.queue.set(settle(this.queue(), key, outcome.state, outcome.message));
      if (outcome.state === "done" || outcome.state === "unconfirmed") {
        this.release([item.file.handle]);
        // Newest first is WordPress's default order: the upload is on the first page.
        if (connectionId === this.connectionId()) { if (this.pageIndex() === 0) this.refresh(); else this.pageIndex.set(0); }
      }
    } catch (error) {
      // A local failure (the file moved, the connection went away) before anything was sent.
      this.queue.set(settle(this.queue(), key, "failed", errorText(error)));
    }
  }
  protected retry(key: string): void { void this.upload(key); }
  protected remove(key: string): void {
    const item = this.queue().find(entry => entry.key === key);
    if (item) this.release([item.file.handle]);
    this.queuedTo.delete(key);
    this.queue.set(this.queue().filter(entry => entry.key !== key));
  }
  protected clear(): void {
    this.queue.set(clearFinished(this.queue()));
    const kept = new Set(this.queue().map(item => item.key));
    for (const key of [...this.queuedTo.keys()]) if (!kept.has(key)) this.queuedTo.delete(key);
  }
  private release(handles: string[]): void {
    if (handles.length) void invoke("mail_attachment_release", {handles}).catch(() => undefined);
  }
}
