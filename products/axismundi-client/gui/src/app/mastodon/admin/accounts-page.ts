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
import { type AdminAccount, type Page, accountName, accountState, errorText, handle, closedText } from "./admin-model";

const ORIGINS = ["local", "remote"] as const;
const STATUSES = ["active", "pending", "disabled", "silenced", "suspended"] as const;
const STATUS_LABELS: Record<typeof STATUSES[number], string> =
  {active: "Active", pending: "Pending", disabled: "Disabled", silenced: "Limited", suspended: "Suspended"};

/**
 * Accounts, read only (`GET /api/v2/admin/accounts`): local or remote, by state, by username, a page at a time with
 * "More". Origin, state and search live in the URL. Nothing here acts on an account.
 */
@Component({
  imports: [RouterLink, RouterOutlet, MatButton, MatIconButton, MatChipListbox, MatChipOption, MatIcon, MatProgressBar, MatTooltip,
    ContactAvatar],
  templateUrl: "./accounts-page.html",
  styleUrls: ["../../wordpress/posts/posts-page.css", "./admin-list.css"],
})
export class AccountsPage {
  protected readonly server = inject(MastodonServer);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  private readonly url = toSignal(this.router.events.pipe(filter(event => event instanceof NavigationEnd), map(() => this.router.url)),
    {initialValue: this.router.url});
  protected readonly openId = computed(() => { this.url(); return this.route.firstChild?.snapshot.paramMap.get("id") ?? null; });
  protected readonly origins = ORIGINS;
  protected readonly statuses = STATUSES;
  protected readonly statusLabels = STATUS_LABELS;
  protected readonly view = computed(() => {
    const pick = <T extends string>(key: string, allowed: readonly T[]): T | "" => {
      const value = this.query().get(key) ?? "";
      return (allowed as readonly string[]).includes(value) ? value as T : "";
    };
    return {origin: pick("origin", ORIGINS), status: pick("status", STATUSES), username: this.query().get("username")?.trim() ?? ""};
  }, {equal: (a, b) => a.origin === b.origin && a.status === b.status && a.username === b.username});
  protected readonly searchDraft = signal("");
  protected readonly items = signal<AdminAccount[]>([]);
  protected readonly next = signal<string | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly loaded = signal(false);
  protected readonly accountName = accountName;
  protected readonly accountState = accountState;
  protected readonly handle = handle;
  private generation = 0;

  constructor() {
    effect(() => {
      const id = this.server.accountsConnection(), view = this.view();
      untracked(() => { this.searchDraft.set(view.username); this.load(id, view, null); });
    });
  }

  private load(id: number | null, view: ReturnType<typeof this.view>, maxId: string | null): void {
    const generation = ++this.generation;
    if (maxId === null) { this.items.set([]); this.next.set(null); this.loaded.set(false); }
    this.error.set("");
    if (id === null) {
      // The area closed: no answer is waited for any more (an earlier one is dropped by `generation`).
      this.loading.set(false);
      if (this.server.connectionId() !== null) this.error.set(closedText("accounts"));
      return;
    }
    this.loading.set(true);
    void invoke<Page<AdminAccount>>("mastodon_admin_accounts", {connectionId: id, origin: view.origin || null,
      status: view.status || null, username: view.username || null, maxId}).then(page => {
      if (generation !== this.generation) return;
      this.items.update(items => [...items, ...page.items]);
      this.next.set(page.next);
      this.loaded.set(true);
    }, error => {
      if (generation === this.generation) this.error.set(errorText(error, "accounts"));
    }).finally(() => { if (generation === this.generation) this.loading.set(false); });
  }

  protected more(): void {
    const next = this.next();
    if (next && !this.loading()) this.load(this.server.accountsConnection(), this.view(), next);
  }

  protected refresh(): void {
    this.load(this.server.accountsConnection(), this.view(), null);
  }

  /** One filter changed; the rest stay. An empty value drops the parameter. */
  protected set(key: "origin" | "status" | "username", value: string): void {
    void this.router.navigate(["/mastodon/admin/accounts"], {queryParams: {[key]: value || null}, queryParamsHandling: "merge"});
  }

  protected tagFor(account: AdminAccount): {text: string; warn: boolean} {
    const state = accountState(account);
    return {text: state === "Active" ? (account.role ?? (account.domain ? "Remote" : "Local")) : state, warn: state !== "Active"};
  }
}
