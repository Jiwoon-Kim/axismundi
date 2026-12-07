import { Component, ElementRef, computed, input, linkedSignal, output, resource, viewChild } from "@angular/core";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatButton } from "@angular/material/button";
import { MatProgressBar } from "@angular/material/progress-bar";
import { invoke } from "@tauri-apps/api/core";
import { type CollectionPage, type MemberView, memberId, totalLabel } from "./actor-list";
import { CollectionMoreComponent } from "./collection-more.component";
import { type CollectionOpening, type ViewMode, defaultViewMode, rowKind, viewRows } from "./collection-open";
import { collectionPager, type PagerTarget, type ReadDocument } from "./collection-pager";
import { readStatus } from "./collection-resource";

/** One member as a generic row: what it is and what it is called, nothing read beyond the page. */
function memberLabel(member: MemberView): {id: string | null; kind: string | null; label: string} {
  const id = memberId(member);
  switch (member.form) {
    case "reference": return {id, kind: null, label: member.id};
    case "link": return {id, kind: "Link", label: member.name || member.href};
    case "embedded": return {id, kind: member.view.types[0] ?? null,
      label: member.view.name || member.view.preferredUsername || member.view.id || "(no id)"};
  }
}

/**
 * A collection or collection page opened with no context (by id, from a document). Rows are generic: the entry point
 * did not say what the members are, and a URL ending in /likes is no reason to assume. Paging stays here: first and
 * next continue this list instead of opening new documents. A page that names `partOf` gets its parent read as the
 * same Actor; the header is attached only if that read succeeds, and the list stays on the page that was opened.
 */
@Component({
  selector: "app-ap-generic-collection",
  imports: [MatButton, MatProgressBar, MatButtonToggleGroup, MatButtonToggle, CollectionMoreComponent],
  template: `
    <header class="pane-header">
      <p class="meta" role="status">{{ pager.countOnly() ? pager.total() + " items. This server shows the count only." : label() }}</p>
      @if (documents().length) {
        <app-ap-collection-more [documents]="documents()" [connectionId]="target().connectionId" [viewer]="target().viewer" />
      }
    </header>
    <!-- partOf is the server's link back to the root: offered even when reading it failed; its count only once read. -->
    @if (partOf(); as root) {
      <p class="meta">Part of
        <a [href]="root" (click)="$event.preventDefault(); openResource.emit(root)">{{ parent()?.id ?? root }}</a>
        @if (parent()?.totalItems; as total) { · {{ total }} in all }
      </p>
    }
    @if (pager.prevUrl()) {
      <button matButton type="button" (click)="pager.previous()" [disabled]="pager.prevLoading()">Previous page</button>
    }
    @if (pager.prevLoading()) { <mat-progress-bar mode="indeterminate" aria-label="Loading previous page" /> }
    @if (pager.prevError(); as error) { <p class="error" role="alert">{{ readStatus(error) }}</p> }
    @if (viewMode(); as mode) {
      <mat-button-toggle-group class="view-mode" hideSingleSelectionIndicator [value]="mode"
        (change)="viewMode.set($event.value)" aria-label="View">
        <mat-button-toggle value="feed">Feed</mat-button-toggle>
        <mat-button-toggle value="activity">Activity</mat-button-toggle>
      </mat-button-toggle-group>
    }
    @if (activityRows(); as activities) {
      <ul class="members">
        @for (row of activities; track $index) {
          <li>
            <span class="kind">{{ row.type ?? "Unread" }}</span>
            @if (row.object; as object) {
              @if (object.type) { <span class="kind">{{ object.type }}</span> }
              @if (object.id; as id) {
                <a [href]="id" (click)="$event.preventDefault(); openResource.emit(id)" dir="auto">{{ object.label || id }}</a>
              } @else { <span dir="auto">{{ object.label ?? "(no id)" }}</span> }
            } @else if (row.id; as id) {
              <a [href]="id" (click)="$event.preventDefault(); openResource.emit(id)" dir="auto">{{ id }}</a>
            }
            @if (row.published; as published) { <span class="meta">{{ published }}</span> }
          </li>
        } @empty {
          @if (!pager.loading() && !pager.pageError() && !pager.countOnly()) {
            <li class="meta">{{ pager.members().length ? "No posts on the pages read so far." : "No items." }}</li>
          }
        }
      </ul>
    } @else {
    <ul class="members">
      @for (row of rows(); track $index) {
        <li>
          @if (row.kind) { <span class="kind">{{ row.kind }}</span> }
          @if (row.id; as id) {
            <a [href]="id" (click)="$event.preventDefault(); openResource.emit(id)" dir="auto">{{ row.label }}</a>
          } @else { <span dir="auto">{{ row.label }}</span> }
        </li>
      } @empty {
        @if (!pager.loading() && !pager.pageError() && !pager.countOnly()) { <li class="meta">No items.</li> }
      }
    </ul>
    }
    @if (pager.loading()) { <mat-progress-bar mode="indeterminate" aria-label="Loading collection page" /> }
    @if (pager.pageError(); as error) {
      <p class="error" role="alert">{{ readStatus(error) }}</p>
      <button matButton (click)="pager.retry()">Retry</button>
    } @else if (pager.nextUrl()) {
      <div #sentinel class="sentinel"></div>
      <button matButton (click)="pager.next()" [disabled]="pager.loading()">Next page</button>
    } @else if (pager.members().length) {
      <p class="meta">End of collection.</p>
    }
  `,
  styles: `
    :host { display: grid; grid-template-columns: minmax(0, 1fr); }
    .pane-header { display: flex; align-items: center; gap: 8px; }
    .pane-header > .meta { flex: 1; }
    .meta { color: var(--mat-sys-on-surface-variant); font: var(--mat-sys-body-small); margin: 0; overflow-wrap: anywhere; }
    .error { color: var(--mat-sys-error); font: var(--mat-sys-body-small); }
    .members { list-style: none; margin: 8px 0; padding: 0; display: grid; gap: 4px; }
    .members li { display: flex; gap: 8px; align-items: baseline; min-inline-size: 0; }
    .members a { color: var(--mat-sys-primary); overflow-wrap: anywhere; }
    .kind { font: var(--mat-sys-label-small); padding: 2px 8px; border-radius: var(--mat-sys-corner-small);
      border: 1px solid var(--mat-sys-outline-variant); color: var(--mat-sys-on-surface-variant); flex: none; }
    .sentinel { block-size: 1px; }
    .view-mode { justify-self: start; margin-block: 8px 0; }
  `,
})
export class GenericCollectionComponent {
  /** `initial`: the opened document as a page, so paging starts from it instead of reading it again. */
  readonly target = input.required<PagerTarget & {initial: CollectionPage}>();
  /**
   * The property this was opened through. It decides the rows and survives paging; a bare IRI (no role) stays
   * generic. Changing only the view mode re-renders the pages already read, with no request.
   */
  readonly opening = input<CollectionOpening>({role: null, entryPoint: "document"});
  /** A member or the parent collection, opened as a document by id. */
  readonly openResource = output<string>();

