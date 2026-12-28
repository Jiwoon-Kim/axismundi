import { Component, DestroyRef, computed, effect, inject, signal, type TemplateRef, viewChild } from "@angular/core";
import { BreakpointObserver } from "@angular/cdk/layout";
import { toSignal } from "@angular/core/rxjs-interop";
import { map } from "rxjs";
import { MatIconButton } from "@angular/material/button";
import { MatButtonToggle, MatButtonToggleGroup } from "@angular/material/button-toggle";
import { MatIcon } from "@angular/material/icon";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { MatTooltip } from "@angular/material/tooltip";
import { invoke } from "@tauri-apps/api/core";
import { ConnectionService } from "../connection.service";
import { EXPANDED, Scaffold } from "../shell/scaffold";
import { type AccountRow, type Area, areas, bytes, offered, type Overview, type Page, range, type RoleRow, roleName, rolesLabel, type View, views } from "./stalwart-model";

type List = "accounts" | "roles";

type Load = {kind: "loading"} | {kind: "loaded"; overview: Overview} | {kind: "failed"; error: string};

/**
 * Stalwart's server, read over its JMAP extension. The layout follows Stalwart's own web interface
 * (a navigation panel with an area switcher at its foot, one object per page); the data path is
 * JMAP only. Which areas and pages appear is what the server allowed this user, per method.
 */
@Component({
  imports: [MatButtonToggle, MatButtonToggleGroup, MatIcon, MatIconButton, MatSidenav, MatSidenavContainer, MatSidenavContent, MatTooltip],
  templateUrl: "./stalwart-page.html",
  styleUrl: "./stalwart-page.css",
})
export class StalwartPage {
  private readonly connection = inject(ConnectionService);
  private readonly scaffold = inject(Scaffold);
  private readonly appBarLeading = viewChild<TemplateRef<unknown>>("appBarLeading");
  protected readonly expanded = toSignal(inject(BreakpointObserver).observe(EXPANDED).pipe(map(state => state.matches)), {requireSync: true});
  protected readonly drawer = signal(false);

  protected readonly load = signal<Load>({kind: "loading"});
  protected readonly area = signal<Area>("account");
  protected readonly view = signal<View>("settings");
  /** The open Account or Role, by id; null shows the list. */
  protected readonly selected = signal<string | null>(null);

  protected readonly overview = computed(() => {
    const load = this.load();
    return load.kind === "loaded" ? load.overview : null;
  });
  protected readonly areas = computed(() => {
    const overview = this.overview();
    return overview ? areas(overview) : [];
  });
  protected readonly entries = computed(() => {
    const overview = this.overview();
    return overview ? views[this.area()].filter(entry => offered(overview, entry.view)) : [];
  });
  protected readonly account = computed<AccountRow | null>(() => {
    const accounts = this.overview()?.accounts;
    return accounts?.kind === "allowed" ? accounts.items.find(item => item.id === this.selected()) ?? null : null;
  });
  protected readonly role = computed<RoleRow | null>(() => {
    const roles = this.overview()?.roles;
    return roles?.kind === "allowed" ? roles.items.find(item => item.id === this.selected()) ?? null : null;
  });
  protected readonly areaLabel = {account: "Account", management: "Management"} as const;
  protected readonly areaIcon = {account: "account_circle", management: "tune"} as const;
  protected readonly bytes = bytes;
  protected readonly rolesLabel = (account: AccountRow) => {
    const overview = this.overview();
    return overview ? rolesLabel(overview, account) : "";
  };
  protected readonly roleName = (id: string) => {
    const overview = this.overview();
    return overview ? roleName(overview, id) : id;
  };
  protected readonly accountName = (id: string) => {
    const accounts = this.overview()?.accounts;
    return accounts?.kind === "allowed" ? accounts.items.find(item => item.id === id)?.name ?? id : id;
  };
  protected readonly quotaEntries = (account: AccountRow) => Object.entries(account.quotas);
  protected readonly range = range;
  /** The list whose next or previous page is being read. */
  protected readonly turning = signal<List | null>(null);
  protected readonly pageError = signal<string | null>(null);
  /** Rows on a first page that had more behind it: the step back from a later page. */
  private sizes: Record<List, number> = {accounts: 0, roles: 0};

  private generation = 0;

  constructor() {
    effect(() => this.scaffold.appBar.set({leading: this.appBarLeading() ?? null, search: null}));
    inject(DestroyRef).onDestroy(() => this.scaffold.appBar.set(null));
    effect(() => {
      const id = this.connection.connected()?.id;
      if (id !== undefined) void this.refresh(id);
    });
  }

  protected async refresh(connectionId = this.connection.connected()?.id): Promise<void> {
    if (connectionId === undefined) return;
    const generation = ++this.generation;
    this.load.set({kind: "loading"});
    let next: Load;
    try {
      next = {kind: "loaded", overview: await invoke<Overview>("stalwart_overview", {connectionId})};
    } catch (error) {
      next = {kind: "failed", error: String(error)};
    }
    if (generation !== this.generation || this.connection.connected()?.id !== connectionId) return;
    this.load.set(next);
    this.pageError.set(null);
    if (next.kind === "loaded") {
      const size = (section: Overview[List]) => section.kind === "allowed" ? section.items.length : 0;
      this.sizes = {accounts: size(next.overview.accounts), roles: size(next.overview.roles)};
    }
    // Keep the open page when it is still offered; otherwise the area's first page.
    if (next.kind === "loaded") {
      const allowed = areas(next.overview);
      if (!allowed.includes(this.area())) this.area.set(allowed[0] ?? "account");
      if (!this.entries().some(entry => entry.view === this.view())) this.open(this.entries()[0]?.view ?? "settings");
    }
  }

  /** The next or previous page of a list, read from the server; the open detail closes. */
  protected async turn(list: List, step: 1 | -1): Promise<void> {
    const connectionId = this.connection.connected()?.id;
    const load = this.load();
    if (connectionId === undefined || load.kind !== "loaded" || this.turning()) return;
    const rows = load.overview[list];
    if (rows.kind !== "allowed") return;
    const size = this.sizes[list] || rows.items.length;
    const position = step > 0 ? rows.position + rows.items.length : Math.max(0, rows.position - size);
    const generation = this.generation;
    this.turning.set(list);
    this.pageError.set(null);
    try {
      const page = await invoke<Page>("stalwart_page", {connectionId, object: list === "accounts" ? "account" : "role", position});
      const current = this.load();
      if (generation !== this.generation || current.kind !== "loaded") return;
      this.selected.set(null);
      this.load.set({kind: "loaded", overview: {...current.overview, [list]: page}});
    } catch (error) {
      if (generation === this.generation) this.pageError.set(String(error));
    } finally {
      this.turning.set(null);
    }
  }

  protected switchArea(area: Area): void {
    this.area.set(area);
    this.open(this.entries()[0]?.view ?? "settings");
  }

  protected open(view: View): void {
    this.view.set(view);
    this.selected.set(null);
    this.drawer.set(false);
  }
}
