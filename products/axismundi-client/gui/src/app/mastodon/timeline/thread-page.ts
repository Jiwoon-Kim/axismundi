import { Component, ElementRef, Injector, afterNextRender, computed, effect, inject, signal, untracked, viewChild } from "@angular/core";
import { Location } from "@angular/common";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, Router } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { readStatuses } from "./interaction-store";
import { MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { MastodonServer } from "../mastodon-server";
import { errorText } from "../admin/admin-model";
import { MastodonText } from "./mastodon-content";
import { authorName } from "./timeline-model";
import { StatusCard } from "./status-card";
import type { MastodonThread } from "./timeline-model";

/**
 * A status and its thread (`GET /api/v1/statuses/:id` and `/context`): the posts above it, the status at reading size,
 * and the replies below, in the same column as Home. Back returns to wherever it was opened from.
 */
@Component({
  imports: [MatIconButton, MatIcon, MatProgressBar, MatTooltip, MastodonText, StatusCard],
  templateUrl: "./thread-page.html",
  styleUrls: ["./home-page.css", "./thread-page.css"],
})
export class ThreadPage {
  protected readonly authorName = authorName;
  protected readonly server = inject(MastodonServer);
  private readonly location = inject(Location);
  private readonly router = inject(Router);
  private readonly injector = inject(Injector);
  private readonly params = toSignal(inject(ActivatedRoute).paramMap, {requireSync: true});
  protected readonly id = computed(() => this.params().get("id") ?? "");
  protected readonly thread = signal<MastodonThread | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  private readonly scroller = viewChild.required<ElementRef<HTMLElement>>("scroller");
  private generation = 0;
  /** Opened from another page of the app (not the first page of a start), so Back can go back in history. */
  private readonly inApp = ((this.location.getState() as {navigationId?: number} | null)?.navigationId ?? 1) > 1;

  constructor() {
    effect(() => {
      const connectionId = this.server.connectionId(), id = this.id();
      untracked(() => this.load(connectionId, id));
    });
  }

  private load(connectionId: number | null, id: string): void {
    const generation = ++this.generation;
    this.thread.set(null);
    this.error.set("");
    if (connectionId === null || !id) { this.loading.set(false); return; }
    this.loading.set(true);
    void readStatuses(invoke<MastodonThread>("mastodon_thread", {connectionId, id})).then(thread => {
      if (generation !== this.generation) return;
      this.thread.set(thread);
      // The status itself at the top of the view, with what led to it above (scroll up to read it).
      afterNextRender(() => {
        const focus = this.scroller().nativeElement.querySelector<HTMLElement>(".focus-row");
        if (focus) this.scroller().nativeElement.scrollTop = focus.offsetTop - 64;
      }, {injector: this.injector});
    }, error => {
      if (generation === this.generation) this.error.set(errorText(error, "this post"));
    }).finally(() => { if (generation === this.generation) this.loading.set(false); });
  }

  protected back(): void {
    if (this.inApp) this.location.back();
    else void this.router.navigate(["/mastodon/home"]);
  }
}
