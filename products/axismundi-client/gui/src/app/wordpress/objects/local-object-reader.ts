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
import { type LocalObjectDetail, type ObjectActor, audienceIcon, audienceLabel, coAuthors, objectActorName, objectIcon,
  objectStatusLabel, objectTitle } from "./local-objects-model";

const PUBLIC = new Set(["https://www.w3.org/ns/activitystreams#Public", "as:Public", "Public"]);

/**
 * One local object (docs/BRIEF-WP-OBJECTS.md §4): uuid (this site's row) and id (the Object IRI) apart; the authority
 * (the outbox Actor, the only one who may Update or Delete) and the attribution set; who can read it, from its
 * addressing. In edit: the ledger record and the stored document, folded. Addressing is read from the document — the
 * server sends bto and bcc only to a user who can act as the authority, so what is not there is not shown.
 */
@Component({
  selector: "app-local-object-reader",
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatProgressBar],
  templateUrl: "./local-object-reader.html",
  styleUrls: ["../posts/post-reader.css", "../users/user-reader.css", "../activities/activity-reader.css", "./object-reader.css"],
})
export class LocalObjectReader {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  protected readonly listQuery = toSignal(this.route.queryParams, {requireSync: true});
  protected readonly single = computed(() => !this.site.twoPanes());
  protected readonly uuid = computed(() => this.params().get("uuid") ?? "");

  protected readonly detail = signal<LocalObjectDetail | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly linkFailed = signal(false);

  protected readonly object = computed(() => this.detail()?.object ?? null);
  protected readonly title = computed(() => { const item = this.object(); return item ? objectTitle(item) : ""; });
  protected readonly icon = computed(() => { const item = this.object(); return item ? objectIcon(item) : "data_object"; });
  protected readonly status = computed(() => objectStatusLabel(this.object()?.status));
  /** Null when the set lacks the authority: the ledger invariant is broken, and the screen says so instead of guessing. */
  protected readonly coAuthors = computed(() => { const item = this.object(); return item ? coAuthors(item) : []; });
  protected readonly link = computed(() => webUrl(this.object()?.link));
  protected readonly mediaUrl = computed(() => webUrl(this.object()?.media?.url));
  protected readonly document = computed(() => {
    const document = this.object()?.document;
    return document === undefined ? null : JSON.stringify(document, null, 2);
  });
  protected readonly addressing = computed(() => {
    const document = this.object()?.document as Record<string, unknown> | undefined;
    if (!document || typeof document !== "object") return [];
    return (["to", "cc", "bto", "bcc", "audience"] as const).flatMap(field => {
      const value = document[field];
      const list = (Array.isArray(value) ? value : value === undefined ? [] : [value])
        .map(entry => typeof entry === "string" ? entry : (entry as {id?: unknown})?.id)
        .filter((entry): entry is string => typeof entry === "string");
      return list.length ? [{label: field === "audience" ? "Audience" : field[0].toUpperCase() + field.slice(1), list}] : [];
    });
  });
  protected readonly actorName = objectActorName;
  protected readonly audienceLabel = audienceLabel;
  protected readonly audienceIcon = audienceIcon;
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
      const detail = await invoke<LocalObjectDetail>("ax_local_object_get", {connectionId, uuid});
      if (generation === this.generation) this.detail.set(detail);
    } catch (error) {
      if (generation === this.generation) this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  protected publicAddress(value: string): boolean { return PUBLIC.has(value); }
  protected actorLink(actor: ObjectActor): string[] | null { return actor.uuid ? ["/wordpress/actors", actor.uuid] : null; }

  protected open(url: string | null | undefined): void {
    const target = webUrl(url);
    if (target) void openUrl(target).catch(() => this.linkFailed.set(true));
  }
}
