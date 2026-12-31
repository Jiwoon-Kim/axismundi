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
import { MastodonQuote } from "./mastodon-quote";
import { HashtagBar } from "../hashtag/hashtag-bar";
import { HomeFeed } from "./home-feed";
import { MatDialog } from "@angular/material/dialog";
import { openMediaViewer } from "../media/media-viewer";
import { viewerItem, type ViewerStart, viewerStart } from "../media/media-viewer-model";
import { formatTime } from "../media/audio-player-model";
import { AudioPlayer } from "../media/audio-player";
import { VideoPlayer } from "../media/video-player";
import { MastodonServer } from "../mastodon-server";
import { boostButton } from "./interaction-model";
import { InteractionStore } from "./interaction-store";
import { type StatusContext, filterList, filterTitles, filterVerdict } from "./filter-model";
import { filterClock } from "./filter-clock";
import { Composer } from "../compose/composer";
import { type MastodonAuthor, type MastodonMedia, type MastodonStatus, VISIBILITY, replyLine, authorName, counted, focusPosition, galleryRatio, handle, mediaState, pollShare,
  profileLink, shortTime, shown } from "./timeline-model";

/**
 * One Mastodon status as a feed reads it: who, when, the warning and text, media, link card, poll and quote. A boost
 * shows the boosted status under a "boosted" line. Read only: the counts are shown, not acted on. The display parts
 * (sanitized body, image loader) are the ActivityPub reader's; what they show is read from Mastodon's fields here.
 */
@Component({
  selector: "app-mastodon-status",
  imports: [DatePipe, RouterLink, MatButton, MatIconButton, MatIcon, MatTooltip, ApImageComponent, MastodonBlurhash, AudioPlayer, VideoPlayer, MastodonContent, MastodonQuote, MastodonText, HashtagBar],
  templateUrl: "./status-card.html",
  styleUrl: "./status-card.css",
})
export class StatusCard {
  readonly row = input.required<MastodonStatus>();
  readonly domain = input("");
  readonly connectionId = input<number | null>(null);
  /** The status a thread is about: larger text, the full date, no link to itself. */
  readonly focus = input(false);
  /** Where the status is read: which of the account's filters apply, and whether a hiding one warns instead. */
  readonly context = input.required<StatusContext>();
  /** Mastodon web's `showThread`: Home and profile timelines draw the reply line; elsewhere it is not drawn. */
  readonly showThread = input(false);
  /** Accounts the list already holds, for the reply line's name (no request is made for it). */
  readonly accounts = input<ReadonlyMap<string, MastodonAuthor>>(new Map());
  protected readonly reply = computed(() => this.showThread() ? replyLine(this.status(), this.accounts()) : null);
  protected readonly feed = inject(HomeFeed);
  private readonly router = inject(Router);
  private readonly dialogs = inject(MatDialog);
  private readonly composer = inject(Composer);
  protected readonly interactions = inject(InteractionStore);
  private readonly server = inject(MastodonServer);
  /** The status shown, with this account's likes and boosts as the shared store has them (every screen agrees). */
  protected readonly status = computed(() => this.interactions.apply(shown(this.row())));
  protected readonly boost = computed(() => boostButton(this.status(), this.server.summary()?.me?.id ?? null));
  protected readonly folded = computed(() => this.feed.folded(this.status()));
  /** The account's filters on this status, in this place (the list has already left out one they hide). */
  private readonly filterNow = filterClock(this.row);
  protected readonly verdict = computed(() => filterVerdict(this.row(), this.context(), this.server.summary()?.me?.id ?? null, this.filterNow()));
  /** "Show post" past a matched filter: this card only, as Mastodon web's useToggle, and not kept. */
  protected readonly filterOpen = signal(false);
  protected readonly concealed = computed(() => this.verdict().action !== null && !this.filterOpen());
  protected readonly filterList = filterList;
  protected readonly filterTitles = filterTitles;
  /**
   * "Show" past a blurring filter: this card only, as Mastodon web's filterMediaDisabled toggle. It is not the feed's
   * per-status media choice, so media opened elsewhere (a thread, where the filter may not apply) stay blurred here.
   */
  private readonly filterMediaOpen = signal(false);
  protected readonly hidden = computed(() => this.verdict().media.length ? !this.filterMediaOpen() : this.feed.hidden(this.status()));
  protected readonly mediaState = computed(() => mediaState(this.status(), this.folded(), this.hidden()));
  /** A status's one video, shown, with a file to play: the card plays it (Mastodon web's Video); a GIFV is a tile. */
  protected readonly videoPlayer = computed(() => {
    const media = this.media();
    return this.mediaState() === "shown" && media.length === 1 && media[0]!.kind === "video" && media[0]!.url ? media[0]! : null;
  });
  /** A shown audio attachment with a file to play: the card plays it (Mastodon web's Audio), the rest open outside. */
  protected readonly player = computed(() => {
    const media = this.media();
    return this.mediaState() === "shown" && media.length === 1 && media[0]!.kind === "audio" && media[0]!.url ? media[0]! : null;
  });
  protected readonly visibility = computed(() => VISIBILITY[this.status().visibility] ?? null);
  protected readonly time = computed(() => shortTime(this.status().createdAt, Date.now()));
  protected readonly media = computed(() => this.status().media.slice(0, 4));
  protected readonly galleryRatio = computed(() => galleryRatio(this.media()));
  protected readonly authorName = authorName;
  protected readonly handle = handle;
  protected readonly pollShare = pollShare;
  protected readonly profileLink = profileLink;
  /** Mastodon's HTML carries no images of its own; an `<img>` in it stays a label. */

