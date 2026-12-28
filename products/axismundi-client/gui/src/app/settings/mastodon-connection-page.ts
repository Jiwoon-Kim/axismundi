import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { DatePipe } from "@angular/common";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, Router } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { MatButton } from "@angular/material/button";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatCard, MatCardContent } from "@angular/material/card";
import { MatCheckbox } from "@angular/material/checkbox";
import { MatChip, MatChipSet } from "@angular/material/chips";
import { MatFormField, MatLabel } from "@angular/material/form-field";
import { MatIcon } from "@angular/material/icon";
import { MatInput } from "@angular/material/input";
import { MatOption, MatSelect } from "@angular/material/select";
import { MatTab, MatTabGroup } from "@angular/material/tabs";
import { ConnectionService } from "../connection.service";
import { ContactAvatar } from "../contacts/contact-avatar";
import { areaAccess } from "../mastodon/admin/admin-model";
import { type MastodonCatalogue, type RouteShow, belowMinimum, catalogueNote, normalizeScopes, scopeSections, isAdminRoute, management, roleLabel, routeRows }
  from "../mastodon/mastodon-model";

const tabs = ["overview", "user", "access", "routes", "json"] as const;
type Documents = {kind: "loading"} | {kind: "error"; message: string} | {kind: "ready"; data: Record<string, unknown>};

/**
 * Settings › Connections › <connection> › Mastodon API (docs/DESIGN-MASTODON-CONNECTION.md), in the
 * WordPress and JMAP details' shape. The summary is what this connection learnt at sign-in or
 * restore; Routes is the catalogue built into the app; JSON is fetched when that tab opens.
 * Opening it does not change the connection shown in the app.
 */
@Component({
  imports: [ContactAvatar, DatePipe, MatButton, MatCheckbox, MatButtonToggle, MatButtonToggleGroup, MatCard, MatCardContent, MatChip, MatChipSet,
    MatFormField, MatLabel, MatIcon, MatInput, MatOption, MatSelect, MatTab, MatTabGroup],
  templateUrl: "./mastodon-connection-page.html",
  styleUrl: "./connection-detail.css",
})
export class MastodonConnectionPage {
  protected readonly connection = inject(ConnectionService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  protected readonly item = computed(() =>
    this.connection.connections().find(item => String(item.id) === this.params().get("id")) ?? null);
  protected readonly summary = computed(() => this.item()?.mastodon ?? null);
  protected readonly tabIndex = computed(() => Math.max(0, tabs.indexOf(this.query().get("tab") as typeof tabs[number])));
  protected readonly roleLabel = roleLabel;
  protected readonly isAdminRoute = isAdminRoute;
  protected readonly belowMinimum = belowMinimum;
  /** Scopes picked in Change access; null follows the token's. */
  private readonly picked = signal<string[] | null>(null);
  private readonly granted = computed(() => this.summary()?.me.grantedScopes ?? []);
  protected readonly asking = computed(() => normalizeScopes(this.picked() ?? this.granted()));
  protected readonly changed = computed(() => this.asking().join(" ") !== normalizeScopes(this.granted()).join(" "));
  protected readonly scopeSections = computed(() => scopeSections(this.catalogue()?.scopes ?? []));
  protected readonly management = computed(() => { const summary = this.summary(); return summary ? management(summary) : "none"; });
  protected readonly areaAccess = computed(() => { const summary = this.summary(); return summary ? areaAccess(summary) : []; });
  protected readonly accessError = signal<string | null>(null);

  protected readonly catalogue = signal<MastodonCatalogue | null>(null);
  protected readonly routeFilter = signal("");
  protected readonly routeShow = signal<RouteShow>("all");
  protected readonly routes = computed(() => {
    const catalogue = this.catalogue();
    return catalogue ? routeRows(catalogue, this.routeFilter(), this.routeShow()) : [];
  });
  protected readonly inAppCount = computed(() => this.catalogue()?.routes.filter(route => route.inApp).length ?? 0);
  protected readonly note = computed(() => {
    const summary = this.summary(), catalogue = this.catalogue();
    return summary && catalogue ? catalogueNote(summary, catalogue) : "";
  });

  protected readonly documents = signal<Documents | null>(null);
  protected readonly documentNames = computed(() => { const d = this.documents(); return d?.kind === "ready" ? Object.keys(d.data) : []; });
  protected readonly documentName = signal("/api/v2/instance");
  protected readonly documentText = computed(() => {
    const d = this.documents();
    return d?.kind === "ready" && this.documentName() in d.data ? JSON.stringify(d.data[this.documentName()], null, 2) : null;
  });

  /** The id alone, so a refreshed connection list (same id, new object) does not ask again. */
  private readonly mastodonId = computed(() => { const item = this.item(); return item?.mastodon ? item.id : null; });
  private requested: number | null = null;
  private request = 0;

  constructor() {
    // The catalogue is the app's own, not this server's: Overview shows its version too.
    void invoke<MastodonCatalogue>("mastodon_routes").then(catalogue => this.catalogue.set(catalogue), () => undefined);
    effect(() => {
      const id = this.mastodonId();
      const wanted = tabs[this.tabIndex()] === "json";
      untracked(() => {
        if (id !== this.requested) { this.request++; this.requested = null; this.documents.set(null); }
        if (id === null || !wanted || this.requested === id) return;
        this.requested = id;
        this.load(id);
      });
    });
  }

  private load(id: number): void {
    const request = ++this.request;
    this.documents.set({kind: "loading"});
    void invoke<Record<string, unknown>>("mastodon_documents", {connectionId: id}).then(
      data => { if (request === this.request) this.documents.set({kind: "ready", data}); },
      error => { if (request === this.request) this.documents.set({kind: "error", message: String(error)}); });
  }

  protected reload(): void {
    const id = this.mastodonId();
    if (id !== null) this.load(id);
  }

  protected toggleScope(name: string, on: boolean): void {
    const now = this.asking();
    this.picked.set(on ? [...now, name] : now.filter(scope => scope !== name));
  }

  protected resetScopes(): void {
    this.picked.set(null);
  }

  protected addManagementAccess(): Promise<void> {
    return this.changeAccess(normalizeScopes([...this.granted(), "admin:read"]));
  }

  protected async changeAccess(scopes: string[]): Promise<void> {
    const id = this.mastodonId();
    if (id === null) return;
    this.accessError.set(null);
    const error = await this.connection.changeAccess(id, scopes);
    this.accessError.set(error);
    // Approved: the token's scopes are what the picks were measured against now.
    if (!error) this.picked.set(null);
    // The grant changed: what JSON showed is the old token's.
    this.requested = null;
    if (tabs[this.tabIndex()] === "json") this.reload();
  }

  protected selectTab(index: number): void {
    if (index === this.tabIndex()) return;
    void this.router.navigate([], {relativeTo: this.route, queryParamsHandling: "merge", queryParams: {tab: tabs[index]}, replaceUrl: true});
  }
}
