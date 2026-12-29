import { Component, computed, inject, input } from "@angular/core";
import { DatePipe } from "@angular/common";
import { Router, RouterLink } from "@angular/router";
import { openUrl } from "@tauri-apps/plugin-opener";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatIcon } from "@angular/material/icon";
import { MatTooltip } from "@angular/material/tooltip";
import { ActivitypubBodyComponent } from "../../activitypub/activitypub-body.component";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { HomeFeed } from "./home-feed";
import { type MastodonMedia, type MastodonStatus, VISIBILITY, authorName, handle, mediaState, mentioned, pollShare,
  profileLink, shortTime, shown } from "./timeline-model";

/**
 * One Mastodon status as a feed reads it: who, when, the warning and text, media, link card, poll and quote. A boost
 * shows the boosted status under a "boosted" line. Read only: the counts are shown, not acted on. The display parts
 * (sanitized body, image loader) are the ActivityPub reader's; what they show is read from Mastodon's fields here.
 */
@Component({
  selector: "app-mastodon-status",
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatTooltip, ActivitypubBodyComponent, ApImageComponent],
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
  /** A mention in the content opens the account's profile here; other links open outside. */
  protected readonly openMention = (href: string): boolean => {
    const mention = mentioned(this.status(), href);
    if (mention) void this.router.navigate(profileLink(mention.id));
    return !!mention;
  };
  /** Mastodon's HTML carries no images of its own; an `<img>` in it stays a label. */
  protected readonly noImages = () => false;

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
