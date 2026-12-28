import { Component, DestroyRef, ElementRef, TemplateRef, computed, effect, inject, signal, untracked, viewChild } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe, DecimalPipe, NgTemplateOutlet } from "@angular/common";
import { ActivatedRoute, Router, RouterLink } from "@angular/router";
import { BreakpointObserver } from "@angular/cdk/layout";
import { map, take } from "rxjs";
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
import { MatDivider } from "@angular/material/divider";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { MatSnackBar } from "@angular/material/snack-bar";
import { MatTableModule } from "@angular/material/table";
import { MatTree, MatTreeNode, MatTreeNodeDef, MatTreeNodeToggle } from "@angular/material/tree";
import { MatToolbar } from "@angular/material/toolbar";
import { MatTooltip } from "@angular/material/tooltip";
import { ConnectionService } from "../connection.service";
import { FilesGridComponent } from "./files-grid";
import { ShareDialogComponent, type ShareDialogInput } from "./share-dialog";
import { type Selection, everything, pick, step } from "./selection";
import { ThumbnailQueue } from "./thumbnail-queue";
import { EXPANDED } from "../shell/scaffold";
import { UploadQueueComponent } from "../shell/upload-queue.component";
import { type QueueFile, type QueueItem, clearFinished, enqueue, settle } from "../shell/upload-queue";
import { FILENODE, FILENODE_REVISION, type FileNode, type FolderNode, type Listing, type Quotas, type UploadResult, ROOT, accessLabel, batchReport, endsFolder, folderTrail, moveBlocked, folderSort, fileKind, folderTree, formatBytes, type Usage, usageError, usageSummary, type Preview, mayPreview, previewNote, holdsAllFolders,
  isFolder, kindLabel, quotaLines, dropPlan, startsDrag, saveUploaded, setFailure, uploadError, uploadOutcome, type UploadedFile, copyBlocked, type CopyResult, folderBranch, confirmedShares, sharedTrail, type Owner, ownerName } from "./files-model";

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
/**
 * How often the open folder is checked for changes made elsewhere while the window is visible.
 * Sync is polling plus manual refresh by design: no EventSource or PushSubscription here.
 */
const POLL_MS = 45_000;
/** How long a drag rests on a collapsed tree folder before it opens, and the edge band that scrolls a list. */
const HOVER_OPEN_MS = 700, EDGE_ZONE = 48, EDGE_SPEED = 18;

type Scope = {connectionId: number; accountId: string; readOnly: boolean};
/** files_changes in src-tauri/src/files.rs. */
type FileChanges = {state: string | null; changed: boolean};
/**
 * One row of the navigation trees (BRIEF-FILES-GUI-COVERAGE.md §4b): an Account's root, a folder, or a
 * "more" row. Every row carries the Account it belongs to, so several Accounts' trees can be open at once.
 * `share` marks the rows under a "Shared with me" shortcut, which can repeat folders of an Account's tree.
 */
type NavNode = Omit<FolderNode, "children"> & {kind: "account" | "folder" | "more"; accountId: string;
  children: NavNode[] | null; label?: string; owner?: string; own?: boolean; share?: boolean};
const SHARED = "shared";
/** The folder ids from an Account's root (or a shared folder) down to `id`, both ends included; null when not shown. */
function navTrail(roots: readonly NavNode[], accountId: string, id: string): string[] | null {
  const find = (node: NavNode): string[] | null => {
    if (node.kind === "more") return null;
    if (node.accountId === accountId && node.id === id) return [node.id];
    for (const child of node.children ?? []) {
      const trail = find(child);
      if (trail) return [node.id, ...trail];
    }
    return null;
  };
  for (const root of roots) { const trail = find(root); if (trail) return trail; }
  return null;
}
/**
 * Items cut or copied with Ctrl/Cmd+X or C, for a paste into another folder. Held by this window only (the
 * system clipboard cannot carry FileNode ids), from one Account of one connection.
 */
type Clip = {mode: "cut" | "copy"; connectionId: number; accountId: string; from: string; nodes: readonly FileNode[]};
type UsageState = {summary: ReturnType<typeof usageSummary>} | {error: string} | "loading";
const sameScope = (a: Scope | null, b: Scope | null) => a?.connectionId === b?.connectionId && a?.accountId === b?.accountId;

/**
 * Files over JMAP FileNode (docs/BRIEF-FILES-FIRST-SLICE.md). Experimental: the protocol is an
 * Internet-Draft, so the title says so; the screen shows what the server advertises and nothing more.
 * The open folder lives in the URL (`?folder=`); uploads go through the shared upload queue.
 */
