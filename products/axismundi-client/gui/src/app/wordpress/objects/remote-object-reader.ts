import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe } from "@angular/common";
import { ActivatedRoute, RouterLink } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { webUrl } from "../actors/actors-model";
import { errorText } from "../media/media-model";
import { WordPressSite } from "../wordpress-site";
import { objectActorName, objectIcon, objectTitle } from "./local-objects-model";
import { type RemoteObjectDetail, cacheState, cacheStateLabel } from "./remote-objects-model";

/**
 * One remote cache entry (docs/BRIEF-WP-OBJECTS.md §5): the object as this site keeps it — another server's id, its one
 * attributed Actor — and, in edit, the refresh record and the cached payload, folded. Refresh and purge are a later
 * slice; this reads only.
 */
@Component({
  selector: "app-remote-object-reader",
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatProgressBar],
  templateUrl: "./remote-object-reader.html",
  styleUrls: ["../posts/post-reader.css", "../users/user-reader.css", "../activities/activity-reader.css", "./object-reader.css"],
})
export class RemoteObjectReader {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  protected readonly listQuery = toSignal(this.route.queryParams, {requireSync: true});
  protected readonly single = computed(() => !this.site.twoPanes());
  protected readonly uuid = computed(() => this.params().get("uuid") ?? "");

  protected readonly detail = signal<RemoteObjectDetail | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly linkFailed = signal(false);
  private readonly readAt = signal(new Date());

  protected readonly object = computed(() => this.detail()?.object ?? null);
  protected readonly title = computed(() => { const item = this.object(); return item ? objectTitle(item) : ""; });
  protected readonly icon = computed(() => { const item = this.object(); return item ? objectIcon(item) : "data_object"; });
  protected readonly state = computed(() => cacheState(this.object()?.cache, this.readAt()));
  protected readonly stateLabel = cacheStateLabel;
  protected readonly human = computed(() => webUrl(this.object()?.url));
  protected readonly document = computed(() => {
    const document = this.object()?.document;
    return document === undefined ? null : JSON.stringify(document, null, 2);
  });
  protected readonly actorName = objectActorName;
  private generation = 0;

  constructor() {
    effect(() => {
      const connectionId = this.site.connectionId(), uuid = this.uuid();
      untracked(() => void this.load(connectionId, uuid));
    });
  }

  private async load(connectionId: number | null, uuid: string): Promise<void> {
    const generation = ++this.generation;
    this.detail.set(null);
    this.error.set("");
    this.linkFailed.set(false);
    if (connectionId === null || !uuid) return;
    this.loading.set(true);
    try {
      const detail = await invoke<RemoteObjectDetail>("ax_remote_object_get", {connectionId, uuid});
      if (generation !== this.generation) return;
      this.readAt.set(new Date());
      this.detail.set(detail);
    } catch (error) {
      if (generation === this.generation) this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  protected open(url: string | null | undefined): void {
    const target = webUrl(url);
    if (target) void openUrl(target).catch(() => this.linkFailed.set(true));
  }
}
