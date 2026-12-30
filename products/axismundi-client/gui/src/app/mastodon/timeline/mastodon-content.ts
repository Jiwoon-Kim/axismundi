import { Component, ElementRef, effect, inject, input, signal, viewChild } from "@angular/core";
import { MatMenuTrigger } from "@angular/material/menu";
import { HashtagMenu } from "../hashtag/hashtag-menu";
import { Router } from "@angular/router";
import { invoke } from "@tauri-apps/api/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import DOMPurify from "dompurify";
import { type MastodonEmoji, emojiParts, keptClasses } from "./mastodon-content-model";
import { hashtagOf, tagName } from "../hashtag/hashtag-model";
import { type MastodonMention, type MastodonTag, profileLink } from "./timeline-model";

function httpUrl(value: string | null): URL | null {
  const url = value ? URL.parse(value) : null;
  return url && ["http:", "https:"].includes(url.protocol) && !url.username && !url.password ? url : null;
}

/** The reader asked the system for less motion, or to save data: emoji stay still. */
function stillPreferred(): boolean {
  const connection = (navigator as Navigator & {connection?: {saveData?: boolean}}).connection;
  return matchMedia("(prefers-reduced-motion: reduce)").matches || connection?.saveData === true;
}

/** Blob URLs made for one render, revoked together; loads that finish after it are dropped. */
class Loads {
  disposed = false;
  private readonly urls = new Set<string>();
  private readonly pending = new Map<string, Promise<ArrayBuffer>>();
  constructor(private readonly connectionId: number | null) {}

  /**
   * The shortcode as text until its image arrives, and after a failure. The image is the emoji's own `url`, animated if
   * it is; its `static_url` only when the reader asked the system for less motion or to save data, or when `url` cannot
   * be read (as Mastodon web falls back to it on an error).
   * NON-STANDARD: Mastodon web shows `static_url` unless the account's "auto_play" setting (off by default) is on, and
   * animates an emoji only while the pointer is over it; this client animates by default.
   */
  emoji(emoji: MastodonEmoji): HTMLElement {
    const code = `:${emoji.shortcode}:`;
    const label = document.createElement("span");
    label.textContent = code;
    const still = httpUrl(emoji.staticUrl), moving = httpUrl(emoji.url);
    const candidates = [...(stillPreferred() ? [still] : [moving, still])]
      .filter((url): url is URL => !!url && url.protocol === "https:")
      .filter((url, index, all) => all.findIndex(other => other.href === url.href) === index);
    if (!candidates.length) return label;
    const read = (url: URL) => {
      let request = this.pending.get(url.href);
      if (!request) {
        // The shared remote-image loader: no credentials, raster and size checks. It decides nothing about emoji.
        request = invoke<ArrayBuffer>("read_ap_image", {url: url.href, followRedirects: false, connectionId: this.connectionId});
        this.pending.set(url.href, request);
      }
      return request;
    };
    const request = candidates.slice(1).reduce((first, next) => first.catch(() => read(next)), read(candidates[0]!));
    void request.then(bytes => {
      if (this.disposed) return;
      const img = document.createElement("img");
      img.className = "custom-emoji";
      img.alt = code;
      img.title = code;
      img.draggable = false;
      const objectUrl = URL.createObjectURL(new Blob([bytes]));
      this.urls.add(objectUrl);
      img.src = objectUrl;
      label.replaceWith(img);
    }).catch(() => {});
    return label;
  }

  /** `text` with the declared emoji as images. */
  text(text: string, emojis: readonly MastodonEmoji[]): Node[] {
    return emojiParts(text, emojis).map(part => "emoji" in part ? this.emoji(part.emoji) : document.createTextNode(part.text));
  }

  dispose(): void {
    this.disposed = true;
    for (const url of this.urls) URL.revokeObjectURL(url);
  }
}

const EMOJI_STYLE = `.custom-emoji { display: inline-block; block-size: 1.25em; inline-size: auto; max-inline-size: 3em;
  object-fit: contain; vertical-align: -0.25em; margin-inline: 0.05em; }`;

/** Mastodon's own HTML subset (`Sanitize::Config::MASTODON_STRICT`); it has no images: media come as attachments. */
function sanitize(html: string): DocumentFragment {
  // Parse only inside a template, so nothing in the markup is fetched.
  const inert = new DOMParser().parseFromString("", "text/html");
  const template = inert.createElement("template");
  template.innerHTML = html;
  const fragment = DOMPurify.sanitize(template.content, {
    ALLOWED_TAGS: ["p", "br", "span", "a", "del", "s", "pre", "blockquote", "code", "b", "strong", "u", "i", "em", "ul", "ol", "li",
      "ruby", "rt", "rp"],
    ALLOWED_ATTR: ["href", "class", "lang", "translate", "start", "reversed", "value"],
    ALLOW_DATA_ATTR: false,
    ALLOW_ARIA_ATTR: false,
    RETURN_DOM_FRAGMENT: true,
  });
  for (const element of fragment.querySelectorAll("[class]")) {
    const kept = keptClasses(element.getAttribute("class") ?? "");
    if (kept) element.setAttribute("class", kept); else element.removeAttribute("class");
  }
  for (const link of fragment.querySelectorAll("a")) {
    if (!httpUrl(link.getAttribute("href"))) link.removeAttribute("href");
  }
  return fragment;
}

/**
 * A Mastodon status's content, a bio or a field value, read as Mastodon web reads it: the server's HTML subset,
 * shortened links (`invisible` / `ellipsis`), the entity's own custom emoji, and mentions matched against the
 * status's `mentions` opening the in-app profile, and hashtags opening Mastodon web's hashtag menu
 * (components/hashtag_menu.tsx). Other links open outside.
 */
