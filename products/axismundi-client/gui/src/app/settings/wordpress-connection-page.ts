import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { NgTemplateOutlet } from "@angular/common";
import { ActivatedRoute, Router } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { MatCard, MatCardContent } from "@angular/material/card";
import { MatChip, MatChipSet } from "@angular/material/chips";
import { MatIcon } from "@angular/material/icon";
import { MatFormField, MatLabel } from "@angular/material/form-field";
import { MatInput } from "@angular/material/input";
import { MatOption, MatSelect } from "@angular/material/select";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatTab, MatTabGroup } from "@angular/material/tabs";
import { ConnectionService } from "../connection.service";
import { ContactAvatar } from "../contacts/contact-avatar";
import { type WordPressMe, avatarUrl, capabilityReport, capabilityRows, foundByLabel, namespaceGroups, reportedCapabilities, roleLabel }
  from "./wordpress-connection";
import { type NamespaceIndex, formatNamespaceJson, namespaceResources } from "./wordpress-connection";
import { READABLE_TYPES, type WpType } from "../wordpress/posts/posts-model";

const tabs = ["overview", "user", "resources", "routes", "json"] as const;
type NamespaceState = {kind: "loading"} | {kind: "error"; message: string} | {kind: "ready"; data: NamespaceIndex};

/**
 * Settings › Connections › <connection> › WordPress, read-only (docs/BRIEF-WP-REST-POSTS.md "연결 상세"), in the
 * JMAP detail's shape. The REST API is what discovery found when this connection was made (kept on the
 * connection, never fetched again here); Current user is one users/me answer for this connection.
 * Opening it does not change the connection shown in the app.
 */
@Component({
  imports: [NgTemplateOutlet, ContactAvatar, MatCard, MatCardContent, MatChip, MatChipSet, MatIcon, MatTab, MatTabGroup,
    MatFormField, MatLabel, MatInput, MatOption, MatSelect, MatButtonToggle, MatButtonToggleGroup],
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
  protected readonly namespaces = computed(() => [...new Set(this.rest()?.namespaces ?? [])].sort((a, b) =>
    a === b ? 0 : a === "wp/v2" ? -1 : b === "wp/v2" ? 1 : a.localeCompare(b)));
  protected readonly namespace = computed(() => {
    const ns = this.query().get("ns");
    return ns && this.namespaces().includes(ns) ? ns : this.namespaces()[0] ?? null;
  });
  private readonly cache = signal(new Map<string, NamespaceState>());
  protected readonly coreIndex = computed(() => this.lookup(this.groups().core ? "wp/v2" : null));
  protected readonly selectedIndex = computed(() => this.lookup(this.namespace()));
  protected readonly routeFilter = signal("");
  protected readonly received = signal(false);
  protected readonly routes = computed(() => {
    const index = this.selectedIndex();
    const filter = this.routeFilter().trim().toLowerCase();
    return index?.kind === "ready" ? index.data.routes.filter(route => route.path.toLowerCase().includes(filter)) : [];
  });
  protected readonly resources = computed(() => {
    const index = this.coreIndex();
    return index?.kind === "ready" ? namespaceResources(index.data.routes, this.readableBases()) : [];
  });
  /** wp_types for this connection, asked with the wp/v2 index: which wp/v2 bases this app reads. */
  private readonly types = signal<{id: number; types: WpType[]} | null>(null);
  private readonly readableBases = computed(() => {
    const entry = this.types();
    if (!entry || entry.id !== this.wordpressId()) return [];
    const readable = new Set(READABLE_TYPES.map(type => type.slug));
    return entry.types.filter(type => readable.has(type.slug) && type.rest_namespace === "wp/v2").map(type => type.rest_base);
  });
  protected readonly jsonText = computed(() => {
    const index = this.selectedIndex();
    if (index?.kind !== "ready" || typeof index.data.raw !== "string") return null;
    return this.received() ? index.data.raw : formatNamespaceJson(index.data.raw);
  });

  /** The id alone, so a refreshed connection list (same id, new object) does not ask again. */
  private readonly wordpressId = computed(() => { const item = this.item(); return item?.wordpress ? item.id : null; });
  /** The connection whose users/me was asked for, and a counter so only the latest answer lands. */
  private requested: number | null = null;
  private request = 0;

  constructor() {
    effect(() => {
      const id = this.wordpressId();
      const tab = tabs[this.tabIndex()];
      const namespace = tab === "overview" || tab === "resources"
        ? (this.groups().core ? "wp/v2" : null)
        : tab === "routes" || tab === "json" ? this.namespace() : null;
      if (id !== null && namespace) untracked(() => this.loadIndex(id, namespace));
      if (id !== null && namespace === "wp/v2") untracked(() => this.loadTypes(id));
    });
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

  private lookup(namespace: string | null): NamespaceState | undefined {
    const id = this.wordpressId();
    return id !== null && namespace ? this.cache().get(JSON.stringify([id, namespace])) : undefined;
  }

  private loadIndex(id: number, namespace: string): void {
    const key = JSON.stringify([id, namespace]);
    if (this.cache().has(key)) return;
    const set = (state: NamespaceState) => this.cache.update(cache => new Map(cache).set(key, state));
    set({kind: "loading"});
    // Each key has only one request; late answers cannot replace another selection.
    void invoke<NamespaceIndex>("wp_rest_namespace", {connectionId: id, namespace}).then(
      data => set({kind: "ready", data}),
      error => set({kind: "error", message: String(error?.message ?? error)}));
  }

  private loadTypes(id: number): void {
    if (this.types()?.id === id) return;
    // A failure leaves every resource "Not in this app": the status is about this app, and it cannot say.
    void invoke<WpType[]>("wp_types", {connectionId: id}).then(types => this.types.set({id, types}), () => undefined);
  }

  protected selectNamespace(ns: string): void {
    if (!this.namespaces().includes(ns)) return;
    this.routeFilter.set("");
    void this.router.navigate([], {relativeTo: this.route, queryParamsHandling: "merge", queryParams: {ns}, replaceUrl: true});
  }

  protected selectTab(index: number): void {
    // The group reports the index it was given as well as clicks: the tab in the URL is already shown.
    if (index === this.tabIndex()) return;
    void this.router.navigate([], {relativeTo: this.route, queryParamsHandling: "merge", queryParams: {tab: tabs[index]}, replaceUrl: true});
  }
}
