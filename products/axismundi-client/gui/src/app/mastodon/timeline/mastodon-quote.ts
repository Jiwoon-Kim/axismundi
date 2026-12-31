import { Component, computed, inject, input, signal } from "@angular/core";
import { DatePipe } from "@angular/common";
import { Router, RouterLink } from "@angular/router";
import { MatButton } from "@angular/material/button";
import { MatTooltip } from "@angular/material/tooltip";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MastodonContent, MastodonText } from "./mastodon-content";
import { type MastodonStatus, authorName, profileLink, shortTime } from "./timeline-model";
import { type StatusContext, filterList, filterVerdict } from "./filter-model";
import { filterClock } from "./filter-clock";
import { MastodonServer } from "../mastodon-server";

/**
 * Mastodon web's QuotedStatus (components/status/quote.tsx): a post inside a card. The whole card opens it; its avatar
 * and name open the profile. Used for a quote in a post, and under a notification about a post (`clamp`: two lines of
 * the body, as Mastodon's Card clamp).
 */
@Component({
  selector: "app-mastodon-quote",
  imports: [DatePipe, RouterLink, MatButton, MatTooltip, ApImageComponent, MastodonContent, MastodonText],
  templateUrl: "./mastodon-quote.html",
  styleUrl: "./mastodon-quote.css",
})
export class MastodonQuote {
  readonly quote = input.required<MastodonStatus>();
  readonly connectionId = input<number | null>(null);
  readonly clamp = input(false);
  /** The place of the post holding the quote: the quoted post's filters apply as there (Mastodon web's contextType). */
  readonly context = input.required<StatusContext>();
  private readonly router = inject(Router);
  private readonly server = inject(MastodonServer);
  private readonly clock = filterClock(this.quote);
  protected readonly verdict = computed(() => filterVerdict(this.quote(), this.context(), this.server.summary()?.me?.id ?? null, this.clock()));
  /** "Show anyway" past a warning filter; a hiding one has no way past it here (Mastodon web's useQuoteError). */
  protected readonly revealed = signal(false);
  protected readonly filterList = filterList;

  protected reveal(event: Event): void {
    event.stopPropagation();
    this.revealed.set(true);
  }
  protected readonly authorName = authorName;
  protected readonly profileLink = profileLink;
  protected readonly shortTime = shortTime;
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

  /** Opens the quoted post, unless the click was on its own links or ended a selection. */
  protected open(event: MouseEvent): void {
    event.stopPropagation();
    if ((event.target as Element | null)?.closest("a, button") || window.getSelection()?.toString()) return;
    void this.router.navigate(["/mastodon/statuses", this.quote().id]);
  }
}
