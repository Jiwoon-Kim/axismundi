import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, NavigationEnd, Router, RouterLink, RouterOutlet } from "@angular/router";
import { filter, map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatChipListbox, MatChipOption } from "@angular/material/chips";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { MastodonServer } from "../mastodon-server";
import { type AdminReport, type Page, accountName, categoryLabel, dateLabel, errorText, closedText } from "./admin-model";

/**
 * Reports, read only (`GET /api/v1/admin/reports`): unresolved or resolved, newest first, a page at a time with "More".
 * Beside the open report from the expanded size class, in its place below. Nothing here acts on a report.
 */
@Component({
  imports: [RouterLink, RouterOutlet, MatButton, MatIconButton, MatChipListbox, MatChipOption, MatIcon, MatProgressBar, MatTooltip,
    ContactAvatar],
  templateUrl: "./reports-page.html",
  styleUrls: ["../../wordpress/posts/posts-page.css", "./admin-list.css"],
})
export class ReportsPage {
  protected readonly server = inject(MastodonServer);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  private readonly url = toSignal(this.router.events.pipe(filter(event => event instanceof NavigationEnd), map(() => this.router.url)),
    {initialValue: this.router.url});
  protected readonly openId = computed(() => { this.url(); return this.route.firstChild?.snapshot.paramMap.get("id") ?? null; });
  protected readonly resolved = computed(() => this.query().get("resolved") === "true");
  protected readonly items = signal<AdminReport[]>([]);
  protected readonly next = signal<string | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly loaded = signal(false);
  protected readonly accountName = accountName;
  protected readonly categoryLabel = categoryLabel;
  protected readonly dateLabel = dateLabel;
  private generation = 0;

  constructor() {
    effect(() => {
      const id = this.server.reportsConnection(), resolved = this.resolved();
      untracked(() => this.load(id, resolved, null));
    });
  }

  private load(id: number | null, resolved: boolean, maxId: string | null): void {
    const generation = ++this.generation;
    if (maxId === null) { this.items.set([]); this.next.set(null); this.loaded.set(false); }
    this.error.set("");
    if (id === null) {
      // The area closed: no answer is waited for any more (an earlier one is dropped by `generation`).
      this.loading.set(false);
      if (this.server.connectionId() !== null) this.error.set(closedText("reports"));
      return;
    }
    this.loading.set(true);
    void invoke<Page<AdminReport>>("mastodon_admin_reports", {connectionId: id, resolved, maxId}).then(page => {
      if (generation !== this.generation) return;
      this.items.update(items => [...items, ...page.items]);
      this.next.set(page.next);
      this.loaded.set(true);
    }, error => {
      if (generation === this.generation) this.error.set(errorText(error, "reports"));
    }).finally(() => { if (generation === this.generation) this.loading.set(false); });
  }

  protected more(): void {
    const next = this.next();
    if (next && !this.loading()) this.load(this.server.reportsConnection(), this.resolved(), next);
  }

  protected refresh(): void {
    this.load(this.server.reportsConnection(), this.resolved(), null);
  }

  protected choose(resolved: boolean): void {
    void this.router.navigate(["/mastodon/admin/reports"], {queryParams: resolved ? {resolved: true} : {}});
  }
}