@Component({
  selector: "app-mastodon-content",
  imports: [MatMenuTrigger, HashtagMenu],
  template: `<div #body class="content" dir="auto" [attr.lang]="language()" (click)="open($event)" (auxclick)="open($event)"></div>
    <!-- The menu opens at the clicked link: this box is moved over it first. -->
    <span class="menu-at" aria-hidden="true" [style.inset-inline-start.px]="menuAt().x" [style.inset-block-start.px]="menuAt().y"
      [style.inline-size.px]="menuAt().width" [style.block-size.px]="menuAt().height"
      [matMenuTriggerFor]="tagMenu.panel()" [matMenuTriggerRestoreFocus]="false" (menuClosed)="menuClosed()"></span>
    <app-mastodon-hashtag-menu #tagMenu [name]="menuTag()" />`,
  styles: `:host { display: block; position: relative; } .content { overflow-wrap: anywhere; }
    .menu-at { position: absolute; pointer-events: none; visibility: hidden; }
    :host ::ng-deep .invisible { font-size: 0; line-height: 0; display: inline-block; inline-size: 0; block-size: 0; overflow: hidden; }
    :host ::ng-deep .ellipsis::after { content: "…"; }
    :host ::ng-deep ${EMOJI_STYLE}`,
})
export class MastodonContent {
  private readonly router = inject(Router);
  readonly html = input.required<string>();
  readonly language = input<string | null>(null);
  readonly emojis = input<readonly MastodonEmoji[]>([]);
  /** The status's mentions; a bio has none, so its mention links open outside. */
  readonly mentions = input<readonly MastodonMention[]>([]);
  /** The status's hashtags, for the server's spelling of a tag link; a bio has none. */
  readonly tags = input<readonly MastodonTag[]>([]);
  readonly connectionId = input<number | null>(null);
  /** The status shows its quote, so the "RE: link" fallback line goes, as Mastodon web removes it. */
  readonly quoted = input(false);
  private readonly body = viewChild.required<ElementRef<HTMLDivElement>>("body");
  private readonly trigger = viewChild.required(MatMenuTrigger);
  protected readonly menuTag = signal<string | null>(null);
  protected readonly menuAt = signal({x: 0, y: 0, width: 0, height: 0});
  /** The link the menu opened from, to give focus back to. */
  private menuFrom: HTMLElement | null = null;

  constructor() {
    effect(onCleanup => {
      const target = this.body().nativeElement;
      const contents = sanitize(this.html());
      if (this.quoted()) contents.querySelector(".quote-inline")?.remove();
      // An entity read before emoji were carried has none.
      const emojis = this.emojis() ?? [];
      const loads = new Loads(this.connectionId());
      onCleanup(() => { loads.dispose(); target.replaceChildren(); });
      if (emojis.length) {
        const walker = document.createTreeWalker(contents, NodeFilter.SHOW_TEXT);
        const nodes: Text[] = [];
        while (walker.nextNode()) {
          const node = walker.currentNode as Text;
          if (!node.parentElement?.closest("code, pre")) nodes.push(node);
        }
        for (const node of nodes) {
          const parts = loads.text(node.data, emojis);
          if (parts.length !== 1 || !(parts[0] instanceof Text)) node.replaceWith(...parts);
        }
      }
      // Mastodon web makes a hashtag link a menu button.
      for (const link of contents.querySelectorAll("a[href]")) {
        if (hashtagOf(link.textContent ?? "", link.previousSibling?.textContent ?? null)) link.setAttribute("aria-haspopup", "menu");
      }
      target.replaceChildren(contents);
    });
  }

  protected open(event: MouseEvent): void {
    const anchor = (event.target as Element | null)?.closest("a[href]");
    if (!anchor) return;
    event.preventDefault();
    const hashtag = hashtagOf(anchor.textContent ?? "", anchor.previousSibling?.textContent ?? null);
    // A plain click opens the menu; a middle or modified click opens the link, as Mastodon web's MenuTriggerText.
    if (hashtag && event.type === "click" && event.button === 0 && !event.ctrlKey && !event.metaKey) {
      const box = anchor.getBoundingClientRect(), host = this.body().nativeElement.parentElement!.getBoundingClientRect();
      this.menuAt.set({x: box.left - host.left, y: box.top - host.top, width: box.width, height: box.height});
      this.menuTag.set(tagName(hashtag, this.tags()));
      this.menuFrom = anchor as HTMLElement;
      this.trigger().openMenu();
      return;
    }
    const url = httpUrl(anchor.getAttribute("href"));
    if (!url) return;
    const mention = this.mentions().find(mention => mention.url === url.href);
    if (mention) void this.router.navigate(profileLink(mention.id));
    else void openUrl(url.href).catch(() => {});
  }

  protected menuClosed(): void {
    if (this.menuFrom?.isConnected) this.menuFrom.focus();
    this.menuFrom = null;
  }
}

/** Plain Mastodon text (a display name, a content warning, a poll option) with the entity's own custom emoji. */
@Component({
  selector: "app-mastodon-text",
  template: "",
  styles: `:host { display: inline; } :host ::ng-deep ${EMOJI_STYLE}`,
})
export class MastodonText {
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  readonly text = input.required<string>();
  readonly emojis = input<readonly MastodonEmoji[]>([]);
  readonly connectionId = input<number | null>(null);

  constructor() {
    effect(onCleanup => {
      const host = this.host.nativeElement;
      const loads = new Loads(this.connectionId());
      onCleanup(() => { loads.dispose(); host.replaceChildren(); });
      host.replaceChildren(...loads.text(this.text() ?? "", this.emojis() ?? []));
    });
  }
}
