import { Component, DestroyRef, TemplateRef, computed, effect, inject, signal, untracked, viewChild } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe, DecimalPipe } from "@angular/common";
import { ActivatedRoute, Router, RouterLink } from "@angular/router";
import { BreakpointObserver } from "@angular/cdk/layout";
import { map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { listen } from "@tauri-apps/api/event";
import { MatButton, MatFabButton, MatIconButton } from "@angular/material/button";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatCard } from "@angular/material/card";
import { MatCheckbox } from "@angular/material/checkbox";
import { MatChip } from "@angular/material/chips";
import { MatDialog, MatDialogActions, MatDialogClose, MatDialogContent, MatDialogRef, MatDialogTitle } from "@angular/material/dialog";
import { MatFormField, MatLabel } from "@angular/material/form-field";
import { MatIcon } from "@angular/material/icon";
import { MatInput } from "@angular/material/input";
import { MatMenu, MatMenuContent, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { MatSnackBar } from "@angular/material/snack-bar";
import { MatTableModule } from "@angular/material/table";
import { MatTree, MatTreeNode, MatTreeNodeDef, MatTreeNodeToggle } from "@angular/material/tree";
import { MatToolbar } from "@angular/material/toolbar";
import { MatTooltip } from "@angular/material/tooltip";
import { ConnectionService } from "../connection.service";
import { FilesGridComponent } from "./files-grid";
import { ThumbnailQueue } from "./thumbnail-queue";
import { EXPANDED } from "../shell/scaffold";
import { UploadQueueComponent } from "../shell/upload-queue.component";
import { type QueueFile, type QueueItem, clearFinished, enqueue, settle } from "../shell/upload-queue";
import { FILENODE, FILENODE_REVISION, type FileNode, type FolderNode, type Listing, type Quotas, type UploadResult, ROOT, accessLabel, batchReport, endsFolder, folderTrail, moveBlocked, folderSort, fileKind, folderTree, formatBytes, type Usage, usageError, usageSummary, type Preview, mayPreview, previewNote, holdsAllFolders,
  isFolder, kindLabel, quotaLines, saveUploaded, setFailure, uploadError, uploadOutcome, type UploadedFile, copyBlocked, type CopyResult, folderBranch, shareKind, type ShareKind, sharedTrail } from "./files-model";

const PAGE = 200;
/** Thumbnail requests in flight at once; the rest wait, and leave the queue when their tile leaves the view. */
const THUMBNAILS_IN_FLIGHT = 4;
const VIEW_KEY = "axismundi.files.view";
type View = "list" | "grid";
function readView(): View {
  try { return localStorage.getItem(VIEW_KEY) === "grid" ? "grid" : "list"; } catch { return "list"; }
}
/** The most pages the tree reads from one folder before it stops and says so. */
const PAGES = 20;

type Scope = {connectionId: number; accountId: string; readOnly: boolean};
/**
 * One row of the navigation tree (BRIEF-FILES-GUI-COVERAGE.md §4b): an Account's root ("account"), the
 * fixed "Shared with me" row ("shared"), a folder, or a "more" row. Every row carries the Account it
 * belongs to, so several Accounts' trees can be open at once.
 */
type NavNode = Omit<FolderNode, "children"> & {kind: "account" | "shared" | "folder" | "more"; accountId: string;
  children: NavNode[] | null; label?: string; owner?: string; own?: boolean};
const SHARED = "shared";
/** The folder ids from an Account's root (or a shared folder) down to `id`, both ends included; null when not shown. */
function navTrail(roots: readonly NavNode[], accountId: string, id: string): string[] | null {
  const find = (node: NavNode): string[] | null => {
    if (node.kind === "more") return null;
    if (node.kind !== "shared" && node.accountId === accountId && node.id === id) return [node.id];
    for (const child of node.children ?? []) {
      const trail = find(child);
      if (trail) return node.kind === "shared" ? trail : [node.id, ...trail];
    }
    return null;
  };
  for (const root of roots) { const trail = find(root); if (trail) return trail; }
  return null;
}
type UsageState = {summary: ReturnType<typeof usageSummary>} | {error: string} | "loading";
const sameScope = (a: Scope | null, b: Scope | null) => a?.connectionId === b?.connectionId && a?.accountId === b?.accountId;

/**
 * Files over JMAP FileNode (docs/BRIEF-FILES-FIRST-SLICE.md). Experimental: the protocol is an
 * Internet-Draft, so the title says so; the screen shows what the server advertises and nothing more.
 * The open folder lives in the URL (`?folder=`); uploads go through the shared upload queue.
 */
@Component({
  imports: [DatePipe, DecimalPipe, RouterLink, FilesGridComponent, MatButtonToggle, MatButtonToggleGroup, MatCheckbox, MatMenuContent, MatButton, MatFabButton, MatIconButton, MatCard, MatChip, MatDialogActions, MatDialogClose, MatDialogContent,
    MatDialogTitle, MatFormField, MatLabel, MatIcon, MatInput, MatMenu, MatMenuItem, MatMenuTrigger, MatProgressBar, MatSidenav,
    MatSidenavContainer, MatSidenavContent, MatTableModule, MatToolbar, MatTooltip, MatTree, MatTreeNode, MatTreeNodeDef, MatTreeNodeToggle, UploadQueueComponent],
  templateUrl: "./files-page.html",
  styleUrl: "./files-page.css",
})
export class FilesPage {
  private readonly connection = inject(ConnectionService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly dialog = inject(MatDialog);
  private readonly snackBar = inject(MatSnackBar);
  protected readonly revision = FILENODE_REVISION;
  protected readonly expanded = toSignal(inject(BreakpointObserver).observe(EXPANDED).pipe(map(state => state.matches)), {requireSync: true});
  protected readonly drawer = signal(false);
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  protected readonly folderId = computed(() => {
    const account = this.query().get("account");
    return account && !this.fileAccounts().some(item => item.id === account) ? null : this.query().get("folder");
  });

  /** Accounts whose accountCapabilities carry FileNode. */
  protected readonly fileAccounts = computed(() => this.connection.accounts().filter(account => account.capabilities.includes(FILENODE)));
  /**
   * "My files" (DESIGN-SERVICES-AND-ACCOUNTS.md §3): the FileNode primary, else the user's own Account, else the
   * first. Other FileNode Accounts are not a range to switch to; their top folders sit under "Shared with me".
   */
  protected readonly home = computed(() => {
    const accounts = this.fileAccounts(), primary = this.connection.connected()?.jmap_primary_accounts?.[FILENODE];
    return accounts.find(item => item.id === primary) ?? accounts.find(item => item.isPersonal) ?? accounts[0] ?? null;
  });
  protected readonly shared = computed(() => this.fileAccounts().filter(account => account.id !== this.home()?.id));
  /** The user's own Accounts, home first; they are roots of their own, like "My files". */
  protected readonly own = computed(() => [this.home(), ...this.shared().filter(account => account.isPersonal)]
    .filter(account => !!account));
  /** "Shared with me" as a page: the shared folders, flat, as Drive's list is (`?view=shared`). */
  protected readonly sharedView = computed(() => this.query().get("view") === SHARED);
  /** The Account the open folder belongs to: `?account=` when it names a FileNode Account, else home. */
  private readonly scope = computed<Scope | null>(() => {
    const connection = this.connection.connected();
    if (!connection) return null;
    const asked = this.query().get("account");
    const account = this.fileAccounts().find(item => item.id === asked) ?? this.home();
    return account ? {connectionId: connection.id, accountId: account.id, readOnly: account.isReadOnly} : null;
  }, {equal: sameScope});
  protected readonly atHome = computed(() => this.scope()?.accountId === this.home()?.id);
  protected readonly accountName = (id: string | undefined) => this.fileAccounts().find(item => item.id === id)?.name || id || "";
  /** How the open Account reaches this user; own Accounts are not classified. */
  protected readonly scopeKind = computed(() => {
    const id = this.scope()?.accountId;
    if (!id || this.own().some(account => account.id === id)) return null;
    const kind = this.shareKinds().get(id);
    return kind && typeof kind === "object" && "kind" in kind ? kind : null;
  });
  /** The first crumb: the root the open folder is under, and where it leads. */
  protected readonly rootCrumb = computed(() => {
    if (this.sharedView() || this.scopeKind()?.kind === "folders") return {label: "Shared with me", params: {view: SHARED}};
    return {label: this.atHome() ? "My files" : this.accountName(this.scope()?.accountId), params: this.at(null)};
  });
  /** The crumbs after it; inside a shared folder, from the shared folder down (sharedTrail). */
  protected readonly crumbs = computed(() => this.scopeKind()?.kind === "folders" ? sharedTrail(this.path()) : this.path());
  /** Query params for a folder in the open Account; home carries no `account`. */
  protected readonly at = (folder: string | null, accountId = this.scope()?.accountId) => {
    const params: Record<string, string> = {};
    if (accountId && accountId !== this.home()?.id) params["account"] = accountId;
    if (folder) params["folder"] = folder;
    return params;
  };
  /** How each other Account reaches this user (files-model shareKind), read when the Accounts change. */
  protected readonly shareKinds = signal<ReadonlyMap<string, ShareKind | "loading" | {error: string}>>(new Map());
  /** Every shared folder the user can open, for the "Shared with me" page, by name. */
  protected readonly sharedFolders = computed(() => this.shared().flatMap(account => {
    const kind = this.shareKinds().get(account.id);
    return kind && typeof kind === "object" && "kind" in kind && kind.kind === "folders"
      ? kind.roots.map(node => ({node, accountId: account.id, owner: this.accountName(account.id)})) : [];
  }).sort((a, b) => a.node.name.localeCompare(b.node.name)));
  protected readonly sharedLoading = computed(() => [...this.shareKinds().values()].some(kind => kind === "loading"));
  /** The sort this server can do; empty means its own order, which the table says. */
  private fileCapability(accountId?: string) {
    const session = this.connection.connected()?.jmap_document as {accounts?: Record<string, {accountCapabilities?: Record<string, {
      fileNodeQuerySortOptions?: string[]; mayCreateTopLevelFileNode?: boolean;
    }>}>} | null;
    return accountId ? session?.accounts?.[accountId]?.accountCapabilities?.[FILENODE] : undefined;
  }
  protected readonly sort = computed(() => folderSort(this.fileCapability(this.scope()?.accountId)?.fileNodeQuerySortOptions ?? []));

  /** Writing needs an Account that is not read only; the server still decides per folder (myRights). */
  protected readonly folderAllowsUpload = computed(() => !!this.scope() && !this.scope()!.readOnly && !this.sharedView());
  protected readonly nodes = signal<FileNode[]>([]);
  /** More items after the ones shown; known from a full page when the server does not count. */
  protected readonly more = signal(false);
  protected readonly path = signal<FileNode[]>([]);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly quotas = signal<Quotas | null>(null);
  protected readonly storage = computed(() => quotaLines(this.quotas()));
  protected readonly queue = signal<QueueItem[]>([]);
  protected readonly columns = ["select", "name", "size", "kind", "modified", "actions"];
  protected readonly sharedColumns = ["name", "owner"];

  // --- grid view ----------------------------------------------------------------------------------
  /** List or grid, remembered on this device only (a convenience, so storage may fail). */
  protected readonly view = signal<View>(readView());
  protected setView(view: View): void {
    this.view.set(view);
    try { localStorage.setItem(VIEW_KEY, view); } catch { /* the choice lasts for this window */ }
  }
  /**
   * 256px thumbnails (files_preview, variant "thumbnail"), kept by node and blobId: a late answer can
   * only land on the tile of the file it was asked for. Tiles ask only while they are in view (see
   * ThumbnailQueue); until an answer is ready, and whenever it is not, a tile shows its kind icon.
   */
  protected readonly thumbs = signal<ReadonlyMap<string, Preview>>(new Map());
  /** The image tiles in view now, so a refresh can ask again for exactly these. */
  private readonly inView = new Map<string, FileNode>();
  private readonly thumbQueue = new ThumbnailQueue<{node: FileNode; scope: Scope}>(THUMBNAILS_IN_FLIGHT, async (key, {node, scope}) => {
    if (!sameScope(scope, this.scope())) return;
    let answer: Preview;
    try { answer = await invoke<Preview>("files_preview", {...scope, nodeId: node.id, variant: "thumbnail"}); }
    catch (error) { answer = {kind: "failed", error: String(error)}; }
    if (sameScope(scope, this.scope())) this.thumbs.set(new Map(this.thumbs()).set(key, answer));
  });
  protected thumbBroken(node: FileNode): void {
    this.thumbs.set(new Map(this.thumbs()).set(`${node.id} ${node.blobId}`, {kind: "failed", error: "The image did not load."}));
  }
  /** The tile's visibility callback (InViewDirective); folders and non-images never ask. */
  protected readonly watchTile = (node: FileNode) => (visible: boolean) => {
    if (!mayPreview(node)) return;
    const key = `${node.id} ${node.blobId}`;
    if (!visible) { this.inView.delete(key); this.thumbQueue.drop(key); return; }
    this.inView.set(key, node);
    this.wantThumb(key, node);
  };
  private wantThumb(key: string, node: FileNode): void {
    const scope = this.scope();
    if (scope && !this.thumbs().has(key)) this.thumbQueue.want(key, {node, scope});
  }

  // --- selection mode -----------------------------------------------------------------------------
  /**
   * The checked items, by id, in the open folder. Checking one turns the toolbar into the selection bar
   * (M3 contextual top app bar); a folder change, a new Account or a finished batch clears it, except
   * for the items a batch could not handle, which stay checked so the user sees which.
   */
  protected readonly checked = signal<ReadonlySet<string>>(new Set());
  protected readonly checkedNodes = computed(() => this.nodes().filter(node => this.checked().has(node.id)));
  protected readonly allChecked = computed(() => !!this.nodes().length && this.checkedNodes().length === this.nodes().length);
  protected readonly busy = signal(false);
  protected toggleChecked(node: FileNode): void {
    const next = new Set(this.checked());
    if (!next.delete(node.id)) next.add(node.id);
    this.checked.set(next);
  }
  protected toggleAll(): void {
    this.checked.set(this.allChecked() ? new Set() : new Set(this.nodes().map(node => node.id)));
  }
  protected clearChecked(): void { this.checked.set(new Set()); }

  /** The move dialog's chosen folder (ROOT for the top level) and the items it moves. */
  protected readonly moveTarget = signal<string | null>(null);
  protected readonly moving = signal<readonly FileNode[]>([]);
  protected readonly isCopy = signal(false);
  protected readonly copyAccounts = computed(() => this.fileAccounts().filter(account => !account.isReadOnly));
  /** The Account the picked folder is in; a move stays in the open Account, a copy may go to any writable one. */
  protected readonly destinationAccount = signal("");
  protected readonly conflictName = signal("");
  protected readonly copyCanReplace = signal(false);
  private readonly copyConflict = viewChild.required<TemplateRef<unknown>>("copyConflict");
  /**
   * The picker is the navigation tree itself (§4b, 3a), so source and destination can be open side by side:
   * a move keeps only the open Account's rows; a copy keeps every Account the user may write to.
   */
  protected readonly pickerRoots = computed<NavNode[]>(() => {
    const accountId = this.scope()?.accountId, copy = this.isCopy();
    const writable = new Set(this.copyAccounts().map(account => account.id));
    return this.navRoots().flatMap(root => {
      if (root.kind === "shared") {
        const children = (root.children ?? []).filter(child => copy ? writable.has(child.accountId) : child.accountId === accountId);
        return children.length ? [{...root, children}] : [];
      }
      return (copy ? writable.has(root.accountId) : root.accountId === accountId) ? [root] : [];
    });
  });
  protected readonly pickerActive = (node: NavNode) => node.kind !== "shared" && node.kind !== "more"
    && node.accountId === this.destinationAccount() && node.id === this.moveTarget();
  protected pickTarget(node: NavNode): void {
    if (node.kind === "shared" || node.kind === "more") return;
    this.destinationAccount.set(node.accountId);
    this.moveTarget.set(node.id);
  }
  protected readonly moveProblem = computed(() => {
    const target = this.moveTarget(), accountId = this.destinationAccount();
    if (target === null) return null;
    const trail = navTrail(this.pickerRoots(), accountId, target);
    if (!this.isCopy()) return moveBlocked(target, trail, this.moving(), this.folderId() ?? ROOT);
    if (target === ROOT && this.fileCapability(accountId)?.mayCreateTopLevelFileNode === false) return "Choose a writable folder in this account.";
    const folder = [...(this.listedBy().get(accountId)?.values() ?? [])].flat().find(node => node.id === target);
    if (target !== ROOT && folder?.myRights?.["mayAddChildren"] === false) return "You cannot add items to this folder.";
    return copyBlocked(target, trail, this.moving(), accountId === this.scope()?.accountId);
  });
  protected readonly moveDialog = viewChild.required<TemplateRef<unknown>>("moveDialog");
  private readonly moveTree = viewChild<MatTree<NavNode, string>>("moveTree");

  // --- folder tree --------------------------------------------------------------------------------
  /**
   * Each listed folder's items by Account, then by parent id (ROOT for the top level); a folder is listed
   * when expanded. Kept per Account for the whole connection, so moving between Accounts collapses nothing.
   */
  private readonly listedBy = signal<ReadonlyMap<string, ReadonlyMap<string, readonly FileNode[]>>>(new Map());
  /** Folders the tree stopped reading before their last subfolder (see listFolders), by Account. */
  private readonly partialBy = signal<ReadonlyMap<string, ReadonlySet<string>>>(new Map());
  private readonly listing = new Set<string>();
  private readonly listed = computed(() => this.listedBy().get(this.scope()?.accountId ?? "") ?? new Map<string, readonly FileNode[]>());
  private readonly partial = computed(() => this.partialBy().get(this.scope()?.accountId ?? "") ?? new Set<string>());
  /** The open Account's folders alone: the move picker's tree. */
  protected readonly folderRoots = computed(() => [folderTree(this.listed(), this.partial())]);
  protected readonly folderChildren = (node: FolderNode) => node.children ?? [];
  /** Expansion is kept by connection, Account and folder id, so it survives every rebuild of the nodes. */
  protected readonly folderKey = (node: FolderNode) => JSON.stringify([this.scope()?.connectionId, this.scope()?.accountId, node.id]);
  protected readonly trackFolder = (_: number, node: FolderNode) => this.folderKey(node);
  /** Not listed yet means it may have subfolders, so it keeps its toggle until it is listed. */
  protected readonly expandable = (node: {children: unknown[] | null}) => node.children === null || node.children.length > 0;
  protected readonly activeFolder = computed(() => this.folderId() ?? ROOT);
  private readonly tree = viewChild<MatTree<NavNode, string>>("tree");

  /**
   * The navigation tree (BRIEF-FILES-GUI-COVERAGE.md §4b): the user's own Accounts, then "Shared with me"
   * holding the shared folders, then the Accounts open to the user as a whole. Fixed: opening a folder
   * anywhere only moves the highlight, and every root keeps its own expansion.
   */
  protected readonly navRoots = computed<NavNode[]>(() => {
    const tag = (folder: FolderNode, accountId: string): NavNode => ({...folder, accountId,
      kind: folder.more !== undefined ? "more" : "folder", children: folder.children?.map(child => tag(child, accountId)) ?? null});
    const accountRoot = (accountId: string, label: string, own: boolean): NavNode => ({
      ...tag(folderTree(this.listedBy().get(accountId) ?? new Map(), this.partialBy().get(accountId) ?? new Set()), accountId),
      kind: "account", label, own});
    const roots: NavNode[] = this.own().map(account => accountRoot(account.id,
      account.id === this.home()?.id ? "My files" : this.accountName(account.id), true));
    const others = this.shared().filter(account => !account.isPersonal);
    if (others.length) {
      const folders = this.sharedFolders().map(({node, accountId, owner}) => ({
        ...tag(folderBranch(this.listedBy().get(accountId) ?? new Map(), this.partialBy().get(accountId) ?? new Set(), node), accountId),
        owner}));
      roots.push({id: SHARED, node: null, kind: "shared", accountId: "", label: "Shared with me", children: folders});
      for (const account of others) {
        if ((this.shareKinds().get(account.id) as ShareKind | undefined)?.kind === "account") {
          roots.push(accountRoot(account.id, this.accountName(account.id), false));
        }
      }
    }
    return roots;
  });
  protected readonly navChildren = (node: NavNode) => node.children ?? [];
  protected readonly navKey = (node: NavNode) => node.kind === "shared"
    ? JSON.stringify([this.connection.connected()?.id, SHARED]) : JSON.stringify([this.connection.connected()?.id, node.accountId, node.id]);
  protected readonly trackNav = (_: number, node: NavNode) => this.navKey(node);
  protected readonly navActive = (node: NavNode) => node.kind === "shared" ? this.sharedView()
    : !this.sharedView() && node.kind !== "more" && node.accountId === this.scope()?.accountId && node.id === this.activeFolder();
  protected openNav(node: NavNode): void {
    this.drawer.set(false);
    if (node.kind === "shared") { void this.router.navigate([], {relativeTo: this.route, queryParams: {view: SHARED}}); return; }
    const folder = node.more ?? node.id;
    void this.router.navigate([], {relativeTo: this.route, queryParams: this.at(folder === ROOT ? null : folder, node.accountId)});
  }
  protected listNav(node: NavNode): void {
    const connectionId = this.connection.connected()?.id;
    if (connectionId === undefined || node.kind === "shared" || node.kind === "more") return;
    void this.listFolders(node.id, {connectionId, accountId: node.accountId, readOnly: false});
  }

  // --- details ------------------------------------------------------------------------------------
  /** The side sheet with the selected item's details; closed until asked for, like the filter sheet. */
  protected readonly detailsOpen = signal(false);
  protected readonly selectedId = signal<string | null>(null);
  protected readonly selected = computed(() => this.nodes().find(node => node.id === this.selectedId()) ?? null);
  /** With nothing selected the sheet describes the open folder; at the root, the root itself (null). */
  protected readonly detail = computed(() => this.selected() ?? this.path().at(-1) ?? null);
  /** The folders that hold the described item, root first. */
  protected readonly location = computed(() => {
    const trail = ["Files", ...this.path().map(node => node.name)];
    return this.selected() ? trail : trail.slice(0, -1);
  });
  /**
   * Where the selected file is used (RFC 9404 Blob/lookup through files_usage), asked for when its
   * details are open and kept by node and blobId until the next refresh: new content is a new blobId.
   */
  private readonly usages = signal<ReadonlyMap<string, UsageState>>(new Map());
  protected readonly usage = computed(() => {
    const node = this.selected();
    return node && !isFolder(node) && node.blobId ? this.usages().get(`${node.id} ${node.blobId}`) ?? null : null;
  });
  /**
   * The selected image's preview (files_preview, variant "preview"), asked for when the details are
   * open and kept by node and blobId. Until it is ready, and whenever it is not, the sheet shows the
   * kind icon; an <img> that fails to load falls back the same way.
   */
  private readonly previews = signal<ReadonlyMap<string, Preview | "loading">>(new Map());
  protected readonly preview = computed(() => {
    const node = this.selected();
    return node && mayPreview(node) ? this.previews().get(`${node.id} ${node.blobId}`) ?? "loading" : null;
  });
  protected readonly previewNote = previewNote;
  protected previewBroken(node: FileNode | null = this.selected()): void {
    if (node) this.setPreview(`${node.id} ${node.blobId}`, {kind: "failed", error: "The image did not load."});
  }
  protected previewOf(node: FileNode): Preview | "loading" {
    return this.previews().get(`${node.id} ${node.blobId}`) ?? "loading";
  }
  /** Asks for a node's 1600px preview once per node and blobId; the sheet and the lightbox share the answer. */
  private requestPreview(node: FileNode): void {
    const scope = this.scope(), key = `${node.id} ${node.blobId}`;
    if (!scope || !mayPreview(node) || this.previews().has(key)) return;
    this.setPreview(key, "loading");
    void invoke<Preview>("files_preview", {...scope, nodeId: node.id, variant: "preview"}).then(
      preview => { if (sameScope(scope, this.scope())) this.setPreview(key, preview); },
      error => { if (sameScope(scope, this.scope())) this.setPreview(key, {kind: "failed", error: String(error)}); });
  }

  // --- lightbox -----------------------------------------------------------------------------------
  /**
   * A full-window view of the images in the open folder, from the same 1600px previews. Stepping
   * through it does not change the selection, so closing it returns to the item the user was on.
   */
  protected readonly images = computed(() => this.nodes().filter(mayPreview));
  protected readonly lightboxIndex = signal(0);
  protected readonly lightboxNode = computed(() => this.images()[this.lightboxIndex()] ?? null);
  protected readonly lightbox = viewChild.required<TemplateRef<unknown>>("lightbox");
  private lightboxRef: MatDialogRef<unknown> | null = null;
  protected openLightbox(node: FileNode): void {
    const index = this.images().findIndex(image => image.id === node.id);
    if (index < 0 || this.lightboxRef) return;
    this.lightboxIndex.set(index);
    this.requestPreview(node);
    this.lightboxRef = this.dialog.open(this.lightbox(), {
      panelClass: "files-lightbox", backdropClass: "files-lightbox-backdrop", ariaLabel: "Image viewer",
      width: "100vw", height: "100dvh", maxWidth: "100vw", maxHeight: "100dvh", autoFocus: "dialog", restoreFocus: true,
    });
    this.lightboxRef.afterClosed().subscribe(() => { this.lightboxRef = null; });
  }
  protected step(by: number): void {
    const count = this.images().length;
    if (count < 2) return;
    this.lightboxIndex.set((this.lightboxIndex() + by + count) % count);
    const node = this.lightboxNode();
    if (node) this.requestPreview(node);
    // The neighbour in the direction of travel, so the next step is usually ready.
    const next = this.images()[(this.lightboxIndex() + by + count) % count];
    if (next) this.requestPreview(next);
  }
  protected lightboxKey(event: KeyboardEvent): void {
    if (event.key === "ArrowRight") { event.preventDefault(); this.step(1); }
    else if (event.key === "ArrowLeft") { event.preventDefault(); this.step(-1); }
  }
  private setPreview(key: string, value: Preview | "loading"): void {
    this.previews.set(new Map(this.previews()).set(key, value));
  }
  protected readonly access = computed(() => {
    const node = this.detail();
    return node ? accessLabel(isFolder(node) ? node.myRights : this.path().at(-1)?.myRights) : null;
  });
  /**
   * Where each queued file goes, fixed when it is queued: a retry or a conflict choice made after the
   * user switched connection or Account still writes to the folder the file was dropped on.
   */
  private readonly queuedTo = new Map<string, {scope: Scope; parentId: string | null; uploaded?: UploadedFile}>();
  /** The query state of the first page; a later page from another state is not appended to it. */
  private queryState: string | null = null;
  private generation = 0;
  private keys = 0;

  protected readonly nameDialog = viewChild.required<TemplateRef<unknown>>("nameDialog");
  protected readonly confirmDialog = viewChild.required<TemplateRef<unknown>>("confirmDialog");
  protected readonly nameValue = signal("");
  protected readonly dialogText = signal({title: "", action: "", note: ""});

  constructor() {
    effect(() => {
      const account = this.query().get("account");
      if (account && this.connection.connected() && !this.fileAccounts().some(item => item.id === account)) {
        void this.router.navigate([], {relativeTo: this.route, queryParams: {}, replaceUrl: true});
      }
    });
    effect(() => {
      const scope = this.scope(), folder = this.folderId();
      untracked(() => { this.lightboxRef?.close(); this.thumbQueue.clear(); this.selectedId.set(null); this.checked.set(new Set()); void this.load(scope, folder); });
    });
    effect(() => {
      const scope = this.scope();
      untracked(() => { this.quotas.set(null); if (scope) void invoke<Quotas>("files_quotas", scope).then(q => this.quotas.set(q)); });
    });
    effect(() => {
      const node = this.selected(), open = this.detailsOpen(), scope = this.scope();
      if (!open || !scope || !node || isFolder(node) || !node.blobId) return;
      const key = `${node.id} ${node.blobId}`;
      untracked(() => {
        if (this.usages().has(key)) return;
        this.setUsage(key, "loading");
        void invoke<Usage>("files_usage", {...scope, nodeId: node.id}).then(
          usage => { if (sameScope(scope, this.scope())) this.setUsage(key, {summary: usageSummary(usage, node.id)}); },
          error => { if (sameScope(scope, this.scope())) this.setUsage(key, {error: usageError(String(error))}); });
      });
    });
    effect(() => {
      const node = this.selected(), open = this.detailsOpen();
      this.scope();
      if (open && node) untracked(() => this.requestPreview(node));
    });
    // A new connection starts a new tree, and each other Account is classified again (shareKind).
    effect(() => {
      const connectionId = this.connection.connected()?.id, accounts = this.shared().filter(account => !account.isPersonal);
      untracked(() => {
        this.listedBy.set(new Map()); this.partialBy.set(new Map()); this.listing.clear(); this.opened.clear();
        this.shareKinds.set(new Map(accounts.map(account => [account.id, "loading" as const])));
        if (connectionId === undefined) return;
        for (const account of this.own()) void this.listFolders(ROOT, {connectionId, accountId: account.id, readOnly: account.isReadOnly});
        for (const account of accounts) void this.loadShareKind(connectionId, account.id);
      });
    });
    // A new Account or folder drops what was read for the old one's files.
    effect(() => {
      this.scope();
      untracked(() => { this.thumbQueue.clear(); this.thumbs.set(new Map()); this.previews.set(new Map()); this.usages.set(new Map()); });
    });
    // The open folder is never hidden inside a collapsed one: expand the rows above it, listing any that
    // were not listed yet. Each root opens once by itself (home and "Shared with me"); after that the
    // user's expansion stands.
    effect(() => {
      const tree = this.tree(), roots = this.navRoots(), scope = this.scope(), path = this.path(), kind = this.scopeKind(), shared = this.sharedView();
      untracked(() => {
        if (!tree || !scope) return;
        const connectionId = scope.connectionId;
        const keys = new Set<string>();
        for (const root of roots) {
          if ((root.kind === "account" && root.accountId === this.home()?.id) || root.kind === "shared") {
            const key = this.navKey(root);
            if (!this.opened.has(key)) { this.opened.add(key); keys.add(key); }
          }
        }
        if (shared) keys.add(JSON.stringify([connectionId, SHARED]));
        else if (kind?.kind === "folders") {
          keys.add(JSON.stringify([connectionId, SHARED]));
          for (const node of sharedTrail(path).slice(0, -1)) keys.add(JSON.stringify([connectionId, scope.accountId, node.id]));
        } else {
          for (const id of [ROOT, ...path.slice(0, -1).map(node => node.id)]) keys.add(JSON.stringify([connectionId, scope.accountId, id]));
        }
        const walk = (nodes: NavNode[]) => nodes.forEach(node => {
          if (keys.has(this.navKey(node))) {
            if (node.children === null) this.listNav(node);
            if (!tree.isExpanded(node)) tree.expand(node);
          }
          walk(node.children ?? []);
        });
        walk(roots);
      });
    });
    // The window's native drop registers files for upload; this screen takes them into the open folder.
    const unlisten = listen<QueueFile[]>("compose-files-dropped", event => this.add(event.payload));
    inject(DestroyRef).onDestroy(() => { void unlisten.then(stop => stop()); this.release(this.queue().map(item => item.file.handle)); });
  }

  private async load(scope: ReturnType<FilesPage["scope"]>, folder: string | null, append = false): Promise<void> {
    const generation = ++this.generation;
    if (!scope) { this.nodes.set([]); return; }
    this.loading.set(true);
    this.error.set("");
    try {
      const position = append ? this.nodes().length : 0;
      let listing = await invoke<Listing>("files_list", {...scope, parentId: folder, sort: this.sort(), position, limit: PAGE});
      if (generation !== this.generation) return;
      // RFC 8620 §5.5: positions only line up within one queryState. If the folder changed since the
      // first page, the next page could repeat or skip items, so read from the start instead.
      if (append && listing.queryState !== this.queryState) {
        append = false;
        listing = await invoke<Listing>("files_list", {...scope, parentId: folder, sort: this.sort(), position: 0, limit: PAGE});
        if (generation !== this.generation) return;
      }
      if (!append) this.queryState = listing.queryState;
      this.nodes.set(append ? [...this.nodes(), ...listing.nodes] : listing.nodes);
      const ended = endsFolder(listing);
      this.more.set(!ended);
      // The open folder's listing is also its branch of the tree, once it holds every subfolder.
      if (holdsAllFolders(this.nodes(), ended, this.sort())) this.setListed(folder ?? ROOT, this.nodes());
      if (!append) this.path.set(folder ? await this.ancestors(scope, folder) : []);
    } catch (error) {
      if (generation === this.generation) { this.error.set(String(error)); if (!append) this.nodes.set([]); }
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  /**
   * Lists a folder for the tree, page by page until every subfolder is in (see holdsAllFolders), for
   * at most PAGES pages. Stopping there is not the end of the folder: the branch then ends in a row
   * that opens the folder, rather than leaving the folders after it silently out.
   */
  protected async listFolders(id: string, scope = this.scope()): Promise<void> {
    const key = JSON.stringify([scope?.accountId, id]);
    if (!scope || this.listing.has(key)) return;
    this.listing.add(key);
    try {
      const {items, complete} = await this.readFolders(id, scope);
      if (scope.connectionId === this.connection.connected()?.id) this.setListed(id, items, complete, scope.accountId);
    } catch {
      // The branch stays unlisted and keeps its toggle, so expanding it again retries.
    } finally {
      this.listing.delete(key);
    }
  }
  /** Classifies another Account (files-model shareKind), listing the folders it walks through on the way. */
  private async loadShareKind(connectionId: number, accountId: string): Promise<void> {
    const scope: Scope = {connectionId, accountId, readOnly: false};
    let result: ShareKind | {error: string};
    try {
      const top = await this.readFolders(ROOT, scope, true);
      if (connectionId !== this.connection.connected()?.id) return;
      this.setListed(ROOT, top.items, top.complete, accountId);
      result = await shareKind(top.items, this.fileCapability(accountId)?.mayCreateTopLevelFileNode, async parentId => {
        const {items, complete} = await this.readFolders(parentId, scope, true);
        if (connectionId === this.connection.connected()?.id) this.setListed(parentId, items, complete, accountId);
        return items;
      });
    } catch (error) {
      result = {error: String(error)};
    }
    if (connectionId === this.connection.connected()?.id && this.shareKinds().has(accountId)) {
      this.shareKinds.update(kinds => new Map(kinds).set(accountId, result));
    }
  }
  /** Rows opened once by themselves this connection (see the expansion effect). */
  private readonly opened = new Set<string>();
  /** Reads a folder until every subfolder is in; `all` keeps the files too (shareKind looks for top-level files). */
  private async readFolders(id: string, scope: Scope, all = false): Promise<{items: FileNode[]; complete: boolean}> {
    const sort = folderSort(this.fileCapability(scope.accountId)?.fileNodeQuerySortOptions ?? []);
    const items: FileNode[] = [];
    let queryState: string | null = null, restarts = 0;
    for (let page = 0; page < PAGES; page++) {
      const listing = await invoke<Listing>("files_list", {...scope, parentId: id === ROOT ? null : id, sort,
        position: items.length, limit: PAGE});
      if (queryState !== null && listing.queryState !== queryState) {
        if (++restarts > 2) throw Error("Folders changed while loading.");
        items.length = 0; queryState = null; page = -1;
        continue;
      }
      queryState = listing.queryState;
      items.push(...listing.nodes);
      if (holdsAllFolders(items, endsFolder(listing), sort) && (!all || endsFolder(listing) || items.some(item => !isFolder(item)))) {
        return {items, complete: true};
      }
    }
    return {items, complete: false};
  }
  private setUsage(key: string, value: UsageState): void {
    this.usages.set(new Map(this.usages()).set(key, value));
  }
  private setListed(id: string, items: readonly FileNode[], complete = true, accountId = this.scope()?.accountId): void {
    if (!accountId) return;
    const listed = new Map(this.listedBy().get(accountId) ?? []).set(id, items.filter(isFolder));
    this.listedBy.set(new Map(this.listedBy()).set(accountId, listed));
    const partial = new Set(this.partialBy().get(accountId) ?? []);
    if (complete) partial.delete(id); else partial.add(id);
    this.partialBy.set(new Map(this.partialBy()).set(accountId, partial));
  }
  protected openFolder(id: string): void {
    this.drawer.set(false);
    void this.router.navigate([], {relativeTo: this.route, queryParams: this.at(id === ROOT ? null : id)});
  }

  /** The breadcrumb from the root to the open folder, from one FileNode/get with fetchParents. */
  private async ancestors(scope: NonNullable<ReturnType<FilesPage["scope"]>>, folder: string): Promise<FileNode[]> {
    const answer = await invoke<{list: FileNode[]}>("files_get", {...scope, nodeId: folder, fetchParents: true});
    const byId = new Map(answer.list.map(node => [node.id, node]));
    const trail: FileNode[] = [];
    for (let node = byId.get(folder); node; node = node.parentId ? byId.get(node.parentId) : undefined) trail.unshift(node);
    return trail;
  }

  protected refresh(): void {
    this.previews.set(new Map()); this.usages.set(new Map()); this.thumbs.set(new Map());
    // Tiles already in view see no new intersection, so ask again for them here.
    for (const [key, node] of this.inView) this.wantThumb(key, node);
    void this.load(this.scope(), this.folderId());
  }
  protected loadMore(): void { void this.load(this.scope(), this.folderId(), true); }
  protected open(node: FileNode): void {
    if (mayPreview(node)) return this.openLightbox(node);
    if (isFolder(node)) void this.router.navigate([], {relativeTo: this.route, queryParams: this.at(node.id)});
  }
  protected select(node: FileNode): void { this.selectedId.set(node.id); }
  protected details(node: FileNode): void { this.selectedId.set(node.id); this.detailsOpen.set(true); }
  protected readonly isFolder = isFolder;
  protected readonly isList = (value: unknown): value is readonly FileNode[] => Array.isArray(value);
  protected readonly kindLabel = kindLabel;
  protected readonly fileKind = fileKind;
  protected readonly formatBytes = formatBytes;

  // --- uploads -------------------------------------------------------------------------------------
  protected async pick(): Promise<void> {
    this.add(await invoke<QueueFile[]>("mail_attachment_pick"));
  }
  private add(files: QueueFile[]): void {
    if (!files.length || !this.scope() || this.scope()!.readOnly) { this.release(files.map(file => file.handle)); return; }
    const before = this.queue().length, scope = this.scope()!;
    this.queue.set(enqueue(this.queue(), files, () => `u${++this.keys}`));
    for (const item of this.queue().slice(before)) {
      this.queuedTo.set(item.key, {scope, parentId: this.folderId()});
      void this.upload(item.key);
    }
  }
  private async upload(key: string, onExists: "rename" | "replace" | null = null): Promise<void> {
    const item = this.queue().find(entry => entry.key === key), target = this.queuedTo.get(key);
    if (!item || !target || (onExists && item.state !== "conflict")) return;
    const {scope, parentId, uploaded} = target;
    this.queue.set(settle(this.queue(), key, "uploading", onExists ? (uploaded ? "Saving file…" : "Uploading again…") : null));
    try {
      const send = () => invoke<UploadResult>("files_upload", {...scope, handle: item.file.handle, parentId, onExists});
      const result = onExists && uploaded ? await saveUploaded(
        () => invoke<UploadResult>("files_save_uploaded", {connectionId: scope.connectionId, uploaded, onExists}),
        () => {
          this.queue.set(settle(this.queue(), key, "uploading", "Uploading again…"));
          return send();
        },
      ) : await send();
      target.uploaded = result.kind === "rejected" ? result.uploaded : undefined;
      const outcome = uploadOutcome(result);
      this.queue.set(settle(this.queue(), key, outcome.state, outcome.message));
      if (outcome.state === "done" || outcome.state === "unconfirmed") {
        this.release([item.file.handle]);
        if (sameScope(scope, this.scope()) && parentId === this.folderId()) this.refresh();
      }
    } catch (error) {
      this.queue.set(settle(this.queue(), key, "failed", uploadError(String(error))));
    }
  }
  protected retry(key: string): void { void this.upload(key); }
  protected resolve(event: {key: string; choice: "replace" | "rename"}): void { void this.upload(event.key, event.choice); }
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

  // --- folder and item actions ----------------------------------------------------------------------
  protected async newFolder(): Promise<void> {
    const name = await this.askName("New folder", "Create", "");
    if (name) await this.mutate({kind: "createFolder", parentId: this.folderId(), name}, "notCreated", "folder", "Folder created");
  }
  protected async rename(node: FileNode): Promise<void> {
    const name = await this.askName(`Rename ${isFolder(node) ? "folder" : "file"}`, "Rename", node.name);
    if (name && name !== node.name) await this.mutate({kind: "rename", nodeId: node.id, name}, "notUpdated", node.id, "Renamed");
  }
  /** Moves the items into a folder picked from the tree; each item is its own request, so each can fail alone. */
  protected async move(nodes: readonly FileNode[]): Promise<void> {
    const scope = this.scope();
    if (!nodes.length || !scope) return;
    this.isCopy.set(false);
    this.moving.set(nodes);
    this.moveTarget.set(null);
    this.destinationAccount.set(scope.accountId);
    const ref = this.dialog.open(this.moveDialog(), {width: "420px", autoFocus: "dialog"});
    // Open the picker where the items are: every folder down to the open one, expanded.
    ref.afterOpened().subscribe(() => this.expandTo(this.moveTree()));
    const target = await ref.afterClosed().toPromise() as string | undefined;
    if (target === undefined || this.moveBlocked(target)) return;
    await this.batch("Moved", nodes, node => ({kind: "move", nodeId: node.id, parentId: target === ROOT ? null : target}), "notUpdated");
    // The destination's branch of the tree is out of date now (the source is relisted by the refresh).
    if (this.listed().has(target)) void this.listFolders(target);
  }
  protected async copyTo(nodes: readonly FileNode[]): Promise<void> {
    const scope = this.scope(), accounts = this.copyAccounts();
    if (!scope || !nodes.length || !accounts.length || this.busy()) return;
    this.isCopy.set(true);
    this.moving.set(nodes);
    this.moveTarget.set(null);
    this.destinationAccount.set(scope.accountId);
    const ref = this.dialog.open(this.moveDialog(), {width: "420px", autoFocus: "dialog"});
    ref.afterOpened().subscribe(() => this.expandTo(this.moveTree()));
    const target = await ref.afterClosed().toPromise() as string | undefined;
    const accountId = this.destinationAccount();
    if (target === undefined || this.moveProblem() || !sameScope(scope, this.scope())
      || !this.copyAccounts().some(account => account.id === accountId)) return;
    const parentId = target === ROOT ? null : target;
    const failed = new Set<string>(), reasons: string[] = [];
    this.busy.set(true);
    try {
      for (const node of nodes) {
        const send = (onExists: "rename" | "replace" | null) => invoke<CopyResult>("files_copy", {
          connectionId: scope.connectionId, fromAccountId: scope.accountId, accountId, nodeId: node.id, parentId, onExists,
        });
        try {
          let answer = await send(null);
          if (answer.kind === "rejected" && answer.error.type === "alreadyExists") {
            this.conflictName.set(node.name);
            this.copyCanReplace.set(accountId !== scope.accountId
              || (parentId !== node.parentId && answer.error.existingId !== node.id));
            const choice: unknown = await this.dialog.open(this.copyConflict(), {width: "420px"}).afterClosed().toPromise();
            if (choice !== "rename" && choice !== "replace") {
              failed.add(node.id); reasons.push("Name conflict skipped."); continue;
            }
            answer = await send(choice);
          }
          if (answer.kind === "rejected") {
            failed.add(node.id); reasons.push(answer.error.description || answer.error.type || "Copy refused.");
          }
        } catch (error) {
          failed.add(node.id); reasons.push(String(error));
        }
      }
    } finally {
      this.busy.set(false);
    }
    if (sameScope(scope, this.scope())) this.checked.set(failed);
    if (this.scope()?.connectionId === scope.connectionId && this.scope()?.accountId === accountId && this.folderId() === parentId) this.refresh();
    if (this.listedBy().get(accountId)?.has(target)) void this.listFolders(target, {connectionId: scope.connectionId, accountId, readOnly: false});
    this.snackBar.open(batchReport("Copied", nodes.length, reasons), reasons.length ? "Dismiss" : undefined, {duration: reasons.length ? 8000 : 2500});
  }
  /** Expands the picker down to the open folder: its Account's root (or "Shared with me") and each folder above it. */
  private expandTo(tree: MatTree<NavNode, string> | undefined): void {
    const scope = this.scope();
    if (!tree || !scope) return;
    const connectionId = scope.connectionId, kind = this.scopeKind();
    const keys = new Set(kind?.kind === "folders"
      ? [JSON.stringify([connectionId, SHARED]), ...sharedTrail(this.path()).map(node => JSON.stringify([connectionId, scope.accountId, node.id]))]
      : [ROOT, ...this.path().map(node => node.id)].map(id => JSON.stringify([connectionId, scope.accountId, id])));
    const walk = (nodes: NavNode[]) => nodes.forEach(node => {
      if (keys.has(this.navKey(node))) { if (node.children === null) this.listNav(node); if (!tree.isExpanded(node)) tree.expand(node); }
      walk(node.children ?? []);
    });
    walk(this.pickerRoots());
  }
  private moveBlocked(target: string): boolean {
    return !!moveBlocked(target, navTrail(this.pickerRoots(), this.scope()?.accountId ?? "", target), this.moving(), this.folderId() ?? ROOT);
  }
  protected async destroyChecked(): Promise<void> {
    const nodes = this.checkedNodes();
    if (!nodes.length) return;
    if (nodes.length === 1) return this.destroy(nodes[0]);
    const folders = nodes.filter(isFolder).length;
    this.dialogText.set({title: `Delete ${nodes.length} items?`, action: "Delete permanently",
      note: (folders ? `${folders === 1 ? "The folder" : `The ${folders} folders`} and everything in ${folders === 1 ? "it" : "them"} will be deleted too. ` : "")
        + "This cannot be undone."});
    const ok = await this.dialog.open(this.confirmDialog(), {width: "420px"}).afterClosed().toPromise();
    if (ok) await this.batch("Deleted", nodes, node => ({kind: "destroy", nodeId: node.id, removeChildren: isFolder(node)}), "notDestroyed");
  }
  /** Runs one mutation per item, one at a time, then reports once and keeps only the failed items checked. */
  private async batch(verb: string, nodes: readonly FileNode[], mutation: (node: FileNode) => object,
    key: "notUpdated" | "notDestroyed"): Promise<void> {
    const scope = this.scope();
    if (!scope) return;
    this.busy.set(true);
    const failed = new Set<string>(), reasons: string[] = [];
    for (const node of nodes) {
      try {
        const response = await invoke<Record<string, unknown>>("files_mutate", {...scope, mutation: mutation(node)});
        const failure = setFailure(response, key, node.id);
        if (failure) { failed.add(node.id); reasons.push(failure); }
      } catch (error) {
        failed.add(node.id); reasons.push(String(error));
      }
    }
    this.busy.set(false);
    if (sameScope(scope, this.scope())) this.checked.set(failed);
    this.snackBar.open(batchReport(verb, nodes.length, reasons), reasons.length ? "Dismiss" : undefined, {duration: reasons.length ? 8000 : 2500});
    this.refresh();
  }
  protected async destroy(node: FileNode): Promise<void> {
    // No trash role on this server means deletion is permanent; the dialog says so.
    this.dialogText.set({title: `Delete “${node.name}”?`, action: "Delete permanently",
      note: isFolder(node) ? "The folder and everything in it will be deleted. This cannot be undone." : "This cannot be undone."});
    const ok = await this.dialog.open(this.confirmDialog(), {width: "420px"}).afterClosed().toPromise();
    if (ok) await this.mutate({kind: "destroy", nodeId: node.id, removeChildren: isFolder(node)}, "notDestroyed", node.id, "Deleted");
  }
  protected async download(node: FileNode): Promise<void> {
    const scope = this.scope();
    if (!scope) return;
    try {
      if (await invoke<boolean>("files_download", {...scope, nodeId: node.id})) this.snackBar.open(`Saved “${node.name}”`, undefined, {duration: 2500});
    } catch (error) { this.snackBar.open(`Download failed: ${error}`, "Dismiss", {duration: 6000}); }
  }

  private async askName(title: string, action: string, initial: string): Promise<string | null> {
    this.nameValue.set(initial);
    this.dialogText.set({title, action, note: ""});
    const ref: MatDialogRef<unknown, string> = this.dialog.open(this.nameDialog(), {width: "420px"});
    return (await ref.afterClosed().toPromise())?.trim() || null;
  }
  private async mutate(mutation: object, key: "notCreated" | "notUpdated" | "notDestroyed", id: string, done: string): Promise<void> {
    const scope = this.scope();
    if (!scope) return;
    try {
      const response = await invoke<Record<string, unknown>>("files_mutate", {...scope, mutation});
      const failure = setFailure(response, key, id);
      this.snackBar.open(failure ?? done, failure ? "Dismiss" : undefined, {duration: failure ? 6000 : 2500});
    } catch (error) {
      this.snackBar.open(String(error), "Dismiss", {duration: 6000});
    }
    this.refresh();
  }
}
