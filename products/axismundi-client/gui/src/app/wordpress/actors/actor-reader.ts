import { Component, ElementRef, computed, effect, inject, signal, untracked, viewChild } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe } from "@angular/common";
import { ActivatedRoute, RouterLink } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { sanitizeCommentHtml } from "../comments/comment-card";
import { errorText } from "../media/media-model";
import { WordPressSite } from "../wordpress-site";
import { type ActorDetail, type ActorImport, type WpActor, actorHandle, actorKind, actorName, statusLabel, webUrl } from "./actors-model";

/**
 * One ledger row (docs/BRIEF-WP-ACTORS-DIRECTORY.md): what this site holds for the Actor, local or remote alike. The
 * three names stay apart: the row's uuid (this site's), the ActivityPub id and its origin. Edit adds the ledger's own
 * state: status, dates, owners, policy flags, and for a remote Actor the last fetch and its instance. The Actor
 * itself opens on the ActivityPub route by its id; a remote row in edit can be fetched again (Refresh = Import).
 */
@Component({
  selector: "app-actor-reader",
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatProgressBar, MatTooltip, ContactAvatar],
  templateUrl: "./actor-reader.html",
  styleUrls: ["../posts/post-reader.css", "../users/user-reader.css", "./actor-reader.css"],
})
export class ActorReader {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  protected readonly listQuery = toSignal(this.route.queryParams, {requireSync: true});
  protected readonly single = computed(() => !this.site.twoPanes());
  protected readonly uuid = computed(() => this.params().get("uuid") ?? "");

  protected readonly detail = signal<ActorDetail | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly linkFailed = signal(false);
  protected readonly refreshing = signal(false);
  protected readonly refreshError = signal("");

  protected readonly actor = computed(() => this.detail()?.actor ?? null);
  protected readonly name = computed(() => { const actor = this.actor(); return actor ? actorName(actor) : ""; });
  protected readonly handle = computed(() => { const actor = this.actor(); return actor ? actorHandle(actor) : null; });
  protected readonly kind = computed(() => actorKind(this.actor()?.type ?? ""));
  protected readonly icon = computed(() => webUrl(this.actor()?.icon));
  protected readonly banner = computed(() => webUrl(this.actor()?.image));
  protected readonly link = computed(() => webUrl(this.actor()?.link));
  protected readonly status = computed(() => statusLabel(this.actor()?.status));
  protected readonly canRefresh = computed(() => this.detail()?.edit === true && this.actor()?.origin === "remote");
  /** The summary is the Actor's HTML, sanitized as a WordPress comment (links, emphasis, lists; no images or styles). */
  protected readonly hasSummary = computed(() => !!this.actor()?.summary?.trim());
  private readonly summaryBox = viewChild<ElementRef<HTMLDivElement>>("summary");
  private generation = 0;

  constructor() {
    effect(() => {
      const connectionId = this.site.connectionId(), uuid = this.uuid();
      untracked(() => void this.load(connectionId, uuid));
    });
    effect(() => this.summaryBox()?.nativeElement.replaceChildren(sanitizeCommentHtml(this.actor()?.summary ?? "")));
  }

  private async load(connectionId: number | null, uuid: string): Promise<void> {
    const generation = ++this.generation;
    this.detail.set(null);
    this.error.set("");
    this.linkFailed.set(false);
    this.refreshError.set("");
    if (connectionId === null || !uuid) return;
    this.loading.set(true);
    try {
      const detail = await invoke<ActorDetail>("ax_actor_get", {connectionId, uuid});
      if (generation === this.generation) this.detail.set(detail);
    } catch (error) {
      if (generation === this.generation) this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  /** Refresh: Import again by the Actor's id. The row, its uuid and the id stay; the copy is renewed. */
  protected async refresh(): Promise<void> {
    const connectionId = this.site.connectionId(), actor = this.actor(), generation = this.generation;
    if (connectionId === null || !actor || this.refreshing()) return;
    this.refreshing.set(true);
    this.refreshError.set("");
    try {
      const result = await invoke<ActorImport>("ax_actor_import", {connectionId, resource: actor.id});
      if (generation === this.generation) this.detail.set({actor: result.actor, edit: true});
    } catch (error) {
      if (generation === this.generation) this.refreshError.set(errorText(error));
    } finally {
      this.refreshing.set(false);
    }
  }

  /** Links in the summary go to the system browser, never inside the app. */
  protected openSummaryLink(event: MouseEvent): void {
    const anchor = (event.target as Element | null)?.closest("a[href]");
    if (!anchor) return;
    event.preventDefault();
    this.open(anchor.getAttribute("href"));
  }

  protected open(url: string | null | undefined): void {
    const target = webUrl(url);
    if (target) void openUrl(target).catch(() => this.linkFailed.set(true));
  }
}