  private readonly sentinel = viewChild<ElementRef<HTMLElement>>("sentinel");
  protected readonly pager = collectionPager({target: this.target, sentinel: this.sentinel,
    initial: target => (target as PagerTarget & {initial: CollectionPage}).initial});
  protected readonly rows = computed(() => this.pager.members().map(memberLabel));
  protected readonly viewMode = linkedSignal<CollectionOpening, ViewMode | null>({source: this.opening, computation: defaultViewMode});
  /** Activity rows for an Activity collection; null for every other role, which keeps generic rows for now. */
  protected readonly activityRows = computed(() => rowKind(this.opening().role) === "activities"
    ? viewRows(this.pager.members(), this.viewMode() ?? "activity") : null);
  /** The server's count is of Activities: a feed that hides some says how many it shows, not "N posts". */
  protected readonly label = computed(() => {
    const activities = this.activityRows();
    if (activities && this.viewMode() === "feed") {
      const total = this.pager.total();
      const read = this.pager.members().length;
      return `${activities.length} posts · ${read} of ${total ?? "?"} activities read`;
    }
    return totalLabel(this.pager.total(), activities?.length ?? this.rows().length);
  });
  protected readonly readStatus = readStatus;

  /** The page's own `partOf`, when it names a collection other than what was opened. */
  protected readonly partOf = computed(() => {
    const first = this.pager.pages()[0];
    const part = first?.kind === "page" ? first.partOf : null;
    return part && part !== this.target().url ? part : null;
  });
  private readonly parentRequest = resource({
    params: () => {
      const url = this.partOf();
      return url ? {target: this.target(), url} : undefined;
    },
    loader: ({params}) => invoke<CollectionPage>("ap_collection_page", {
      connectionId: params.target.connectionId, viewer: params.target.viewer, url: params.url, locales: navigator.languages,
    }),
  });
  /** Raw menu: the parent root (once read) first, then what this list read. */
  protected readonly documents = computed((): ReadDocument[] => {
    const parent = this.parent();
    return [...(parent ? [{id: parent.id, kind: "collection" as const}] : []), ...this.pager.readDocuments()];
  });
  /** Shown only once the parent was read as this Actor; a failed read leaves the page as it is. */
  protected readonly parent = computed(() => {
    const url = this.partOf();
    if (!url || !this.parentRequest.hasValue()) return null;
    const page = this.parentRequest.value();
    return {id: page.id ?? url, totalItems: page.totalItems};
  });
}
