import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe } from "@angular/common";
import { ActivatedRoute, RouterLink } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { errorText } from "../media/media-model";
import { filterParams, webLink } from "../posts/posts-model";
import { WordPressSite } from "../wordpress-site";
import { type WpUser, avatarFor, capabilityLists, localeName, userLogin, userName, userRoles } from "./users-model";

/**
 * One user (docs/BRIEF-WP-REST-USERS-COMMENTS.md): the profile WordPress gives this account, and the way to the
 * user's posts. Profile and permissions are apart; the permissions section exists only when WordPress sent roles or
 * capabilities (it allowed edit, as it always does for the signed-in user's own profile). First and last name are
 * shown as separate facts, never joined in an order the app would have to guess. Links go to the system browser.
 */
@Component({
  selector: "app-user-reader",
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatProgressBar, ContactAvatar],
  templateUrl: "./user-reader.html",
  styleUrls: ["../posts/post-reader.css", "./user-reader.css"],
})
export class UserReader {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  protected readonly listQuery = toSignal(this.route.queryParams, {requireSync: true});
  protected readonly single = computed(() => !this.site.twoPanes());
  protected readonly id = computed(() => Number(this.params().get("id")));

  protected readonly user = signal<WpUser | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  protected readonly linkFailed = signal(false);
  protected readonly name = computed(() => { const user = this.user(); return user ? userName(user) : ""; });
  protected readonly roles = computed(() => { const user = this.user(); return user ? userRoles(user) : null; });
  protected readonly login = computed(() => { const user = this.user(); return user ? userLogin(user) : null; });
  protected readonly avatar = computed(() => avatarFor(this.user()?.avatar_urls, 144));
  protected readonly language = computed(() => localeName(this.user()?.locale));
  protected readonly capabilities = computed(() => { const user = this.user(); return user ? capabilityLists(user) : null; });
  protected readonly isMe = computed(() => this.site.me()?.user?.id === this.id());
  protected readonly archive = computed(() => webLink(this.user()?.link));
  protected readonly website = computed(() => webLink(this.user()?.url));
  /** The Posts list filtered to this author, as that list's own author filter writes it. */
  protected readonly postsQuery = computed(() => filterParams([], [{field: "author", operator: "isAny", value: [this.id()]}]));
  private generation = 0;

  constructor() {
    effect(() => {
      const connectionId = this.site.connectionId(), id = this.id();
      untracked(() => void this.load(connectionId, id));
    });
  }

  private async load(connectionId: number | null, id: number): Promise<void> {
    const generation = ++this.generation;
    this.user.set(null);
    this.error.set("");
    this.linkFailed.set(false);
    if (connectionId === null || !Number.isInteger(id) || id <= 0) return;
    this.loading.set(true);
    try {
      const user = await invoke<WpUser>("wp_user_get", {connectionId, id});
      if (generation === this.generation) this.user.set(user);
    } catch (error) {
      if (generation === this.generation) this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  protected open(url: string | null): void {
    if (url) void openUrl(url).catch(() => this.linkFailed.set(true));
  }
}
