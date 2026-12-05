import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { toSignal } from "@angular/core/rxjs-interop";
import { DatePipe } from "@angular/common";
import { ActivatedRoute, Router, RouterLink } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatProgressBar } from "@angular/material/progress-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { SafeHtmlFrameComponent } from "../../safe-html-frame.component";
import { MailBodyTheme } from "../../settings/mail-body-theme";
import { PrivacySettings } from "../../settings/privacy-settings";
import { errorText, plainText } from "../media/media-model";
import { WordPressSite } from "../wordpress-site";
import { decideImage, siteOrigin } from "../wordpress-images";
import { type PostItem, addFilter, filterParams, filterableTaxonomies, postAuthor, readPostsView, statusLabel, termGroups, webLink }
  from "./posts-model";
import { postTitle } from "./posts-row";
import { CommentThread } from "../comments/comment-thread";

/**
 * One post, read in the app (docs/BRIEF-WP-REST-POSTS.md "본문 읽기"): content.rendered through the WordPress
 * frame profile — the site's and Photon's images load, others wait for "Show external images" — and "Open original"
 * hands the post's link to the system browser, where the theme and plugins apply.
 */
@Component({
  selector: "app-post-reader",
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatProgressBar, MatTooltip, SafeHtmlFrameComponent, CommentThread],
  templateUrl: "./post-reader.html",
  styleUrl: "./post-reader.css",
})
export class PostReader {
  protected readonly site = inject(WordPressSite);
  private readonly route = inject(ActivatedRoute);
  private readonly params = toSignal(this.route.paramMap, {requireSync: true});
  private readonly parent = toSignal(this.route.parent!.paramMap, {requireSync: true});
  protected readonly listQuery = toSignal(this.route.queryParams, {requireSync: true});
  private readonly router = inject(Router);
  /** The body's light or dark follows the reading setting Mail uses (Appearance › message body). */
  protected readonly scheme = inject(MailBodyTheme).scheme;
  protected readonly privacy = inject(PrivacySettings);
  protected readonly single = computed(() => !this.site.twoPanes());
  protected readonly type = computed(() => this.parent().get("type") ?? "post");
  protected readonly id = computed(() => Number(this.params().get("id")));
  /** `?comment=` from the Comments feed: the comment to bring into view in the thread below. */
  protected readonly commentId = computed(() => {
    const id = Number(this.listQuery()["comment"]);
    return Number.isInteger(id) && id > 0 ? id : null;
  });

  protected readonly post = signal<PostItem | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal("");
  /** Per post: opening another starts with external images held again. */
  protected readonly external = signal(false);
  protected readonly linkFailed = signal(false);
  protected readonly title = computed(() => { const post = this.post(); return post ? postTitle(post) : ""; });
  protected readonly link = computed(() => webLink(this.post()?.link));
  protected readonly author = computed(() => postAuthor(this.post()));
  /** Taxonomies whose terms are offered as filters (the rest are shown as labels only). */
  protected readonly filterable = computed(() => filterableTaxonomies(this.site.taxonomies().get(this.type()) ?? null));
  protected readonly terms = computed(() => termGroups(this.post(), this.site.taxonomies().get(this.type()) ?? null)
    .map(group => ({...group, label: plainText(group.label), terms: group.terms.map(term => ({...term, name: plainText(term.name)}))})));
  protected readonly statusLabel = statusLabel;
  /** Hosts whose images wait for the reader (the frame decides each one the same way when it renders). */
  protected readonly heldHosts = computed(() => {
    const html = this.post()?.content?.rendered;
    if (!html) return [];
    const site = siteOrigin(this.post()?.link);
    const doc = new DOMParser().parseFromString(html, "text/html");
    const urls = [...doc.querySelectorAll("img[src], picture source[srcset], img[srcset]")].flatMap(node => [
      node.getAttribute("src") ?? "",
      ...(node.getAttribute("srcset") ?? "").split(",").map(part => part.trim().split(/\s+/)[0] ?? ""),
    ]).filter(Boolean);
    const photon = this.privacy.value().photonExternalImages;
    return [...new Set(urls.map(url => decideImage(url, site, false, photon)).filter(decision => decision.action === "hold").map(decision => decision.source))];
  });
  protected readonly noResource = () => null;
  protected readonly openLink = (url: string) => {
    const allowed = webLink(url);
    if (allowed) void openUrl(allowed).catch(() => this.linkFailed.set(true));
  };
  private generation = 0;

  constructor() {
    effect(() => {
      const connectionId = this.site.connectionId(), type = this.type(), id = this.id();
      untracked(() => { this.site.taxonomiesFor(type); void this.load(connectionId, type, id); });
    });
  }

  private async load(connectionId: number | null, type: string, id: number): Promise<void> {
    const generation = ++this.generation;
    this.post.set(null);
    this.error.set("");
    this.external.set(false);
    this.linkFailed.set(false);
    if (connectionId === null || !Number.isInteger(id) || id <= 0) return;
    this.loading.set(true);
    try {
      const post = await invoke<PostItem>("wp_post_get", {connectionId, type, id});
      if (generation === this.generation) this.post.set(post);
    } catch (error) {
      if (generation === this.generation) this.error.set(errorText(error));
    } finally {
      if (generation === this.generation) this.loading.set(false);
    }
  }

  /**
   * The list of this type filtered by an author or a term (added to the filters already in force, back to page 1).
   * The name is remembered for the list's filter chip.
   */
  protected filterBy(field: string, id: number, name: string): void {
    this.site.rememberNames([[`${field} ${id}`, name]]);
    const query = this.listQuery();
    const current = readPostsView(key => query[key] ?? null, [], 25, Object.keys(query)).filters;
    void this.router.navigate(["/wordpress/types", this.type()],
      {queryParams: {...query, ...filterParams(current, addFilter(current, field, id)), page: null}});
  }

  protected openOriginal(): void {
    const link = this.link();
    if (link) this.openLink(link);
  }
}
