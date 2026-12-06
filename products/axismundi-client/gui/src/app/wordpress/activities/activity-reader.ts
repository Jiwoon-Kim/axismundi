import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe } from "@angular/common";
import { ActivatedRoute, RouterLink } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { type ActorDetail, actorHandle, webUrl } from "../actors/actors-model";
import { errorText } from "../media/media-model";
import { WordPressSite } from "../wordpress-site";
import { type ActivityDetail, activityActorName, activityVerb, objectLabel, statusLabel } from "./activities-model";

/** Collections listed by name in the detail; the rest are counted. */
const SHOWN = 20;

/**
 * One Activity ledger row (docs/BRIEF-WP-ACTIVITIES.md): uuid (this site's row), id (the Activity IRI) and origin
 * apart; who did what to what; and in edit, the collections it sits in for this session, its addressing (bto and bcc
 * only when this session may act as the Activity's actor) and the immutable payload, folded. The Actor opens in the Actors ledger when it has a row there;
 * the Activity and its object open on the ActivityPub route by id.
 */
@Component({
  selector: "app-activity-reader",
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatProgressBar, ContactAvatar],
  templateUrl: "./activity-reader.html",
  styleUrls: ["../posts/post-reader.css", "../users/user-reader.css", "./activity-reader.css"],
})
export class ActivityReader {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  protected readonly listQuery = toSignal(this.route.queryParams, {requireSync: true});
  protected readonly single = computed(() => !this.site.twoPanes());
  protected readonly uuid = computed(() => this.params().get("uuid") ?? "");

  protected readonly detail = signal<ActivityDetail | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly linkFailed = signal(false);

  protected readonly activity = computed(() => this.detail()?.activity ?? null);
  protected readonly actorName = computed(() => { const item = this.activity(); return item ? activityActorName(item.actor) : ""; });
  protected readonly verb = computed(() => activityVerb(this.activity()?.type ?? ""));
  protected readonly object = computed(() => { const item = this.activity(); return item ? objectLabel(item) : null; });
  protected readonly icon = computed(() => webUrl(this.activity()?.actor.icon));
  protected readonly status = computed(() => statusLabel(this.activity()?.status));
  /** Names for the collections' Actors, read from the Actors ledger once per detail (a row has few). */
  private readonly collectionActors = signal<ReadonlyMap<string, string>>(new Map());
  /**
   * Each collection the row sits in for this session, once, with its Actor: an outbox and inboxes may be several
   * Actors'. A shared-inbox delivery may put one row in thousands of inboxes, so only the first SHOWN are listed.
   */
  private readonly allCollections = computed(() => {
    const seen = new Set<string>(), names = this.collectionActors();
    return (this.activity()?.collections ?? []).flatMap(entry => {
      const key = `${entry.actor}:${entry.kind}`;
      if (seen.has(key)) return [];
      seen.add(key);
      return [{kind: entry.kind === "inbox" ? "Inbox" : "Outbox", actor: entry.actor, name: names.get(entry.actor) ?? null,
        via: entry.received_via ?? null}];
    });
  });
  protected readonly collections = computed(() => this.allCollections().slice(0, SHOWN));
  /** The server lists the first twenty and counts all of them: the rest are "N more". */
  protected readonly moreCollections = computed(() => {
    const counts = this.activity()?.collection_counts;
    const total = counts ? counts.outbox + counts.inbox : this.allCollections().length;
    return Math.max(0, total - this.collections().length);
  });
  protected readonly link = computed(() => webUrl(this.activity()?.link));
  protected readonly payload = computed(() => {
    const payload = this.activity()?.payload;
    return payload === undefined ? null : JSON.stringify(payload, null, 2);
  });
  protected readonly addressing = computed(() => {
    const audience = this.activity()?.audience;
    if (!audience) return [];
    return ([["To", audience.to], ["Cc", audience.cc], ["Bto", audience.bto], ["Bcc", audience.bcc], ["Audience", audience.audience]] as const)
      .filter(([, list]) => list && list.length).map(([label, list]) => ({label, list: list!}));
  });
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
    this.collectionActors.set(new Map());
    if (connectionId === null || !uuid) return;
    this.loading.set(true);
    try {
      const detail = await invoke<ActivityDetail>("ax_activity_get", {connectionId, uuid});
      if (generation !== this.generation) return;
      this.detail.set(detail);
      void this.nameCollectionActors(connectionId, detail, generation);
    } catch (error) {
      if (generation === this.generation) this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  private async nameCollectionActors(connectionId: number, detail: ActivityDetail, generation: number): Promise<void> {
    this.collectionActors.set(new Map());
    const uuids = [...new Set((detail.activity.collections ?? []).map(entry => entry.actor))].slice(0, SHOWN);
    const names = new Map<string, string>();
    await Promise.all(uuids.map(async uuid => {
      try {
        const actor = await invoke<ActorDetail>("ax_actor_get", {connectionId, uuid});
        // A name, @username or handle; never the IRI (the link already opens the Actor).
        const label = actor.actor.name?.trim() || (actor.actor.preferred_username?.trim() ? `@${actor.actor.preferred_username.trim()}` : actorHandle(actor.actor));
        if (label) names.set(uuid, label);
      } catch {
        // Unnamed: the collection still shows, by its kind and a link to the Actor.
      }
    }));
    if (generation === this.generation) this.collectionActors.set(names);
  }

  protected publicAddress(value: string): boolean {
    return value === "https://www.w3.org/ns/activitystreams#Public" || value === "as:Public" || value === "Public";
  }

  protected open(url: string | null | undefined): void {
    const target = webUrl(url);
    if (target) void openUrl(target).catch(() => this.linkFailed.set(true));
  }
}