  protected readonly shortTime = shortTime;
  protected readonly counted = counted;
  protected readonly now = Date.now();

  protected open(event: MouseEvent): void {
    // Links and buttons have their own destination (profile, thread, media, later the actions); only the rest of the
    // card opens the thread, and not when the click ended a text selection.
    if (this.focus() || (event.target as Element | null)?.closest("a, button")) return;
    if (window.getSelection()?.toString()) return;
    void this.router.navigate(["/mastodon/statuses", this.status().id]);
  }

  protected toggleFilter(event: Event): void {
    event.stopPropagation();
    this.filterOpen.update(open => !open);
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
    if (this.verdict().media.length) this.filterMediaOpen.set(open);
    else this.feed.setMedia(this.status(), open);
  }

  protected openMedia(event: Event, media: MastodonMedia): void {
    event.stopPropagation();
    // An image, video or GIFV opens in the viewer with the status's others, in its order (Mastodon web's media modal);
    // audio opens outside, as it does not step with pictures. The card has already
    // decided the media may be shown: the button is disabled while they are hidden.
    const start = this.mediaState() === "shown" ? viewerStart(this.status().media, media) : null;
    if (start) {
      openMediaViewer(this.dialogs, {...start, connectionId: this.connectionId()});
      return;
    }
    const url = media.url ?? media.previewUrl;
    if (url) void openUrl(url).catch(() => {});
  }

  /** "Expand video": the viewer goes on with the one video where the card stopped (Mastodon's VIDEO modal). */
  protected expandVideo(video: MastodonMedia, start: ViewerStart): void {
    openMediaViewer(this.dialogs, {items: [viewerItem(video)], index: 0, connectionId: this.connectionId(), start});
  }

  /** A video's length on its tile, in whole seconds as Mastodon's (formatTime(Math.floor(duration))). */
  protected length(seconds: number): string {
    return formatTime(Math.floor(seconds));
  }

  /** Mastodon web's reply button: the composer, replying to the post shown (a boost's post, not the boost). */
  protected replyTo(event: Event): void {
    event.stopPropagation();
    void this.composer.openReply(this.status());
  }

  protected like(event: Event): void {
    event.stopPropagation();
    this.interactions.toggleLike(this.status());
  }

  protected reblog(event: Event): void {
    event.stopPropagation();
    if (!this.boost().disabled) this.interactions.toggleBoost(this.status());
  }

  protected openLink(event: Event, url: string | null): void {
    event.stopPropagation();
    if (url) void openUrl(url).catch(() => {});
  }

}