@Component({
  imports: [MatDivider, DatePipe, DecimalPipe, NgTemplateOutlet, RouterLink, FilesGridComponent, MatButtonToggle, MatButtonToggleGroup, MatCheckbox, MatMenuContent, MatButton, MatFabButton, MatIconButton, MatCard, MatChip, MatDialogActions, MatDialogClose, MatDialogContent,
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
  /** Accounts that are not the user's own, each a root under "Accounts", whatever they hold (§4b). */
  protected readonly others = computed(() => this.shared().filter(account => !account.isPersonal));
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
  /** The open Account, for the drop targets in the list, the grid and the crumbs. */
  protected readonly scopeAccount = computed(() => this.scope()?.accountId ?? null);
  protected readonly accountName = (id: string | undefined) => this.fileAccounts().find(item => item.id === id)?.name || id || "";
  /** Whose data each shared Account holds (principals:owner); empty until read, and the Account name stands in. */
  private readonly owners = signal<readonly Owner[]>([]);
  /** The confirmed shared folders' ids in the open Account (files-model confirmedShares). */
  private readonly scopeShares = computed(() => {
    const found = this.shares().get(this.scope()?.accountId ?? "");
    return new Set(Array.isArray(found) ? found.map(node => node.id) : []);
  });
  /** Inside a confirmed shared folder the crumbs start at it, under "Shared with me"; otherwise at the root. */
  private readonly shareTrail = computed(() => sharedTrail(this.path(), this.scopeShares()));
  /** The first crumb: the root the open folder is under, and where it leads. */
  protected readonly rootCrumb = computed(() => {
    if (this.sharedView() || this.shareTrail()) return {label: "Shared with me", params: {view: SHARED}};
    const id = this.scope()?.accountId;
    return {label: id === this.home()?.id ? "My files" : this.accountName(id), params: this.at(null)};
  });
  protected readonly crumbs = computed(() => this.shareTrail() ?? this.path());
  /** Query params for a folder in the open Account; home carries no `account`. */
  protected readonly at = (folder: string | null, accountId = this.scope()?.accountId) => {
    const params: Record<string, string> = {};
    if (accountId && accountId !== this.home()?.id) params["account"] = accountId;
    if (folder) params["folder"] = folder;
    return params;
  };
  /** The confirmed shared folders of each other Account (files-model confirmedShares), read when the Accounts change. */
  protected readonly shares = signal<ReadonlyMap<string, readonly FileNode[] | "loading" | {error: string}>>(new Map());
  /** Every confirmed shared folder, for the "Shared with me" section and page, by name. */
  protected readonly sharedFolders = computed(() => this.others().flatMap(account => {
    const found = this.shares().get(account.id);
    return Array.isArray(found) ? found.map(node => ({node, accountId: account.id, owner: ownerName(this.owners(), account.id, this.accountName(account.id))})) : [];
  }).sort((a, b) => a.node.name.localeCompare(b.node.name)));
  protected readonly sharedLoading = computed(() => [...this.shares().values()].some(found => found === "loading"));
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

  // --- selection ----------------------------------------------------------------------------------
  /**
   * The selected items, by id, in the open folder, chosen as desktop file managers and Drive do (selection.ts):
   * click, Ctrl/Cmd+click, Shift+click, the checkboxes, arrows, Ctrl/Cmd+A. Selecting turns the toolbar into
   * the selection bar (M3 contextual top app bar); a folder change, a new Account or a finished batch clears
   * it, except for the items a batch could not handle, which stay selected so the user sees which.
   * `selectedId` is the lead, the item last acted on: the details describe it and arrows move from it.
   */
  protected readonly checked = signal<ReadonlySet<string>>(new Set());
  private anchor: string | null = null;
  protected readonly checkedNodes = computed(() => this.nodes().filter(node => this.checked().has(node.id)));
  protected readonly allChecked = computed(() => !!this.nodes().length && this.checkedNodes().length === this.nodes().length);
  protected readonly busy = signal(false);
  /** The items in screen order: the grid puts folders before files, the list keeps the server's order. */
  private readonly order = computed(() => {
    const nodes = this.nodes();
    return (this.view() === "grid" ? [...nodes.filter(isFolder), ...nodes.filter(node => !isFolder(node))] : nodes).map(node => node.id);
  });
  private get selection(): Selection { return {ids: this.checked(), anchor: this.anchor, lead: this.selectedId()}; }
  private setSelection(selection: Selection): void {
    this.checked.set(selection.ids); this.anchor = selection.anchor; this.selectedId.set(selection.lead);
  }
  /** A click on a row or tile: plain, Ctrl/Cmd (toggle) or Shift (range), as in a file manager. */
  protected pickItem(node: FileNode, event?: MouseEvent): void {
    const toggle = !!event && (event.ctrlKey || event.metaKey), range = !!event?.shiftKey;
    this.setSelection(pick(this.selection, this.order(), node.id, toggle, range));
    // Focus follows the click, as in a file manager, so the keys act on what was just picked.
    if (event && !(event.target as Element | null)?.closest("mat-checkbox")) this.focusLead();
  }
  /** A checkbox adds or removes its item, like Ctrl/Cmd+click. */
  protected toggleChecked(node: FileNode): void {
    this.setSelection(pick(this.selection, this.order(), node.id, true, false));
  }
  protected toggleAll(): void {
    if (this.allChecked()) this.clearChecked(); else this.setSelection(everything(this.order()));
  }
  protected clearChecked(): void { this.checked.set(new Set()); this.anchor = null; this.selectedId.set(null); }
  /** A click on the empty part of the pane clears the selection, as in a file manager. */
  protected emptyClick(event: MouseEvent): void {
    const target = event.target as Element | null;
    if (target?.closest("tr, li, button, a, mat-checkbox, input")) return;
    if (!event.ctrlKey && !event.metaKey && !event.shiftKey) this.clearChecked();
    this.scroller()?.nativeElement.focus({preventScroll: true});
  }

  // --- keyboard and clipboard -------------------------------------------------------------------------
  protected readonly clipboard = signal<Clip | null>(null);
  /** The cut items, shown faded until they are pasted, as file managers show them. */
  protected readonly cutIds = computed(() => {
    const clip = this.clipboard(), scope = this.scope();
    return clip?.mode === "cut" && clip.accountId === scope?.accountId ? new Set(clip.nodes.map(node => node.id)) : new Set<string>();
  });
  private readonly scroller = viewChild<ElementRef<HTMLElement>>("scroller");
  /**
   * The file manager keys, while focus is in the pane and not in a text field or a menu: arrows (Shift to
   * extend), Home/End, Enter to open, Ctrl/Cmd+A, Escape, Delete, F2, and Ctrl/Cmd+X, C and V.
   */
  protected paneKey(event: KeyboardEvent): void {
    const target = event.target as HTMLElement | null;
    if (target?.closest("input, textarea, [contenteditable], .mat-mdc-menu-panel") || this.sharedView()) return;
    const mod = event.ctrlKey || event.metaKey, key = event.key;
    const nodes = this.checkedNodes();
    const move = (by: number) => {
      event.preventDefault();
      this.setSelection(step(this.selection, this.order(), by, event.shiftKey));
      this.focusLead();
    };
    const vertical = (down: boolean) => {
      if (this.view() !== "grid") return move(down ? 1 : -1);
      event.preventDefault();
      const id = this.tileBelow(down);
      if (id) { this.setSelection(pick(this.selection, this.order(), id, false, event.shiftKey)); this.focusLead(); }
    };
    if (!mod && !event.altKey) {
      switch (key) {
        case "ArrowDown": return vertical(true);
        case "ArrowUp": return vertical(false);
        case "ArrowRight": if (this.view() === "grid") return move(1); return;
        case "ArrowLeft": if (this.view() === "grid") return move(-1); return;
        case "Home": return move(-Infinity);
        case "End": return move(Infinity);
        case "Escape": if (this.checked().size) { event.preventDefault(); this.clearChecked(); } return;
        case "Delete": if (nodes.length && this.folderAllowsUpload() && !this.busy()) { event.preventDefault(); void this.destroyChecked(); } return;
        case "F2": if (nodes.length === 1 && this.folderAllowsUpload()) { event.preventDefault(); void this.rename(nodes[0]); } return;
        case "ContextMenu": return this.keyMenu(event);
        case "F10": if (event.shiftKey) this.keyMenu(event); return;
      }
      return;
    }
    if (!mod || event.altKey) return;
    // Finder deletes with Cmd+Backspace.
    if (key === "Backspace" && event.metaKey && nodes.length && this.folderAllowsUpload() && !this.busy()) { event.preventDefault(); void this.destroyChecked(); return; }
    switch (key.toLowerCase()) {
      case "a": event.preventDefault(); this.setSelection(everything(this.order())); return;
      case "c": case "x":
        if (nodes.length) { event.preventDefault(); this.toClipboard(key.toLowerCase() === "x" ? "cut" : "copy", nodes); }
        return;
      case "v": if (this.clipboard()) { event.preventDefault(); void this.paste(); } return;
    }
  }
  /**
   * The grid's Up and Down, read from the layout as a file manager does: the tile in the next row up or
   * down nearest the lead's column, across the folders and files sections; none past the first or last row.
   * With no lead, Down starts at the first tile and Up at the last.
   */
  private tileBelow(down: boolean): string | null {
    const tiles = [...(this.scroller()?.nativeElement.querySelectorAll<HTMLElement>("li [data-node]") ?? [])]
      .map(element => ({id: element.dataset["node"]!, box: element.closest("li")!.getBoundingClientRect()}));
    const lead = tiles.find(tile => tile.id === this.selectedId());
    if (!lead) return (down ? tiles[0] : tiles.at(-1))?.id ?? null;
    const middle = (box: DOMRect) => box.left + box.width / 2;
    const row = tiles.filter(tile => down ? tile.box.top >= lead.box.bottom - 1 : tile.box.bottom <= lead.box.top + 1);
    if (!row.length) return null;
    const edge = down ? Math.min(...row.map(tile => tile.box.top)) : Math.max(...row.map(tile => tile.box.top));
    return row.filter(tile => tile.box.top === edge)
      .reduce((best, tile) => Math.abs(middle(tile.box) - middle(lead.box)) < Math.abs(middle(best.box) - middle(lead.box)) ? tile : best).id;
  }
  /** Moves focus to the lead's row or tile and brings it into view, so the keyboard and the screen agree. */
  private focusLead(): void {
    const lead = this.selectedId();
    const item = lead ? this.scroller()?.nativeElement.querySelector<HTMLElement>(`[data-node="${CSS.escape(lead)}"]`) : null;
    item?.focus({preventScroll: true});
    item?.scrollIntoView({block: "nearest"});
  }
  /**
   * Pastes the clipboard into the open folder. A copy may go to any Account the user can write to; a cut
   * moves within its own Account only (FileNode has no move between Accounts), then the clipboard empties.
   */
  protected async paste(): Promise<void> {
    const clip = this.clipboard(), scope = this.scope();
    if (!clip || !scope || this.busy()) return;
    if (clip.connectionId !== scope.connectionId) { this.clipboard.set(null); return; }
    const say = (text: string) => { this.snackBar.open(text, "Dismiss", {duration: 6000}); };
    if (!this.folderAllowsUpload()) return say("You cannot add items here.");
    const target = this.folderId() ?? ROOT, trail = [ROOT, ...this.path().map(node => node.id)];
    if (target === ROOT ? this.fileCapability(scope.accountId)?.mayCreateTopLevelFileNode === false
      : this.path().at(-1)?.myRights?.["mayAddChildren"] === false) return say("You cannot add items to this folder.");
    const source: Scope = {connectionId: clip.connectionId, accountId: clip.accountId, readOnly: true};
    if (clip.mode === "cut") {
      if (clip.accountId !== scope.accountId) return say("Items can only be moved within their account. Copy them instead.");
      const problem = moveBlocked(target, trail, clip.nodes, clip.from);
      if (problem) return say(problem);
      this.clipboard.set(null);
      const moved = await this.place("move", source, clip.from, clip.nodes, scope.accountId, target);
      // What could not be moved stays cut, so the user can paste it elsewhere or try again.
      const left = clip.nodes.filter(node => !moved.includes(node.id));
      if (left.length && !this.clipboard()) this.clipboard.set({...clip, nodes: left});
      return;
    }
    const problem = copyBlocked(target, trail, clip.nodes, clip.accountId === scope.accountId);
    if (problem) return say(problem);
    await this.place("copy", source, clip.from, clip.nodes, scope.accountId, target);
  }
  /** Puts items on the clipboard; a cut stays faded until it is pasted. */
  protected toClipboard(mode: Clip["mode"], nodes: readonly FileNode[] = this.checkedNodes()): void {
    const scope = this.scope();
    if (!nodes.length || !scope) return;
    this.clipboard.set({mode, connectionId: scope.connectionId, accountId: scope.accountId, from: this.folderId() ?? ROOT, nodes});
    const items = `${nodes.length} ${nodes.length === 1 ? "item" : "items"}`;
    this.snackBar.open(`${mode === "cut" ? "Cut" : "Copied"} ${items}. Open a folder and paste.`, undefined, {duration: 2500});
  }
  /**
   * Moves or copies items into a folder (paste and drop). When that folder is the open one, what arrived is
   * selected and focused afterwards, as a file manager does; otherwise focus stays in the list.
   */
  private async place(kind: "move" | "copy", source: Scope, from: string, nodes: readonly FileNode[], accountId: string, target: string): Promise<string[]> {
    const before = this.selection;
    const arrived = kind === "move"
      ? await this.batch("Moved", nodes, node => ({kind: "move", nodeId: node.id, parentId: target === ROOT ? null : target}), "notUpdated")
      : await this.copyNodes(source, nodes, accountId, target);
    if (kind === "move") for (const folder of [from, target]) if (this.listed().has(folder)) void this.listFolders(folder);
    // A folder that had no subfolders may have one now (and the source may have lost its last one).
    void this.askSubfolders(accountId, [target, ...(kind === "move" ? [from] : [])], true);
    const shown = this.scope()?.accountId === accountId && (this.folderId() ?? ROOT) === target
      ? this.order().filter(id => arrived.includes(id)) : [];
    if (shown.length) { this.setSelection({ids: new Set(shown), anchor: shown[0], lead: shown[0]}); this.focusLead(); return arrived; }
    // Copied elsewhere: the originals stay selected, as in a file manager (a failed copy keeps its own mark).
    if (kind === "copy" && !this.checked().size && (this.folderId() ?? ROOT) === from) this.setSelection(before);
    this.scroller()?.nativeElement.focus({preventScroll: true});
    return arrived;
  }

  // --- context menu ---------------------------------------------------------------------------------
  /**
   * The right-click menu, at the pointer: an item not in the selection is selected alone first, as in a file
   * manager; several selected items get the selection's actions; the empty pane gets the folder's.
   */
  private readonly contextTrigger = viewChild.required("contextTrigger", {read: MatMenuTrigger});
  private readonly rowMenu = viewChild.required<MatMenu>("rowMenu");
  private readonly selectionMenu = viewChild.required<MatMenu>("selectionMenu");
  private readonly paneMenu = viewChild.required<MatMenu>("paneMenu");
  protected readonly contextAt = signal({x: 0, y: 0});
  protected contextMenu(event: MouseEvent): void {
    if (this.sharedView()) return;
    event.preventDefault();
    const id = this.itemAt(event.target);
    const node = id ? this.nodes().find(item => item.id === id) : undefined;
    if (node && !this.checked().has(node.id)) this.pickItem(node);
    this.openContext(event.clientX, event.clientY, node);
  }
  /** The menu key or Shift+F10 opens the same menu at the lead item, or at the pane's corner. */
  private keyMenu(event: KeyboardEvent): void {
    event.preventDefault();
    const lead = this.selectedId(), node = this.checked().has(lead ?? "") ? this.nodes().find(item => item.id === lead) : undefined;
    const box = (node ? this.scroller()?.nativeElement.querySelector(`[data-node="${CSS.escape(node.id)}"]`) : this.scroller()?.nativeElement)
      ?.getBoundingClientRect();
    this.openContext((box?.left ?? 0) + 24, (box?.top ?? 0) + (box?.height ?? 0) / 2, node);
  }
  private openContext(x: number, y: number, node: FileNode | undefined): void {
    const trigger = this.contextTrigger();
    trigger.closeMenu();
    this.contextAt.set({x, y});
    trigger.menu = !node ? this.paneMenu() : this.checked().size > 1 ? this.selectionMenu() : this.rowMenu();
    trigger.menuData = {node};
    // The anchor cannot hold focus; on close it returns to the item (or the list) unless an action moved it.
    trigger.restoreFocus = false;
    trigger.menuClosed.pipe(take(1)).subscribe(() => setTimeout(() => {
      // Still on the closing panel, or already on the page body: nothing else took focus.
      const at = document.activeElement;
      if ((at && at !== document.body && !at.closest(".cdk-overlay-container")) || this.dialog.openDialogs.length) return;
      if (this.checked().has(this.selectedId() ?? "")) this.focusLead(); else this.scroller()?.nativeElement.focus({preventScroll: true});
    }));
    // The anchor moves first, so the menu opens at the new place.
    setTimeout(() => trigger.openMenu());
  }
  /** The item id under an event target, from its row or tile (whichever view is showing). */
  private itemAt(target: EventTarget | null): string | null {
    return (target as Element | null)?.closest("tr, li")?.querySelector<HTMLElement>("[data-node]")?.dataset["node"] ?? null;
  }

  // --- drag and drop --------------------------------------------------------------------------------
  /**
   * Dragging items onto a folder: a row or tile in the list, a folder in the navigation trees, or a crumb,
   * each marked `data-drop-folder` and `data-drop-account`. Pointer events, not HTML5 drag and drop: the
   * window's native file drop (uploads) takes HTML5 drag events away from the page on Windows.
   */
  protected readonly dragging = signal<{nodes: readonly FileNode[]; accountId: string; from: string; x: number; y: number;
    label: string; aim: "none" | "ok" | "refused"} | null>(null);
  /** The press that may become a drag: only its pointer counts, and the pressed element holds the capture. */
  private press: {x: number; y: number; id: string; pointerId: number; element: Element} | null = null;
  private dropAt: HTMLElement | null = null;
  protected pressItem(event: PointerEvent): void {
    if (event.button !== 0 || this.busy() || (event.target as Element).closest("mat-checkbox, .mat-mdc-icon-button, input")) return;
    const id = this.itemAt(event.target);
    this.press = id ? {x: event.clientX, y: event.clientY, id, pointerId: event.pointerId, element: event.target as Element} : null;
  }
  private dragMove(event: PointerEvent): void {
    const scope = this.scope();
    if (!this.press || !scope || event.pointerId !== this.press.pointerId) return;
    // The button came up where no pointerup reached the page: the drag is over, and nothing is dropped.
    if (!(event.buttons & 1)) { void this.dragEnd(null); return; }
    if (!this.dragging()) {
      if (!startsDrag(event.clientX - this.press.x, event.clientY - this.press.y)) return;
      const node = this.nodes().find(item => item.id === this.press!.id);
      if (!node) { this.press = null; return; }
      if (!this.checked().has(node.id)) this.pickItem(node);
      document.body.classList.add("files-dragging");
      // Capture keeps the pointerup (and a lost capture) coming to the page when the button is released outside it.
      try { this.press.element.setPointerCapture(event.pointerId); } catch { /* the element left the page; moves still arrive */ }
      this.dragging.set({nodes: this.checkedNodes(), accountId: scope.accountId, from: this.folderId() ?? ROOT,
        x: event.clientX, y: event.clientY, label: "", aim: "none"});
    }
    this.aim(event.clientX, event.clientY, event.ctrlKey || event.altKey);
  }
  /** Finds the folder under the pointer and says what a drop there would do. */
  private aim(x: number, y: number, copyKey: boolean): void {
    const drag = this.dragging();
    if (!drag) return;
    const found = document.elementFromPoint(x, y)?.closest<HTMLElement>("[data-drop-folder]") ?? null;
    if (found !== this.dropAt) { this.dropAt?.classList.remove("files-drop-over"); this.dropAt = found; }
    this.hoverOpen(found); this.edgeScroll(x, y, () => { const now = this.dragging(); if (now) this.aim(now.x, now.y, copyKey); });
    const items = `${drag.nodes.length} ${drag.nodes.length === 1 ? "item" : "items"}`;
    const plan = found ? this.planFor(found, copyKey, drag) : null;
    found?.classList.toggle("files-drop-over", plan?.kind === "move" || plan?.kind === "copy");
    const label = !plan ? items : plan.kind === "none" ? plan.reason
      : `${plan.kind === "move" ? "Move" : "Copy"} ${items} to ${found!.dataset["dropName"] || "this folder"}`;
    this.dragging.set({...drag, x, y, label, aim: !plan ? "none" : plan.kind === "none" ? "refused" : "ok"});
  }
  /** A collapsed tree folder the drag rests on opens after a moment, as in Drive and Explorer. */
  private hoverRow: Element | null = null;
  private hoverTimer: ReturnType<typeof setTimeout> | undefined;
  private hoverOpen(target: Element | null): void {
    const row = target?.closest("mat-tree-node") ?? null;
    if (row === this.hoverRow) return;
    clearTimeout(this.hoverTimer);
    this.hoverRow = row;
    if (row?.getAttribute("aria-expanded") === "false") {
      this.hoverTimer = setTimeout(() => { if (this.hoverRow === row) row.querySelector<HTMLElement>("button.toggle")?.click(); }, HOVER_OPEN_MS);
    }
  }
  /** Near the top or bottom edge of a scrolling list or tree, a drag scrolls it, faster the closer it gets. */
  private edge: {element: Element; step: number; timer: ReturnType<typeof setInterval>; after: () => void} | null = null;
  private edgeScroll(x: number, y: number, after: () => void): void {
    let element = document.elementFromPoint(x, y), step = 0;
    for (; element && element !== document.body; element = element.parentElement) {
      const style = getComputedStyle(element);
      if (!/(auto|scroll)/.test(style.overflowY) || element.scrollHeight <= element.clientHeight) continue;
      const box = element.getBoundingClientRect(), zone = Math.min(EDGE_ZONE, box.height / 4);
      if (y < box.top + zone) step = -Math.ceil((box.top + zone - y) / zone * EDGE_SPEED);
      else if (y > box.bottom - zone) step = Math.ceil((y - (box.bottom - zone)) / zone * EDGE_SPEED);
      break;
    }
    if (!element || !step) { this.stopEdge(); return; }
    if (this.edge?.element === element) { this.edge.step = step; this.edge.after = after; return; }
    this.stopEdge();
    const edge = {element, step, after, timer: setInterval(() => { edge.element.scrollTop += edge.step; edge.after(); }, 16)};
    this.edge = edge;
  }
  private stopEdge(): void {
    if (this.edge) clearInterval(this.edge.timer);
    this.edge = null;
  }
  private endHover(): void {
    clearTimeout(this.hoverTimer); this.hoverRow = null; this.stopEdge();
    this.dropAt?.classList.remove("files-drop-over"); this.dropAt = null;
  }
  /** The folder an OS file drop is aimed at, when it is one the user can upload into. */
  private nativeDrop: {scope: Scope; parentId: string | null} | "refused" | null = null;
  private nativeDrag(event: {kind: "over" | "leave" | "drop"; x?: number; y?: number}): void {
    if (event.kind === "leave" || event.x === undefined || event.y === undefined) { this.endHover(); return; }
    const found = document.elementFromPoint(event.x, event.y)?.closest<HTMLElement>("[data-drop-folder]") ?? null;
    const target = found ? this.dropTarget(found) : null, connectionId = this.scope()?.connectionId;
    const usable = !!target?.writable && connectionId !== undefined;
    if (event.kind === "drop") {
      this.endHover();
      this.nativeDrop = usable ? {scope: {connectionId: connectionId!, accountId: target!.accountId, readOnly: false},
        parentId: target!.folderId === ROOT ? null : target!.folderId} : found ? "refused" : null;
      return;
    }
    if (found !== this.dropAt) { this.dropAt?.classList.remove("files-drop-over"); this.dropAt = found; }
    found?.classList.toggle("files-drop-over", usable);
    this.hoverOpen(found); this.edgeScroll(event.x, event.y, () => undefined);
  }
  /** What a folder element stands for: its Account, id, path in the trees, and whether it takes new items. */
  private dropTarget(element: HTMLElement) {
    const accountId = element.dataset["dropAccount"]!, folderId = element.dataset["dropFolder"]!;
    const {own, shared, accounts} = this.nav();
    const trail = navTrail([...own, ...shared, ...accounts], accountId, folderId)
      ?? (accountId === this.scope()?.accountId && this.nodes().some(node => node.id === folderId)
        ? [ROOT, ...this.path().map(node => node.id), folderId] : null);
    const account = this.fileAccounts().find(item => item.id === accountId);
    // Folder ids are only unique within an Account: the open folder's items count only for the open Account.
    const open = accountId === this.scope()?.accountId ? [...this.nodes(), ...this.path()] : [];
    const known = [...open, ...[...(this.listedBy().get(accountId)?.values() ?? [])].flat()].find(node => node.id === folderId);
    const writable = !!account && !account.isReadOnly && (folderId === ROOT
      ? this.fileCapability(accountId)?.mayCreateTopLevelFileNode !== false : known?.myRights?.["mayAddChildren"] !== false);
    return {accountId, folderId, trail, writable};
  }
  private planFor(element: HTMLElement, copyKey: boolean, drag: {accountId: string; from: string; nodes: readonly FileNode[]}) {
    return dropPlan(drag, this.dropTarget(element), copyKey);
  }
  /**
   * Ends the press or the drag. A drop goes where the pointer was released, found again from the pointerup's
   * own position (not the last folder a move pointed at); `null` cancels.
   */
  private async dragEnd(event: PointerEvent | null): Promise<void> {
    if (event && this.press && event.pointerId !== this.press.pointerId) return;
    const drag = this.dragging(), pressed = this.press;
    this.press = null;
    this.endHover();
    if (pressed?.element.hasPointerCapture?.(pressed.pointerId)) pressed.element.releasePointerCapture(pressed.pointerId);
    document.body.classList.remove("files-dragging");
    if (!drag) return;
    this.dragging.set(null);
    // The click that ends a drag is not a click on what is under it.
    const swallow = (click: Event) => { click.stopPropagation(); click.preventDefault(); };
    document.addEventListener("click", swallow, {capture: true, once: true});
    setTimeout(() => document.removeEventListener("click", swallow, {capture: true}));
    const scope = this.scope();
    const at = event ? document.elementFromPoint(event.clientX, event.clientY)?.closest<HTMLElement>("[data-drop-folder]") : null;
    if (!event || !at || !scope) return;
    const plan = this.planFor(at, event.ctrlKey || event.altKey, drag);
    if (plan.kind === "none") { this.snackBar.open(plan.reason, "Dismiss", {duration: 4000}); return; }
    await this.place(plan.kind, scope, drag.from, drag.nodes, at.dataset["dropAccount"]!, at.dataset["dropFolder"]!);
  }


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
    const accountId = this.scope()?.accountId, copy = this.isCopy(), {own, shared, accounts} = this.nav();
    const writable = new Set(this.copyAccounts().map(account => account.id));
    return [...own, ...shared, ...accounts].filter(root => copy ? writable.has(root.accountId) : root.accountId === accountId);
  });
  protected readonly pickerActive = (node: NavNode) => node.kind !== "more"
    && node.accountId === this.destinationAccount() && node.id === this.moveTarget();
  protected pickTarget(node: NavNode): void {
    if (node.kind === "more") return;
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
  /**
   * A listed folder has a toggle when it holds subfolders. One not listed yet asks the server first
   * (files_subfolders, the nodeType filter of draft-ietf-jmap-filenode-22 §3.6.1): no toggle when it says none,
   * a toggle when it says some or cannot say, so expanding it still lists it.
   */
  protected readonly expandable = (node: NavNode) => node.children !== null ? node.children.length > 0
    : node.kind !== "more" && this.subfoldersBy().get(node.accountId)?.get(node.id) !== false;
  /** Which folders hold a subfolder, by Account and folder id (ROOT for the top level), as the server answered. */
  private readonly subfoldersBy = signal<ReadonlyMap<string, ReadonlyMap<string, boolean>>>(new Map());
  /** Asks about folders not listed and not asked yet, or again about `fresh` ones that may have changed. */
  private async askSubfolders(accountId: string, ids: readonly string[], fresh = false): Promise<void> {
    const connectionId = this.connection.connected()?.id, known = this.subfoldersBy().get(accountId), listed = this.listedBy().get(accountId);
    const ask = [...new Set(ids)].filter(id => fresh || (!known?.has(id) && !listed?.has(id)));
    if (connectionId === undefined || !ask.length) return;
    let answers: (boolean | null)[];
    try { answers = await invoke<(boolean | null)[]>("files_subfolders", {connectionId, accountId, parentIds: ask}); }
    catch { return; } // Unknown stays a toggle; expanding lists the folder.
    if (connectionId !== this.connection.connected()?.id) return;
    const next = new Map(this.subfoldersBy().get(accountId) ?? []);
    ask.forEach((id, i) => { const answer = answers[i]; if (typeof answer === "boolean") next.set(id, answer); else next.delete(id); });
    this.subfoldersBy.set(new Map(this.subfoldersBy()).set(accountId, next));
  }
  /**
   * Leading space in the navigation trees: an Account root's icon sits at 16px and its first folders' toggles
   * are centred under that icon (the toggle is the indent), each deeper level 16px more. Shared folders are
   * roots of their own and start at the edge.
   */
  protected readonly indent = (node: NavNode, level: number) =>
    node.kind === "account" ? 16 : node.share ? 4 + level * 16 : 10 + Math.max(0, level - 1) * 16;
  protected readonly activeFolder = computed(() => this.folderId() ?? ROOT);
  private readonly ownTree = viewChild<MatTree<NavNode, string>>("ownTree");
  private readonly shareTree = viewChild<MatTree<NavNode, string>>("shareTree");
  private readonly accountTree = viewChild<MatTree<NavNode, string>>("accountTree");

  /**
   * The navigation sections (BRIEF-FILES-GUI-COVERAGE.md §4b, M3 navigation drawer sections): the user's own
   * Accounts ("My files" for the FileNode primary, the Account name for the rest), then "Shared with me"
   * with the confirmed shared folders, then "Accounts" with every other Account. Fixed: opening a folder
   * only moves the highlight, every root keeps its own expansion, and nothing moves when a folder empties.
   */
  protected readonly nav = computed(() => {
    const tag = (folder: FolderNode, accountId: string, share = false): NavNode => ({...folder, accountId, share,
      kind: folder.more !== undefined ? "more" : "folder", children: folder.children?.map(child => tag(child, accountId, share)) ?? null});
    const listed = (accountId: string) => this.listedBy().get(accountId) ?? new Map<string, readonly FileNode[]>();
    const partial = (accountId: string) => this.partialBy().get(accountId) ?? new Set<string>();
    const accountRoot = (accountId: string, label: string, own: boolean): NavNode => ({
      ...tag(folderTree(listed(accountId), partial(accountId)), accountId), kind: "account", label, own});
    return {
      own: this.own().map(account => accountRoot(account.id, account.id === this.home()?.id ? "My files" : this.accountName(account.id), true)),
      shared: this.sharedFolders().map(({node, accountId, owner}) =>
        ({...tag(folderBranch(listed(accountId), partial(accountId), node), accountId, true), owner})),
      accounts: this.others().map(account => accountRoot(account.id, this.accountName(account.id), false)),
    };
  });
  protected readonly navChildren = (node: NavNode) => node.children ?? [];
  /** Hover text: the folder's name, or for an Account root the Account's own name ("My files" says only which one is home). */
  protected readonly navTitle = (node: NavNode) => node.kind === "more" ? "Some folders are not shown here. Open the folder to see all of it."
    : node.kind === "account" ? this.accountName(node.accountId)
    : (node.node?.name ?? node.label ?? "") + (node.owner ? ` — shared by ${node.owner}` : "");
  protected readonly navKey = (node: NavNode) => JSON.stringify([this.connection.connected()?.id, node.share ? SHARED : "", node.accountId, node.id]);
  protected readonly trackNav = (_: number, node: NavNode) => this.navKey(node);
  /** The open folder's row: in the shortcut when the crumbs go through "Shared with me", else in its Account's tree. */
  protected readonly navActive = (node: NavNode) => !this.sharedView() && node.kind !== "more" && !!node.share === !!this.shareTrail()
    && node.accountId === this.scope()?.accountId && node.id === this.activeFolder();
  protected openNav(node: NavNode): void {
    this.drawer.set(false);
    const folder = node.more ?? node.id;
    void this.router.navigate([], {relativeTo: this.route, queryParams: this.at(folder === ROOT ? null : folder, node.accountId)});
  }
  protected listNav(node: NavNode): void {
    const connectionId = this.connection.connected()?.id;
    if (connectionId === undefined || node.kind === "more") return;
    void this.listFolders(node.id, {connectionId, accountId: node.accountId, readOnly: false});
  }

  // --- details ------------------------------------------------------------------------------------
  /** The side sheet with the selected item's details; closed until asked for, like the filter sheet. */
  protected readonly detailsOpen = signal(false);
  protected readonly selectedId = signal<string | null>(null);
  protected readonly selected = computed(() => this.nodes().find(node => node.id === this.selectedId()) ?? null);
  /** With nothing selected the sheet describes the open folder; at the root, the root itself (null). */
  protected readonly detail = computed(() => this.selected() ?? this.path().at(-1) ?? null);
  /** The folders that hold the described items, root first. */
  protected readonly location = computed(() => {
    const trail = ["Files", ...this.path().map(node => node.name)];
    return this.selected() || this.checkedNodes().length > 1 ? trail : trail.slice(0, -1);
  });
  /** What several selected items add up to (folder sizes are not known, so only files count bytes). */
  protected readonly selectionSummary = computed(() => {
    const nodes = this.checkedNodes(), files = nodes.filter(node => !isFolder(node));
    return {folders: nodes.length - files.length, files: files.length, bytes: files.reduce((sum, node) => sum + (node.size ?? 0), 0)};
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
      // Not on a connection without files: the shell is sending it to its own default screen, and this
      // navigation would cancel that one (as on /mail, measured 2026-12-29).
      if (account && this.connection.connected() && untracked(() => this.connection.supports(FILENODE))
        && !this.fileAccounts().some(item => item.id === account)) {
        void this.router.navigate([], {relativeTo: this.route, queryParams: {}, replaceUrl: true});
      }
    });
    effect(() => {
      const scope = this.scope(), folder = this.folderId();
      untracked(() => { this.lightboxRef?.close(); this.thumbQueue.clear(); this.clearChecked(); void this.load(scope, folder); });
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
    // A new connection starts new trees, and each other Account's confirmed shares are looked for again.
    effect(() => {
      const connectionId = this.connection.connected()?.id, accounts = this.others();
      untracked(() => {
        this.listedBy.set(new Map()); this.partialBy.set(new Map()); this.subfoldersBy.set(new Map());
        this.listing.clear(); this.opened.clear(); this.clipboard.set(null);
        this.shares.set(new Map(accounts.map(account => [account.id, "loading" as const])));
        this.owners.set([]);
        if (connectionId === undefined) return;
        if (accounts.length) void invoke<Owner[]>("files_owners", {connectionId}).then(
          owners => { if (connectionId === this.connection.connected()?.id) this.owners.set(owners); }, () => undefined);
        for (const account of this.own()) void this.listFolders(ROOT, {connectionId, accountId: account.id, readOnly: account.isReadOnly});
        for (const account of accounts) void this.loadShares(connectionId, account.id);
      });
    });
    // A new Account or folder drops what was read for the old one's files.
    effect(() => {
      this.scope();
      untracked(() => { this.thumbQueue.clear(); this.thumbs.set(new Map()); this.previews.set(new Map()); this.usages.set(new Map()); });
    });
    // The open folder is never hidden inside a collapsed one: expand the rows above it, listing any that
    // were not listed yet. "My files" opens once by itself; after that the user's expansion stands.
    effect(() => {
      const trees = [this.ownTree(), this.shareTree(), this.accountTree()], nav = this.nav(), scope = this.scope();
      const path = this.path(), trail = this.shareTrail();
      untracked(() => {
        if (!scope) return;
        const connectionId = scope.connectionId, keys = new Set<string>();
        const home = nav.own.find(root => root.accountId === this.home()?.id);
        // Counted as opened only once its tree is there and its folders are listed: the tree drops the
        // expansion of a row that has no children yet.
        if (home && trees[0] && home.children !== null && !this.opened.has(this.navKey(home))) { this.opened.add(this.navKey(home)); keys.add(this.navKey(home)); }
        if (trail) for (const node of trail.slice(0, -1)) keys.add(JSON.stringify([connectionId, SHARED, scope.accountId, node.id]));
        else for (const id of [ROOT, ...path.slice(0, -1).map(node => node.id)]) keys.add(JSON.stringify([connectionId, "", scope.accountId, id]));
        [nav.own, nav.shared, nav.accounts].forEach((roots, index) => this.expandKeys(trees[index], roots, keys));
      });
    });
    // The window's native drop registers files for upload; this screen takes them into the open folder.
    const unlisten = listen<QueueFile[]>("compose-files-dropped", event => this.add(event.payload));
    const unlistenDrag = listen<{kind: "over" | "leave" | "drop"; x?: number; y?: number}>("native-drag", event => this.nativeDrag(event.payload));
    inject(DestroyRef).onDestroy(() => { void unlisten.then(stop => stop()); void unlistenDrag.then(stop => stop()); this.endHover(); this.release(this.queue().map(item => item.file.handle)); });
    // Changes made by another client: check on return to the window and on a timer while it is seen.
    const onFocus = () => void this.poll();
    const onVisible = () => { if (!document.hidden) void this.poll(); };
    const timer = setInterval(() => { if (!document.hidden) void this.poll(); }, POLL_MS);
    // With focus nowhere (on the page body, after a dialog or the tree's navigation) the keys still reach
    // the pane, as Drive's do; a focused control elsewhere keeps its own keys.
    const onKey = (event: KeyboardEvent) => { if (event.target === document.body && !this.dialog.openDialogs.length) this.paneKey(event); };
    document.addEventListener("keydown", onKey);
    // A drag follows the pointer anywhere in the window, and Escape or losing the pointer cancels it.
    const onMove = (event: PointerEvent) => this.dragMove(event);
    const onUp = (event: PointerEvent) => void this.dragEnd(event);
    const onCancel = (event?: PointerEvent) => { if (!event || !this.press || event.pointerId === this.press.pointerId) void this.dragEnd(null); };
    const onDragKey = (event: KeyboardEvent) => {
      if (!this.dragging()) return;
      if (event.key === "Escape") { event.preventDefault(); event.stopPropagation(); void this.dragEnd(null); }
      else if (event.key === "Control" || event.key === "Alt") { const at = this.dragging()!; this.aim(at.x, at.y, event.type === "keydown"); }
    };
    document.addEventListener("pointermove", onMove);
    document.addEventListener("pointerup", onUp);
    document.addEventListener("pointercancel", onCancel);
    // Capture lost (the element went away, or the system took the pointer) or the window lost focus: cancel.
    document.addEventListener("lostpointercapture", onCancel);
    const onBlur = () => onCancel();
    window.addEventListener("blur", onBlur);
    document.addEventListener("keydown", onDragKey, {capture: true});
    document.addEventListener("keyup", onDragKey, {capture: true});
    inject(DestroyRef).onDestroy(() => {
      document.removeEventListener("keydown", onKey);
      document.removeEventListener("pointermove", onMove); document.removeEventListener("pointerup", onUp);
      document.removeEventListener("pointercancel", onCancel); document.removeEventListener("lostpointercapture", onCancel);
      window.removeEventListener("blur", onBlur);
      document.removeEventListener("keydown", onDragKey, {capture: true}); document.removeEventListener("keyup", onDragKey, {capture: true});
      document.body.classList.remove("files-dragging");
    });
    window.addEventListener("focus", onFocus);
    document.addEventListener("visibilitychange", onVisible);
    inject(DestroyRef).onDestroy(() => {
      clearInterval(timer);
      window.removeEventListener("focus", onFocus);
      document.removeEventListener("visibilitychange", onVisible);
    });
  }

  private polling = false;
  private pollAgain = false;
  /** The Account's FileNode state when the open folder was last read; `null` until a baseline is read. */
  private fileState: string | null = null;
  /**
   * Asks FileNode/changes (RFC 8620 §5.2) whether anything in the Account changed since the open
   * folder was read; if so the folder is read again, which also takes a new baseline. Renames and
   * replaced content count, unlike a queryState probe. One check at a time, none while loading.
   */
  private async poll(): Promise<void> {
    // A check asked for while one is running (focus right after a timer tick) runs once it ends: the
    // running one may have read the server before the change the user came back to see.
    if (this.polling) { this.pollAgain = true; return; }
    const scope = this.scope(), folder = this.folderId(), generation = this.generation, known = this.fileState;
    if (!scope || this.loading()) return;
    this.polling = true;
    try {
      const answer = await invoke<FileChanges>("files_changes", {...scope, sinceState: known});
      if (generation !== this.generation || known !== this.fileState) return;
      // newState is already a baseline for the re-read: a change after it shows in the listing and is
      // reported again by the next check, which costs one extra read and loses nothing. With no
      // baseline (the one taken with the listing failed) nothing says the listing is current, so it is
      // read again rather than adopting a state it may predate.
      if (known === null || answer.changed) await this.load(scope, folder, false, answer.state);
      else this.fileState = answer.state;
    } catch {
      // A failed check changes nothing on screen; the next focus, timer or manual refresh tries again.
    } finally {
      this.polling = false;
      if (this.pollAgain) { this.pollAgain = false; void this.poll(); }
    }
  }

  private async load(scope: ReturnType<FilesPage["scope"]>, folder: string | null, append = false, baseline: string | null = null): Promise<void> {
    const generation = ++this.generation;
    if (!scope) { this.nodes.set([]); return; }
    this.loading.set(true);
    this.error.set("");
    try {
      // The baseline is read before the listing, so a change made in between is reported by the next
      // poll instead of being lost.
      if (!append && baseline !== null) this.fileState = baseline;
      else if (!append) {
        const current = await invoke<FileChanges>("files_changes", {...scope, sinceState: null}).catch(() => null);
        if (generation !== this.generation) return;
        this.fileState = current?.state ?? null;
      }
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
  /** Looks for another Account's confirmed shared folders (files-model confirmedShares), listing what it walks through. */
  private async loadShares(connectionId: number, accountId: string): Promise<void> {
    const scope: Scope = {connectionId, accountId, readOnly: false};
    const read = async (parentId: string) => {
      const {items, complete} = await this.readFolders(parentId, scope);
      if (connectionId === this.connection.connected()?.id) this.setListed(parentId, items, complete, accountId);
      return items;
    };
    let result: FileNode[] | {error: string};
    try { result = await confirmedShares(await read(ROOT), read); }
    catch (error) { result = {error: String(error)}; }
    if (connectionId === this.connection.connected()?.id && this.shares().has(accountId)) {
      this.shares.update(found => new Map(found).set(accountId, result));
    }
  }
  /** Rows opened once by themselves this connection (see the expansion effect). */
  private readonly opened = new Set<string>();
  private async readFolders(id: string, scope: Scope): Promise<{items: FileNode[]; complete: boolean}> {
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
      if (holdsAllFolders(items, endsFolder(listing), sort)) return {items, complete: true};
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
    void this.askSubfolders(accountId, items.filter(isFolder).map(node => node.id));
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

  protected refresh(): Promise<void> {
    this.previews.set(new Map()); this.usages.set(new Map()); this.thumbs.set(new Map());
    // Tiles already in view see no new intersection, so ask again for them here.
    for (const [key, node] of this.inView) this.wantThumb(key, node);
    return this.load(this.scope(), this.folderId());
  }
  protected loadMore(): void { void this.load(this.scope(), this.folderId(), true); }
  /** Opens a folder, shows an image full window, and shows any other file's details. */
  protected open(node: FileNode): void {
    if (mayPreview(node)) return this.openLightbox(node);
    if (isFolder(node)) {
      // The list stays the focus inside the opened folder, so arrows and paste work there at once.
      this.scroller()?.nativeElement.focus({preventScroll: true});
      void this.router.navigate([], {relativeTo: this.route, queryParams: this.at(node.id)});
    } else this.details(node);
  }
  protected details(node: FileNode): void { this.pickItem(node); this.detailsOpen.set(true); }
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
    // An OS drop on a folder goes there; anywhere else, into the open folder.
    const aimed = this.nativeDrop, scope = this.scope();
    this.nativeDrop = null;
    const into = aimed !== "refused" ? aimed ?? (scope && !scope.readOnly ? {scope, parentId: this.folderId()} : null) : null;
    if (!files.length || !into) {
      this.release(files.map(file => file.handle));
      if (files.length && aimed === "refused") this.snackBar.open("You can't add files to that folder.", "Dismiss", {duration: 4000});
      return;
    }
    const before = this.queue().length;
    this.queue.set(enqueue(this.queue(), files, () => `u${++this.keys}`));
    for (const item of this.queue().slice(before)) {
      this.queuedTo.set(item.key, {...into});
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
    if (!name) return;
    await this.mutate({kind: "createFolder", parentId: this.folderId(), name}, "notCreated", "folder", "Folder created");
    const accountId = this.scope()?.accountId;
    if (accountId) void this.askSubfolders(accountId, [this.folderId() ?? ROOT], true);
  }
  /** Sharing is offered on the user's own writable folders whose rights do not deny it. */
  protected readonly canShare = (node: FileNode) => isFolder(node) && !this.scope()?.readOnly
    && this.own().some(account => account.id === this.scope()?.accountId) && node.myRights?.["mayShare"] !== false;
  protected async share(node: FileNode): Promise<void> {
    const scope = this.scope();
    if (!scope || !this.canShare(node)) return;
    const data: ShareDialogInput = {connectionId: scope.connectionId, accountId: scope.accountId, node};
    const ref = this.dialog.open<ShareDialogComponent, ShareDialogInput, boolean>(ShareDialogComponent, {data, width: "480px"});
    if (await ref.afterClosed().toPromise()) {
      this.snackBar.open("Sharing updated", undefined, {duration: 2500});
      this.refresh();
    }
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
    await this.copyNodes(scope, nodes, accountId, target);
  }
  /** Copies items from `scope` into a folder of `accountId` (ROOT for its top level), one request each; returns the copies' ids. */
  private async copyNodes(scope: Scope, nodes: readonly FileNode[], accountId: string, target: string): Promise<string[]> {
    const parentId = target === ROOT ? null : target;
    const failed = new Set<string>(), reasons: string[] = [], created: string[] = [];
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
          } else if (answer.kind === "copied") created.push(answer.id);
        } catch (error) {
          failed.add(node.id); reasons.push(String(error));
        }
      }
    } finally {
      this.busy.set(false);
    }
    if (sameScope(scope, this.scope())) this.checked.set(failed);
    if (this.listedBy().get(accountId)?.has(target)) void this.listFolders(target, {connectionId: scope.connectionId, accountId, readOnly: false});
    this.snackBar.open(batchReport("Copied", nodes.length, reasons), reasons.length ? "Dismiss" : undefined, {duration: reasons.length ? 8000 : 2500});
    if (this.scope()?.connectionId === scope.connectionId && this.scope()?.accountId === accountId && this.folderId() === parentId) await this.refresh();
    return created;
  }
  /** Expands the picker down to the open folder: its root (or its shared shortcut) and each folder above it. */
  private expandTo(tree: MatTree<NavNode, string> | undefined): void {
    const scope = this.scope();
    if (!scope) return;
    const connectionId = scope.connectionId, trail = this.shareTrail();
    const keys = new Set(trail ? trail.map(node => JSON.stringify([connectionId, SHARED, scope.accountId, node.id]))
      : [ROOT, ...this.path().map(node => node.id)].map(id => JSON.stringify([connectionId, "", scope.accountId, id])));
    this.expandKeys(tree, this.pickerRoots(), keys);
  }
  /** Expands the rows with these keys in a tree, listing any that were not listed yet. */
  private expandKeys(tree: MatTree<NavNode, string> | undefined, roots: readonly NavNode[], keys: ReadonlySet<string>): void {
    if (!tree) return;
    const walk = (nodes: readonly NavNode[]) => nodes.forEach(node => {
      if (keys.has(this.navKey(node))) { if (node.children === null) this.listNav(node); if (!tree.isExpanded(node)) tree.expand(node); }
      walk(node.children ?? []);
    });
    walk(roots);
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
  /**
   * Runs one mutation per item, one at a time, then reports once, keeps only the failed items checked, and
   * reads the folder again; returns the ids that succeeded.
   */
  private async batch(verb: string, nodes: readonly FileNode[], mutation: (node: FileNode) => object,
    key: "notUpdated" | "notDestroyed"): Promise<string[]> {
    const scope = this.scope();
    if (!scope) return [];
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
    await this.refresh();
    return nodes.map(node => node.id).filter(id => !failed.has(id));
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
