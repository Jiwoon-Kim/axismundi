import { Component, LOCALE_ID, computed, inject, input, output } from "@angular/core";
import { NgTemplateOutlet } from "@angular/common";
import { MatIconButton } from "@angular/material/button";
import { MatCheckbox } from "@angular/material/checkbox";
import { MatIcon } from "@angular/material/icon";
import { MatMenu, MatMenuTrigger } from "@angular/material/menu";
import { MatTooltip } from "@angular/material/tooltip";
import { InViewDirective } from "./in-view.directive";
import { type FileNode, type Preview, fileKind, formatBytes, isFolder, kindLabel, sharedCount, sharedLabel, shortWhen } from "./files-model";

/**
 * The open folder as tiles. Presentational: the page owns selection, the thumbnails and the queue that
 * asks for them; a card only reports whether it is in view (`watch`) and what the user did.
 */
@Component({
  selector: "app-files-grid",
  imports: [InViewDirective, NgTemplateOutlet, MatCheckbox, MatIcon, MatIconButton, MatMenuTrigger, MatTooltip],
  templateUrl: "./files-grid.html",
  styleUrl: "./files-grid.css",
})
export class FilesGridComponent {
  readonly nodes = input.required<readonly FileNode[]>();
  readonly checked = input.required<ReadonlySet<string>>();
  readonly selectedId = input.required<string | null>();
  /** Items cut to the clipboard, faded until pasted. */
  readonly cut = input<ReadonlySet<string>>(new Set());
  /** The Account the folders belong to, so a folder tile is a drop target (the page's drag and drop). */
  readonly dropAccount = input<string | null>(null);
  /** Thumbnails by `${id} ${blobId}`; a card without one shows its kind icon. */
  readonly thumbs = input.required<ReadonlyMap<string, Preview>>();
  /** The row menu, shared with the list. */
  readonly menu = input.required<MatMenu>();
  /** The scroll container whose viewport decides what is in view. */
  readonly root = input.required<Element>();
  /** Called as a card enters and leaves the view, and as it leaves on removal. */
  readonly watch = input.required<(node: FileNode) => (visible: boolean) => void>();

  /** A click, with its event so the page can read Ctrl/Cmd and Shift. */
  readonly select = output<{node: FileNode; event: MouseEvent}>();
  readonly open = output<FileNode>();
  readonly toggle = output<FileNode>();
  /** The thumbnail's <img> failed to load. */
  readonly broken = output<FileNode>();

  /** Folders, then files, each in the server's order. */
  protected readonly folders = computed(() => this.nodes().filter(isFolder));
  protected readonly files = computed(() => this.nodes().filter(node => !isFolder(node)));
  protected readonly isFolder = isFolder;
  protected readonly fileKind = fileKind;
  protected readonly kindLabel = kindLabel;
  protected readonly sharedCount = sharedCount;
  protected readonly sharedLabel = sharedLabel;
  /** Tracked by node and blobId, so new content is a new card that asks for its own thumbnail. */
  protected readonly tileKey = (node: FileNode) => `${node.id} ${node.blobId ?? ""}`;
  protected thumbOf(node: FileNode): Extract<Preview, {kind: "ready"}> | null {
    const thumb = this.thumbs().get(`${node.id} ${node.blobId}`);
    return thumb?.kind === "ready" ? thumb : null;
  }
  /** The app's locale, as the list's date pipe uses, so both views write dates the same way. */
  private readonly locale = inject(LOCALE_ID);
  protected meta(node: FileNode): string {
    return [formatBytes(node.size), shortWhen(node.modified, new Date(), this.locale)].filter(Boolean).join(" · ");
  }
}
