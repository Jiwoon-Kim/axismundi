import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, NavigationEnd, Router, RouterLink, RouterOutlet } from "@angular/router";
import { filter, map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatChipListbox, MatChipOption } from "@angular/material/chips";
import { MatIcon } from "@angular/material/icon";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { errorText } from "../media/media-model";
import { politely } from "../politely";
import { WordPressSite } from "../wordpress-site";
import { type RoleTotal, type UserPage, type WpUser, avatarFor, readUsersView, roleCandidates, roleChips, rowsCarryRoles,
  sameUsersView, userLogin, userName, userRoles, usersRequest, usersViewParams } from "./users-model";

/**
 * Users, read-only (docs/BRIEF-WP-REST-USERS-COMMENTS.md): the site's users as WordPress lists them for this account
 * (which users that is depends on the account's capabilities, decided by WordPress, not here),
 * beside the open user from the expanded size class, in its place below. Search, role and page live in the URL.
 *
 * The role filter appears once WordPress has sent roles with the rows. users/me only marks the own row; it is never
 * added to the list, whose total and pages stay WordPress's (the own profile is in the connection's settings).
 */
@Component({
  imports: [RouterLink, RouterOutlet, MatButton, MatIconButton, MatChipListbox, MatChipOption, MatIcon, MatPaginator, MatProgressBar, MatTooltip, ContactAvatar],
  templateUrl: "./users-page.html",
  styleUrls: ["../posts/posts-page.css", "./users-page.css"],
})
export class UsersPage {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly query = toSignal(this.route.queryParamMap, {requireSync: true});
  private readonly url = toSignal(this.router.events.pipe(filter(event => event instanceof NavigationEnd), map(() => this.router.url)),
    {initialValue: this.router.url});
  protected readonly openId = computed(() => {
    this.url();
    const id = Number(this.route.firstChild?.snapshot.paramMap.get("id"));
    return Number.isInteger(id) && id > 0 ? id : null;
  });
  protected readonly sidePane = this.site.twoPanes;
  protected readonly view = computed(() => readUsersView(key => this.query().get(key)), {equal: sameUsersView});
  protected readonly searchDraft = signal("");
  private searchTimer: ReturnType<typeof setTimeout> | undefined;

  protected readonly listing = signal<UserPage | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  private generation = 0;

  /** Roles seen in rows for this connection; once any arrive, WordPress allowed edit and the filter has something to ask. */
  private readonly seenRoles = signal<ReadonlySet<string>>(new Set());
  protected readonly rolesKnown = signal(false);
  /** The unfiltered total (no search, no role), for the "All" chip. */
  protected readonly allTotal = signal<number | null>(null);
  /** wp_users_role_totals for the candidates; null until read, or when it failed (then only "All" and the chosen role show). */
  private readonly totals = signal<RoleTotal[] | null>(null);
  private readonly candidates = computed(() => roleCandidates(this.seenRoles()), {equal: (a, b) => a.join() === b.join()});
  protected readonly chips = computed(() => roleChips(this.totals(), this.view().role));
  protected readonly showFilter = computed(() => this.rolesKnown() || this.view().role !== "");
  protected readonly myId = computed(() => {
    const id = this.site.me()?.user?.id;
    return typeof id === "number" && id > 0 ? id : null;
  });

  protected readonly userName = userName;
  protected readonly userLogin = userLogin;
  protected readonly userRoles = userRoles;
  protected readonly avatar = (user: WpUser) => avatarFor(user.avatar_urls, 80);
  private totalsGeneration = 0;

  constructor() {
    effect(() => {
      this.site.connectionId();
      untracked(() => {
        this.seenRoles.set(new Set());
        this.rolesKnown.set(false);
        this.allTotal.set(null);
        this.totals.set(null);
      });
    });
    effect(() => {
      const id = this.site.connectionId(), known = this.rolesKnown(), roles = this.candidates();
      untracked(() => { if (id !== null && known) void this.loadTotals(id, roles); });
    });
    effect(() => this.searchDraft.set(this.view().search));
    effect(() => {
      const id = this.site.connectionId(), view = this.view();
      untracked(() => void this.load(id, view));
    });
  }

  private async load(id: number | null, view = this.view(), fresh = false): Promise<void> {
    const generation = ++this.generation;
    this.listing.set(null);
    this.error.set("");
    if (id === null) { this.loading.set(false); return; }
    this.loading.set(true);
    try {
      const listing = await politely(() => invoke<UserPage>("wp_users_list", {connectionId: id, ...usersRequest(view, fresh)}));
      if (generation !== this.generation) return;
      this.listing.set(listing);
      if (listing.items.length && !rowsCarryRoles(listing)) {
        // WordPress answered without roles: it no longer allows edit for this account. Drop what edit showed before,
        // counts in flight included. (An empty page says nothing either way and changes nothing.)
        this.totalsGeneration++;
        this.rolesKnown.set(false);
        this.seenRoles.set(new Set());
        this.totals.set(null);
      } else if (rowsCarryRoles(listing)) {
        this.rolesKnown.set(true);
        const seen = new Set(this.seenRoles());
        for (const user of listing.items) for (const role of user.roles ?? []) seen.add(role);
        if (seen.size !== this.seenRoles().size) this.seenRoles.set(seen);
      }
      if (!view.search && !view.role) this.allTotal.set(listing.total);
    } catch (error) {
      if (generation !== this.generation) return;
      if ((error as {code?: string})?.code === "rest_user_invalid_page_number" && view.page > 1) { this.setQuery(usersViewParams({page: 1})); return; }
      this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  private async loadTotals(id: number, roles: string[]): Promise<void> {
    const generation = ++this.totalsGeneration;
    try {
      const totals = await politely(() => invoke<RoleTotal[]>("wp_users_role_totals", {connectionId: id, roles}));
      if (generation === this.totalsGeneration && id === this.site.connectionId()) this.totals.set(totals);
    } catch {
      if (generation === this.totalsGeneration && id === this.site.connectionId()) this.totals.set(null);
    }
  }

  private setQuery(params: Record<string, string | null>): void {
    void this.router.navigate(["/wordpress/users"], {queryParams: {...this.currentQuery(), ...params}});
  }
  protected currentQuery(): Record<string, string> {
    const query: Record<string, string> = {};
    for (const key of this.query().keys) query[key] = this.query().get(key)!;
    return query;
  }
  protected typeSearch(text: string): void {
    this.searchDraft.set(text);
    clearTimeout(this.searchTimer);
    this.searchTimer = setTimeout(() => this.applySearch(), 400);
  }
  protected applySearch(): void {
    clearTimeout(this.searchTimer);
    const text = this.searchDraft().trim();
    if (text !== this.view().search) this.setQuery(usersViewParams({search: text, page: 1}));
  }
  protected clearSearch(): void { this.searchDraft.set(""); this.applySearch(); }
  protected changePage(event: PageEvent): void { this.setQuery(usersViewParams({page: event.pageIndex + 1})); }
  protected chooseRole(role: string): void { this.setQuery(usersViewParams({role, page: 1})); }
  /** Asks WordPress again from the start: edit first even if it refused before, and the role counts anew. */
  protected refresh(): void {
    // What edit showed before is not carried over: the chips and counts come back only if this answer carries roles
    // again (an empty page, where nothing can be told, leaves them off).
    this.totalsGeneration++;
    this.rolesKnown.set(false);
    this.seenRoles.set(new Set());
    this.totals.set(null);
    this.allTotal.set(null);
    void this.load(this.site.connectionId(), this.view(), true);
  }
}
