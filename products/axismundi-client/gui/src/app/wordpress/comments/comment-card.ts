import { Component, ElementRef, computed, effect, input, viewChild } from "@angular/core";
import { DatePipe } from "@angular/common";
import { RouterLink } from "@angular/router";
import { openUrl } from "@tauri-apps/plugin-opener";
import DOMPurify from "dompurify";
import { MatIcon } from "@angular/material/icon";
import { MatIconButton } from "@angular/material/button";
import { MatTooltip } from "@angular/material/tooltip";
import { ContactAvatar } from "../../contacts/contact-avatar";
import { plainText } from "../media/media-model";
import { avatarFor } from "../users/users-model";
import { type WpComment, commentAuthor, guestIpMark, parentPost, registeredAuthor, statusLabel } from "./comments-model";

/**
 * A comment body, inline. WordPress filters comment HTML down to its small comment allowlist (kses): links, emphasis,
 * quotes, code. This keeps that much and no more (no images, no styles), in an inert template, so a feed of many
 * comments needs no frame per card. Links open in the system browser.
 */
export function sanitizeCommentHtml(html: string): DocumentFragment {
  const template = new DOMParser().parseFromString("", "text/html").createElement("template");
  template.innerHTML = html;
  return DOMPurify.sanitize(template.content, {
    ALLOWED_TAGS: ["p", "br", "a", "abbr", "acronym", "b", "blockquote", "cite", "code", "del", "em", "i", "q", "s",
      "strike", "strong", "ul", "ol", "li", "pre"],
    ALLOWED_ATTR: ["href", "title", "cite", "datetime", "lang", "dir"],
    ALLOW_DATA_ATTR: false,
    ALLOW_ARIA_ATTR: false,
    RETURN_DOM_FRAGMENT: true,
  });
}

/**
 * One WordPress comment as an M3 card (docs/BRIEF-WP-REST-USERS-COMMENTS.md, Comments feed): who wrote it (a Users
 * link only for a registered author; a guest is a name), the body, and below it the post it answers and when. The
 * feed, the thread under a post and the single comment page all use it.
 */
@Component({
  selector: "app-comment-card",
  imports: [DatePipe, RouterLink, MatIcon, MatIconButton, MatTooltip, ContactAvatar],
  template: `
    <header>
      <app-contact-avatar class="avatar" [name]="author()" [source]="avatar()" />
      <div class="who">
        @if (userId(); as id) {
          <a class="name" [routerLink]="['/wordpress/users', id]">{{ author() }}</a>
        } @else {
          <span class="name">{{ author() }}@if (ipMark(); as mark) { <span class="ip-mark">({{ mark }})</span> }</span>
        }
        @if (replyTo()) { <span class="reply-to">replying to {{ replyTo() }}</span> }
      </div>
      @if (status(); as label) { <span class="status">{{ label }}</span> }
    </header>
    <div #body class="content" dir="auto" (click)="openLink($event)"></div>
    @if (comment().author_ip || comment().author_user_agent) {
      <details class="private">
        <summary>Sender details</summary>
        <dl>
          @if (comment().author_ip; as ip) { <dt>IP address</dt><dd>{{ ip }}</dd> }
          @if (comment().author_user_agent; as agent) { <dt>User agent</dt><dd>{{ agent }}</dd> }
        </dl>
      </details>
    }
    @if (orphan()) { <p class="orphan">The comment this replies to cannot be shown.</p> }
    <footer>
      <span class="context">
        @if (showPost()) {
          @if (postRoute(); as route) {
            <a [routerLink]="route" [queryParams]="{comment: comment().id}">{{ postTitle() }}</a>
          } @else { <span>{{ postTitle() }}</span> }
          ·
        }
        @if (when(); as instant) { <time [attr.datetime]="instant">{{ instant | date: "medium" }}</time> }
      </span>
      <span class="spacer"></span>
      @if (openRoute()) {
        <a matIconButton [routerLink]="['/wordpress/comments', comment().id]" aria-label="Open comment" matTooltip="Open comment">
          <mat-icon>open_in_full</mat-icon>
        </a>
      }
    </footer>`,
  styleUrl: "./comment-card.css",
  host: {"[attr.id]": "'comment-' + comment().id", "[class.highlight]": "highlight()"},
})
export class CommentCard {
  readonly comment = input.required<WpComment>();
  /** Show "on <post>" in the footer (the feed); the thread under the post leaves it out. */
  readonly showPost = input(true);
  readonly openRoute = input(true);
  readonly replyTo = input<string | null>(null);
  readonly orphan = input(false);
  readonly highlight = input(false);
  private readonly body = viewChild.required<ElementRef<HTMLDivElement>>("body");

  protected readonly author = computed(() => commentAuthor(this.comment()));
  protected readonly userId = computed(() => registeredAuthor(this.comment()));
  protected readonly ipMark = computed(() => guestIpMark(this.comment()));
  protected readonly avatar = computed(() => avatarFor(this.comment().author_avatar_urls, 80));
  protected readonly status = computed(() => statusLabel(this.comment().status));
  /** date_gmt as an instant (WordPress writes it without a zone), shown in the reader's own time zone. */
  protected readonly when = computed(() => {
    const gmt = this.comment().date_gmt;
    return gmt && /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/.test(gmt) ? `${gmt}Z` : null;
  });
  private readonly post = computed(() => parentPost(this.comment()));
  protected readonly postTitle = computed(() => {
    const {id, title} = this.post();
    return (title !== null ? plainText(title).trim() : "") || (id ? `Post #${id}` : "No post");
  });
  /** The post reader needs the post's type; without `_embed=up` (or when the post cannot be read) "post" is a guess. */
  protected readonly postRoute = computed(() => {
    const {id, type} = this.post();
    return id ? ["/wordpress/types", type ?? "post", id] : null;
  });

  constructor() {
    effect(() => {
      const target = this.body().nativeElement;
      target.replaceChildren(sanitizeCommentHtml(this.comment().content?.rendered ?? ""));
    });
  }

  protected openLink(event: MouseEvent): void {
    const anchor = (event.target as Element | null)?.closest("a[href]");
    if (!anchor) return;
    event.preventDefault();
    const href = anchor.getAttribute("href") ?? "";
    if (/^https?:\/\//i.test(href)) void openUrl(href).catch(() => undefined);
  }
}
