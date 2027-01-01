import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, Router } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { MatButton } from "@angular/material/button";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatCard, MatCardContent } from "@angular/material/card";
import { MatAccordion, MatExpansionPanel, MatExpansionPanelHeader, MatExpansionPanelDescription, MatExpansionPanelTitle } from "@angular/material/expansion";
import { MatCheckbox } from "@angular/material/checkbox";
import { MatChip, MatChipSet } from "@angular/material/chips";
import { MatFormField, MatLabel } from "@angular/material/form-field";
import { MatIcon } from "@angular/material/icon";
import { MatInput } from "@angular/material/input";
import { MatOption, MatSelect } from "@angular/material/select";
import { MatTab, MatTabGroup } from "@angular/material/tabs";
import { ConnectionService } from "../connection.service";
import { accessList, accessSections, accountLabel, documentedLabel, evidence, groupState, type MisskeyAccessCatalogue, RULE_READ_FROM, type MisskeyApiDocument, type MisskeyApiEndpoint, type MisskeyRoute, permissionView, policyRows, routeGroups, type RouteShow, tokenRule, versionNote, withGroup }
  from "../misskey/misskey-model";

const tabs = ["overview", "account", "access", "permissions", "routes", "json"] as const;
type Which = "routes" | "json" | "api";
type Loaded<T> = {kind: "loading"} | {kind: "error"; message: string} | {kind: "ready"; data: T};

/**
 * Settings › Connections › <connection> › Misskey API (docs/DESIGN-MISSKEY-CONNECTION.md), in the
 * Mastodon and JMAP details' shape. Overview and Account are what the connection learnt from
 * `/api/meta` and `/api/i` at sign-in or restore. Access changes the token's permissions as Mastodon's
 * Access does: pick the list, approve it once in the browser. Permissions reads the server's `/api.json` and Routes
 * its `/api/endpoints` (with `/api.json` beside it), each when its tab first opens; JSON fetches `meta`
 * and `i` again. Nothing here calls a write endpoint (Change access signs in again, as the same account).
 */
