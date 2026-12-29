import { Component, computed, inject, input, signal } from "@angular/core";
import { DatePipe } from "@angular/common";
import { Router, RouterLink } from "@angular/router";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatTooltip } from "@angular/material/tooltip";
import { MastodonContent, MastodonText } from "./mastodon-content";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MastodonBlurhash } from "./mastodon-blurhash";
import { HomeFeed } from "./home-feed";
import { type MastodonMedia, type MastodonStatus, VISIBILITY, authorName, counted, focusPosition, handle, mediaState, pollShare,
  profileLink, shortTime, shown } from "./timeline-model";

/**
 * One Mastodon status as a feed reads it: who, when, the warning and text, media, link card, poll and quote. A boost
 * shows the boosted status under a "boosted" line. Read only: the counts are shown, not acted on. The display parts
 * (sanitized body, image loader) are the ActivityPub reader's; what they show is read from Mastodon's fields here.
 */
@Component({
  selector: "app-mastodon-status",
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatTooltip, ApImageComponent, MastodonBlurhash, MastodonContent, MastodonText],
  templateUrl: "./status-card.html",
  styleUrl: "./status-card.css",
})
export class StatusCard {
  readonly row = input.required<MastodonStatus>();
  readonly domain = input("");
  readonly connectionId = input<number | null>(null);
  /** The status a thread is about: larger text, the full date, no link to itself. */
  readonly focus = input(false);
  protected readonly feed = inject(HomeFeed);
  private readonly router = inject(Router);
  protected readonly status = computed(() => shown(this.row()));
  protected readonly folded = computed(() => this.feed.folded(this.status()));
  protected readonly hidden = computed(() => this.feed.hidden(this.status()));
  protected readonly mediaState = computed(() => mediaState(this.status(), this.folded(), this.hidden()));
  protected readonly visibility = computed(() => VISIBILITY[this.status().visibility] ?? null);
  protected readonly time = computed(() => shortTime(this.status().createdAt, Date.now()));
  protected readonly media = computed(() => this.status().media.slice(0, 4));
  protected readonly authorName = authorName;
  protected readonly handle = handle;
  protected readonly pollShare = pollShare;
  protected readonly profileLink = profileLink;
  /** Mastodon's HTML carries no images of its own; an `<img>` in it stays a label. */

  protected readonly shortTime = shortTime;
  protected readonly counted = counted;
  protected readonly now = Date.now();

  /**
   * What a quote preview says of its media. NON-STANDARD: Mastodon web draws the quoted post's images and video
   * (blurred when sensitive) and "Audio file (duration)"; this preview names them for now.
   */
  protected quoteMedia(quote: MastodonStatus): string | null {
    const media = quote.media;
    if (!media.length) return null;
    if (media.some(item => item.kind === "audio")) return "Audio file";
    const what = media.some(item => item.kind === "video" || item.kind === "gifv") ? "Video" : media.length === 1 ? "Image" : `${media.length} images`;
    return quote.sensitive ? `${what} • Sensitive` : what;
  }

  /** The quote card opens the quoted post, unless the click was on its own links or ended a selection. */
  protected openQuote(event: MouseEvent, id: string): void {
    event.stopPropagation();
    if ((event.target as Element | null)?.closest("a, button") || window.getSelection()?.toString()) return;
    void this.router.navigate(["/mastodon/statuses", id]);
  }

  protected open(event: MouseEvent): void {
    // Links and buttons have their own destination (profile, thread, media, later the actions); only the rest of the
    // card opens the thread, and not when the click ended a text selection.
    if (this.focus() || (event.target as Element | null)?.closest("a, button")) return;
    if (window.getSelection()?.toString()) return;
    void this.router.navigate(["/mastodon/statuses", this.status().id]);
  }

  protected toggleText(event: Event): void {
    event.stopPropagation();
    this.feed.setText(this.status(), this.folded());
  }

  protected readonly focusPosition = focusPosition;
  /** The attachment whose description is open (Mastodon's ALT popover); one at a time. */
  protected readonly altOpen = signal<string | null>(null);

  protected toggleAlt(event: Event, id: string, button: HTMLElement): void {
    event.stopPropagation();
    const opening = this.altOpen() !== id;
    this.altOpen.set(opening ? id : null);
    // As Mastodon web's AltTextBadge: the panel takes focus once it is drawn.
    if (opening) setTimeout(() => button.parentElement?.querySelector<HTMLElement>(".alt-text")?.focus());
  }

  protected closeAlt(event: Event, button: HTMLElement): void {
    if (this.altOpen() === null) return;
    event.stopPropagation();
    this.altOpen.set(null);
    button.focus();
  }

  protected setMedia(event: Event, open: boolean): void {
    event.stopPropagation();
    this.feed.setMedia(this.status(), open);
  }

  protected openMedia(event: Event, media: MastodonMedia): void {
    event.stopPropagation();
    const url = media.url ?? media.previewUrl;
    if (url) void openUrl(url).catch(() => {});
  }

  protected openLink(event: Event, url: string | null): void {
    event.stopPropagation();
    if (url) void openUrl(url).catch(() => {});
  }

  /** The tile's shape: the image's own for one, squares in a grid. */
  protected ratio(media: MastodonMedia): string | null {
    if (this.media().length !== 1) return null;
    return media.width && media.height ? `${media.width} / ${media.height}` : "16 / 9";
  }
}
