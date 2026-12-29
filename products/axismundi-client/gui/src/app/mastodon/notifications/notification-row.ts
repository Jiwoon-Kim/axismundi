import { Component, computed, input } from "@angular/core";
import { DatePipe, NgTemplateOutlet } from "@angular/common";
import { RouterLink } from "@angular/router";
import { MatIcon } from "@angular/material/icon";
import { MatTooltip } from "@angular/material/tooltip";
import { ApImageComponent } from "../../activitypub/ap-image.component";
import { MastodonText } from "../timeline/mastodon-content";
import { MastodonQuote } from "../timeline/mastodon-quote";
import { StatusCard } from "../timeline/status-card";
import { authorName, profileLink, shortTime } from "../timeline/timeline-model";
import { GROUP_AVATARS, type MastodonNotificationGroup, notificationIcon, notificationLabel, notificationLayout } from "./notification-model";

/**
 * One notification as Mastodon web draws it (notifications_v2/components). About a post someone wrote to or for
 * the reader (mention, quote, a followed account's new post): a one-line header, then the post itself. About what
 * others did (likes, boosts, follows): the icon, up to 8 avatars, the sentence and its time, and a two-line preview
 * of the post. Avatars and names open the profile; the post opens its thread.
 */
@Component({
  selector: "app-mastodon-notification",
  imports: [DatePipe, NgTemplateOutlet, RouterLink, MatIcon, MatTooltip, ApImageComponent, MastodonText, MastodonQuote, StatusCard],
  templateUrl: "./notification-row.html",
  styleUrl: "./notification-row.css",
  host: {"[class.none]": "layout() === 'none'"},
})
export class NotificationRow {
  readonly group = input.required<MastodonNotificationGroup>();
  /** The signed-in account's id: a reply to it reads "Reply", its own poll "Your poll has ended". */
  readonly me = input<string | null>(null);
  readonly domain = input("");
  readonly connectionId = input<number | null>(null);
  protected readonly layout = computed(() => notificationLayout(this.group()));
  protected readonly icon = computed(() => notificationIcon(this.group(), this.me()));
  protected readonly label = computed(() => notificationLabel(this.group(), this.me(), this.domain()));
  protected readonly avatars = computed(() => this.group().accounts.slice(0, GROUP_AVATARS));
  protected readonly direct = computed(() => this.group().status?.visibility === "direct");
  protected readonly authorName = authorName;
  protected readonly profileLink = profileLink;
  protected readonly shortTime = shortTime;
  protected readonly now = Date.now();
}
