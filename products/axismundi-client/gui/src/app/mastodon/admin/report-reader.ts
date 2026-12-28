import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, RouterLink } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { MastodonServer } from "../mastodon-server";
import { type AdminReport, accountName, categoryLabel, dateLabel, errorText, closedText } from "./admin-model";

/** One report, read only (`GET /api/v1/admin/reports/:id`): who reported whom, why, and the posts it cites, as text. */
@Component({
  imports: [RouterLink, MatButton, MatIconButton, MatIcon, MatProgressBar, ContactAvatar],
  templateUrl: "./report-reader.html",
  styleUrls: ["../../wordpress/posts/post-reader.css", "../../wordpress/users/user-reader.css", "./admin-reader.css"],
})
export class ReportReader {
  protected readonly server = inject(MastodonServer);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  protected readonly listQuery = toSignal(this.route.parent!.queryParams, {requireSync: true});
  protected readonly id = computed(() => this.params().get("id"));
  protected readonly report = signal<AdminReport | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly linkFailed = signal(false);
  protected readonly single = computed(() => !this.server.twoPanes());
  protected readonly accountName = accountName;
  protected readonly categoryLabel = categoryLabel;
  protected readonly dateLabel = dateLabel;
  private generation = 0;

  constructor() {
    effect(() => {
      const connectionId = this.server.reportsConnection(), id = this.id();
      untracked(() => {
        const generation = ++this.generation;
        this.report.set(null);
        this.error.set("");
        // Closed, or nothing picked: no answer is waited for (an earlier one is dropped by `generation`).
        this.loading.set(false);
        if (connectionId === null) { if (this.server.connectionId() !== null) this.error.set(closedText("reports")); return; }
        if (!id) return;
        this.loading.set(true);
        void invoke<AdminReport>("mastodon_admin_report", {connectionId, id}).then(
          report => { if (generation === this.generation) this.report.set(report); },
          error => { if (generation === this.generation) this.error.set(errorText(error, "reports")); },
        ).finally(() => { if (generation === this.generation) this.loading.set(false); });
      });
    });
  }

  protected open(url: string | null): void {
    if (url) void openUrl(url).catch(() => this.linkFailed.set(true));
  }
}
