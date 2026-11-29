import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { NgTemplateOutlet } from "@angular/common";
import { ActivatedRoute, Router } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { MatCard, MatCardContent } from "@angular/material/card";
import { MatChip, MatChipSet } from "@angular/material/chips";
import { MatIcon } from "@angular/material/icon";
import { MatTab, MatTabGroup } from "@angular/material/tabs";
import { ConnectionService } from "../connection.service";
import { ContactAvatar } from "../contacts/contact-avatar";
import { type WordPressMe, avatarUrl, capabilityReport, capabilityRows, foundByLabel, namespaceGroups, reportedCapabilities, roleLabel }
  from "./wordpress-connection";

/** The tabs, in order; Resources · Routes · JSON join when wp_rest_namespace exists (docs/BRIEF-WP-REST-POSTS.md). */
const tabs = ["overview", "user"] as const;

/**
 * Settings › Connections › <connection> › WordPress, read-only (docs/BRIEF-WP-REST-POSTS.md "연결 상세"), in the
 * JMAP detail's shape. The REST API is what discovery found when this connection was made (kept on the
 * connection, never fetched again here); Current user is one users/me answer for this connection.
 * Opening it does not change the connection shown in the app.
 */
@Component({
  imports: [NgTemplateOutlet, ContactAvatar, MatCard, MatCardContent, MatChip, MatChipSet, MatIcon, MatTab, MatTabGroup],
  templateUrl: "./wordpress-connection-page.html",
  styleUrl: "./connection-detail.css",
})
export class WordPressConnectionPage {
  private readonly connection = inject(ConnectionService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  protected readonly item = computed(() =>
    this.connection.connections().find(item => String(item.id) === this.params().get("id")) ?? null);
  protected readonly host = computed(() => {
    const server = this.item()?.server ?? "";
    try { return new URL(server).host; } catch { return server; }
  });
  protected readonly rest = computed(() => this.item()?.wordpress_rest ?? null);
  protected readonly groups = computed(() => namespaceGroups(this.rest()?.namespaces ?? []));
  protected readonly me = signal<WordPressMe | "loading" | null>(null);
  private readonly answered = computed(() => { const me = this.me(); return me === "loading" ? null : me; });
  protected readonly user = computed(() => this.answered()?.user ?? null);
  protected readonly error = computed(() => this.answered()?.error?.message ?? null);
  protected readonly rows = computed(() => capabilityRows(this.answered()));
  protected readonly reported = computed(() => reportedCapabilities(this.answered()));
  protected readonly report = computed(() => capabilityReport(this.answered()));
  protected readonly tabIndex = computed(() => Math.max(0, tabs.indexOf(this.query().get("tab") as typeof tabs[number])));
  protected readonly foundByLabel = foundByLabel;
  protected readonly roleLabel = roleLabel;
  protected readonly avatar = computed(() => avatarUrl(this.user()?.avatar_urls));

  /** The id alone, so a refreshed connection list (same id, new object) does not ask again. */
  private readonly wordpressId = computed(() => { const item = this.item(); return item?.wordpress ? item.id : null; });
  /** The connection whose users/me was asked for, and a counter so only the latest answer lands. */
  private requested: number | null = null;
  private request = 0;

  constructor() {
    effect(() => {
      const id = this.wordpressId();
      const wanted = tabs[this.tabIndex()] === "user";
      untracked(() => {
        if (id !== this.requested) { this.request++; this.requested = null; this.me.set(null); }
        // Asked once per connection, the first time Current user is opened; Overview needs none of it.
        if (id === null || !wanted || this.requested === id) return;
        this.requested = id;
        const request = ++this.request;
        this.me.set("loading");
        // users/me for this connection only; the connection shown in the app is left as it is.
        void invoke<WordPressMe>("wp_me", {connectionId: id}).then(
          me => { if (request === this.request) this.me.set(me); },
          error => { if (request === this.request) this.me.set({user: null, uploadFiles: null, editPosts: null, publishPosts: null,
            error: {code: "local_request", message: String((error as {message?: string})?.message ?? error), status: null}}); });
      });
    });
  }

  protected selectTab(index: number): void {
    // The group reports the index it was given as well as clicks: the tab in the URL is already shown.
    if (index === this.tabIndex()) return;
    void this.router.navigate([], {relativeTo: this.route, queryParamsHandling: "merge", queryParams: {tab: tabs[index]}, replaceUrl: true});
  }
}
