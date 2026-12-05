import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { ActivatedRoute, NavigationEnd, Router, RouterLink, RouterOutlet } from "@angular/router";
import { filter, map } from "rxjs";
import { invoke } from "@tauri-apps/api/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatPaginator, type PageEvent } from "@angular/material/paginator";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { avatarUrl } from "../../settings/wordpress-connection";
import { errorText } from "../media/media-model";
import { politely } from "../politely";
import { WordPressSite } from "../wordpress-site";
import { type UserPage, type WpUser, readUsersView, sameUsersView, userName, userRoles, usersRequest, usersViewParams }
  from "./users-model";

/**
 * Users, read-only (docs/BRIEF-WP-REST-USERS-COMMENTS.md): the site's users as WordPress lists them for this account
 * (which users that is depends on the account's capabilities, decided by WordPress, not here),
 * beside the open user from the expanded size class, in its place below. Search and page live in the URL.
 */
@Component({
  imports: [RouterLink, RouterOutlet, MatButton, MatIconButton, MatIcon, MatPaginator, MatProgressBar, MatTooltip, ContactAvatar],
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

  protected readonly userName = userName;
  protected readonly userRoles = userRoles;
  protected readonly avatar = (user: WpUser) => avatarUrl(user.avatar_urls);

  constructor() {
    effect(() => this.searchDraft.set(this.view().search));
    effect(() => {
      const id = this.site.connectionId(), view = this.view();
      untracked(() => void this.load(id, view));
    });
  }

  private async load(id: number | null, view = this.view()): Promise<void> {
    const generation = ++this.generation;
    this.listing.set(null);
    this.error.set("");
    if (id === null) { this.loading.set(false); return; }
    this.loading.set(true);
    try {
      const listing = await politely(() => invoke<UserPage>("wp_users_list", {connectionId: id, ...usersRequest(view)}));
      if (generation !== this.generation) return;
      this.listing.set(listing);
    } catch (error) {
      if (generation !== this.generation) return;
      if ((error as {code?: string})?.code === "rest_user_invalid_page_number" && view.page > 1) { this.setQuery(usersViewParams({page: 1})); return; }
      this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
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
  protected refresh(): void { void this.load(this.site.connectionId()); }
}
