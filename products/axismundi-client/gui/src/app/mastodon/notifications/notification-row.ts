import { Component, computed, inject, input } from "@angular/core";
import { DatePipe, NgTemplateOutlet } from "@angular/common";
import { RouterLink } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MatTooltip } from "@angular/material/tooltip";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MastodonText } from "../timeline/mastodon-content";
import { MastodonQuote } from "../timeline/mastodon-quote";
import { StatusCard } from "../timeline/status-card";
import { MastodonServer } from "../mastodon-server";
import { FollowButton } from "../accounts/follow-button";
import { authorName, profileLink, shortTime } from "../timeline/timeline-model";
import {
  GROUP_AVATARS, type MastodonNotificationGroup, followersText, notificationIcon, notificationLabel, notificationLayout, ungroupedLayout,
} from "./notification-model";

/**
 * One notification as Mastodon web draws it (notifications_v2/components). About a post someone wrote to or for
 * the reader (mention, quote, a followed account's new post): a one-line header, then the post itself. About what
 * others did (likes, boosts, follows): the icon, up to 8 avatars, the sentence and its time, and a two-line preview
 * of the post. Avatars and names open the profile; the post opens its thread.
 */
@Component({
  selector: "app-mastodon-notification",
  imports: [DatePipe, NgTemplateOutlet, RouterLink, MatIcon, MatTooltip, ApImageComponent, MastodonText, MastodonQuote, StatusCard, FollowButton],
  templateUrl: "./notification-row.html",
  styleUrl: "./notification-row.css",
  host: {"[class.none]": "layout() === 'none'", "[class.unread]": "unread() && layout() !== 'none'", "[class.legacy]": "ungrouped()"},
})
export class NotificationRow {
  readonly group = input.required<MastodonNotificationGroup>();
  /** The signed-in account's id: a reply to it reads "Reply", its own poll "Your poll has ended". */
  readonly me = input<string | null>(null);
  readonly domain = input("");
  readonly connectionId = input<number | null>(null);
  /** Above the account's read marker: Mastodon web's line along the start edge. */
  readonly unread = input(false);
  /** Drawn as Mastodon web's older ungrouped notification, as its filtered sender's page does. */
  readonly ungrouped = input(false);
  private readonly server = inject(MastodonServer);
  /**
   * A notification about a post a filter hides in notifications is not drawn (Mastodon web's NotificationWithStatus
   * returns nothing for it); a like or a boost is of the reader's own post, which no filter takes.
   */
  protected readonly layout = computed(() => {
    const group = this.group();
    const layout = this.ungrouped() ? ungroupedLayout(group) : notificationLayout(group);
    if ((layout === "status" || layout === "bare") && group.status
      && this.server.hides(group.status, "notifications")) return "none";
    return layout;
  });
  protected readonly icon = computed(() => {
    // The ungrouped follow request has Mastodon web's single person icon (notification.jsx PersonIcon).
    if (this.ungrouped() && this.group().kind === "follow_request") return "person";
    return notificationIcon(this.group(), this.me());
  });
  protected readonly followers = followersText;
  protected readonly label = computed(() => notificationLabel(this.group(), this.me(), this.domain()));
  protected readonly avatars = computed(() => this.group().accounts.slice(0, GROUP_AVATARS));
  protected readonly direct = computed(() => this.group().status?.visibility === "direct");
  protected readonly authorName = authorName;
  protected readonly profileLink = profileLink;
  protected readonly shortTime = shortTime;
  protected readonly now = Date.now();
}