@Component({
  imports: [MatAccordion, MatExpansionPanel, MatExpansionPanelHeader, MatExpansionPanelDescription, MatExpansionPanelTitle, MatButton, MatButtonToggle, MatButtonToggleGroup, MatCard, MatCardContent, MatCheckbox, MatChip, MatChipSet,
    MatFormField, MatLabel, MatIcon, MatInput, MatOption, MatSelect, MatTab, MatTabGroup],
  templateUrl: "./misskey-connection-page.html",
  styleUrl: "./connection-detail.css",
})
export class MisskeyConnectionPage {
  protected readonly connection = inject(ConnectionService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  protected readonly item = computed(() =>
    this.connection.connections().find(item => String(item.id) === this.params().get("id")) ?? null);
  protected readonly summary = computed(() => this.item()?.misskey ?? null);
  protected readonly tabIndex = computed(() => Math.max(0, tabs.indexOf(this.query().get("tab") as typeof tabs[number])));

  /** What Access offers; from the app, not the server, so it is there before any tab loads. */
  protected readonly catalogue = signal<MisskeyAccessCatalogue | null>(null);
  protected readonly sections = computed(() => { const c = this.catalogue(); return c ? accessSections(c) : []; });
  /**
   * Permissions picked in Change access, for the connection they were picked on: the page is reused when only `:id`
   * changes, and another connection's picks must not be sent for this one. None (or another id's) follows the token's.
   */
  private readonly picks = signal<{id: number; list: string[]} | null>(null);
  private readonly picked = computed(() => { const p = this.picks(); return p && p.id === this.item()?.id ? p.list : null; });
  private readonly granted = computed(() => this.summary()?.me.permissions ?? []);
  private readonly grantedList = computed(() => { const c = this.catalogue(); return c ? accessList(c, this.granted()) : []; });
  protected readonly asking = computed(() => { const c = this.catalogue(); return c ? accessList(c, this.picked() ?? this.granted()) : []; });
  protected readonly changed = computed(() => this.asking().join(" ") !== this.grantedList().join(" "));
  /** Administration is offered to an administrator or moderator, and shown to anyone whose token has some. */
  protected readonly showAdmin = computed(() => {
    const s = this.summary(), c = this.catalogue();
    return !!s && !!c && (s.me.isAdmin || s.me.isModerator || c.admin.some(p => s.me.permissions.includes(p)));
  });
  protected readonly counts = (list: readonly string[]) => {
    const c = this.catalogue();
    return c ? {general: c.general.filter(p => list.includes(p)).length, admin: c.admin.filter(p => list.includes(p)).length} : null;
  };
  protected readonly state = (group: readonly string[]) => groupState(group, this.asking());
  protected readonly countOf = (group: readonly string[]) => group.filter(p => this.asking().includes(p)).length;
  protected readonly countLabel = (list: readonly string[]) => {
    const n = this.counts(list);
    return n ? `General ${n.general}/${this.catalogue()!.general.length} · Administration ${n.admin}/${this.catalogue()!.admin.length}` : `${list.length} permissions`;
  };
  /** The last Change access error, for the connection it happened on. */
  private readonly accessFailure = signal<{id: number; message: string} | null>(null);
  protected readonly accessError = computed(() => { const f = this.accessFailure(); return f && f.id === this.item()?.id ? f.message : null; });

  protected toggle(name: string, on: boolean): void {
    const c = this.catalogue();
    if (c) this.pick(accessList(c, on ? [...this.asking(), name] : this.asking().filter(p => p !== name)));
  }

  protected toggleGroup(group: readonly string[], on: boolean): void {
    const c = this.catalogue();
    if (c) this.pick(withGroup(c, this.asking(), group, on));
  }

  private pick(list: string[]): void {
    const id = this.item()?.id;
    if (id !== undefined) this.picks.set({id, list});
  }

  protected resetAccess(): void {
    this.picks.set(null);
  }

  /** The picked list, exactly (so a permission can be dropped), approved once in the browser. */
  protected async changeAccess(): Promise<void> {
    const item = this.item();
    if (!item) return;
    const id = item.id, asked = this.asking();
    this.accessFailure.set(null);
    const error = await this.connection.changeMisskeyAccess(id, asked);
    this.accessFailure.set(error ? {id, message: error} : null);
    // Approved: that connection now carries the list asked, and the picks (if still this id's) are done. Stopping the
    // wait also answers null, and leaves the token and the picks as they were.
    const c = this.catalogue(), now = this.connection.connections().find(other => other.id === id)?.misskey?.me.permissions;
    if (!error && c && now && accessList(c, now).join(" ") === asked.join(" ") && this.picks()?.id === id) this.picks.set(null);
  }

  protected readonly accountLabel = accountLabel;
  protected readonly versionNote = versionNote;
  protected readonly evidence = evidence;
  protected readonly policies = computed(() => policyRows(this.summary()?.me.policies ?? null));

  protected readonly routes = signal<Loaded<MisskeyRoute[]> | null>(null);
  protected readonly routeFilter = signal("");
  protected readonly routeShow = signal<RouteShow>("all");
  protected readonly groups = computed(() => {
    const routes = this.routes();
    return routes?.kind === "ready" ? routeGroups(routes.data, this.routeFilter(), this.routeShow()) : [];
  });
  protected readonly routeCount = computed(() => { const r = this.routes(); return r?.kind === "ready" ? r.data.length : 0; });
  protected readonly usedCount = computed(() => { const r = this.routes(); return r?.kind === "ready" ? r.data.filter(x => x.used).length : 0; });

  protected readonly tokenRule = tokenRule;
  protected readonly ruleVersion = RULE_READ_FROM;
  protected readonly count = (n: number) => `${n} endpoint${n === 1 ? "" : "s"}`;
  protected readonly documentedLabel = documentedLabel;
  protected readonly api = signal<Loaded<MisskeyApiDocument> | null>(null);
  protected readonly permissions = computed(() => {
    const api = this.api(), summary = this.summary();
    return api?.kind === "ready" && summary ? permissionView(api.data, summary.me.permissions) : null;
  });
  private readonly documented = computed(() => {
    const api = this.api();
    return new Map<string, MisskeyApiEndpoint>(api?.kind === "ready" ? api.data.endpoints.map(e => [e.name, e]) : []);
  });
  protected readonly documentedFor = (name: string) => this.api()?.kind === "ready" ? documentedLabel(this.documented().get(name)) : "…";

  protected readonly documents = signal<Loaded<Record<string, unknown>> | null>(null);
  protected readonly documentNames = computed(() => { const d = this.documents(); return d?.kind === "ready" ? Object.keys(d.data) : []; });
  protected readonly documentName = signal("meta");
  protected readonly documentText = computed(() => {
    const d = this.documents();
    return d?.kind === "ready" && this.documentName() in d.data ? JSON.stringify(d.data[this.documentName()], null, 2) : null;
  });

  /** The id alone, so a refreshed connection list (same id, new object) does not fetch again. */
  private readonly misskeyId = computed(() => { const item = this.item(); return item?.misskey ? item.id : null; });
  private fetched: Record<Which, number | null> = {routes: null, json: null, api: null};
  private request: Record<Which, number> = {routes: 0, json: 0, api: 0};

  constructor() {
    void invoke<MisskeyAccessCatalogue>("misskey_access_catalogue").then(catalogue => this.catalogue.set(catalogue));
    effect(() => {
      const id = this.misskeyId();
      const tab = tabs[this.tabIndex()];
      untracked(() => {
        if (id === null) return;
        if (tab === "routes" && this.fetched.routes !== id) this.load("routes", id);
        if ((tab === "routes" || tab === "permissions") && this.fetched.api !== id) this.load("api", id);
        if (tab === "json" && this.fetched.json !== id) this.load("json", id);
      });
    });
  }

  private load(which: Which, id: number): void {
    this.fetched[which] = id;
    const request = ++this.request[which];
    const target = {routes: this.routes, json: this.documents, api: this.api}[which] as ReturnType<typeof signal<Loaded<unknown> | null>>;
    target.set({kind: "loading"});
    const command = {routes: "misskey_routes", json: "misskey_documents", api: "misskey_api_document"}[which];
    void invoke<never>(command, {connectionId: id}).then(
      data => { if (request === this.request[which]) target.set({kind: "ready", data}); },
      error => { if (request === this.request[which]) target.set({kind: "error", message: String(error)}); });
  }

  protected reload(which: Which): void {
    const id = this.misskeyId();
    if (id !== null) this.load(which, id);
  }

  protected selectTab(index: number): void {
    if (index === this.tabIndex()) return;
    void this.router.navigate([], {relativeTo: this.route, queryParamsHandling: "merge", queryParams: {tab: tabs[index]}, replaceUrl: true});
  }
}
