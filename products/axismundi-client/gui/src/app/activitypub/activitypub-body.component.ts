import { Component, ElementRef, effect, input, output, viewChild } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import DOMPurify from "dompurify";
import type { DisplayImage, Mention } from "./collection-resource";
import { mentionParts } from "./composer-model";
import { MatTooltip } from "@angular/material/tooltip";
import { MatButton } from "@angular/material/button";

function httpUrl(value: string | null): URL | null {
  const url = value ? URL.parse(value) : null;
  return url && ["http:", "https:"].includes(url.protocol) && !url.username && !url.password ? url : null;
}

/** Parse only inside a template: a bare DOMParser document can still request image URLs. */
export function sanitizeActivitypubHtml(html: string): DocumentFragment {
  const inert = new DOMParser().parseFromString("", "text/html");
  const template = inert.createElement("template");
  template.innerHTML = html;
  return DOMPurify.sanitize(template.content, {
    ALLOWED_TAGS: ["p", "br", "a", "strong", "b", "em", "i", "u", "s", "ul", "ol", "li",
      "blockquote", "pre", "code", "span", "div", "img"],
    ALLOWED_ATTR: ["href", "src", "alt", "lang", "dir"],
    ALLOW_DATA_ATTR: false,
    ALLOW_ARIA_ATTR: false,
    RETURN_DOM_FRAGMENT: true,
  });
}

/** The `src` of every `<img>` the sanitized body would show, in order. */
export function inlineImageSources(html: string): string[] {
  return [...sanitizeActivitypubHtml(html).querySelectorAll("img")].flatMap(img => img.getAttribute("src") ?? []);
}

@Component({
  selector: "app-activitypub-body",
  imports: [MatTooltip, MatButton],
  template: `<div #body class="content" [class.plain]="mediaType() === 'text/plain'" dir="auto"
    [attr.lang]="language()" (click)="open($event)" (auxclick)="open($event)"></div>
    @if (mentionList() && mentions().length) {
      <nav aria-label="Mentions">
        @for (mention of mentions(); track $index) {
          <button matButton [matTooltip]="mention.name.startsWith('@') ? mention.href : 'Not auto-linked in the body: ' + mention.href"
            (click)="mentionOpen.emit(mention.href)">{{ mention.name || mention.href }}</button>
        }
      </nav>
    }`,
  // HTML collapses its own source whitespace; only text/plain keeps line breaks. Set on both so neither inherits
  // a pre-wrap from the screen around it.
  styles: ":host { display: block; } .content { overflow-wrap: anywhere; white-space: normal; } .content.plain { white-space: pre-wrap; }",
})
export class ActivitypubBodyComponent {
  readonly text = input<string | null>(null);
  readonly mediaType = input<string | null>(null);
  readonly language = input<string | null>(null);
  readonly images = input<readonly DisplayImage[]>([]);
  readonly mentions = input<readonly Mention[]>([]);
  /** The list of mentions under the body. Off where the caller already draws `tag` (the single-document layout). */
  readonly mentionList = input(true);
  readonly mentionOpen = output<string>();
  readonly followRedirects = input(false);
  /** The connection showing the document: only its server may be on a private network. */
  readonly connectionId = input<number | null>(null);
  /** `declared` is true for the document's own media and false for an `<img>` in its HTML. */
  readonly allowImage = input.required<(url: string, declared: boolean) => boolean>();
  readonly policyKey = input.required<unknown>();
  /** Takes a link the app opens itself (a mention as an in-app profile); true when it did. Others open outside. */
  readonly linkOpen = input<((href: string) => boolean) | null>(null);
  private readonly body = viewChild<ElementRef<HTMLDivElement>>("body");

  constructor() {
    effect((onCleanup) => {
      this.policyKey();
      const target = this.body()?.nativeElement;
      if (!target) return;
      const allowed = this.allowImage();
      const followRedirects = this.followRedirects();
      const connectionId = this.connectionId();
      const mime = this.mediaType();
      const text = this.text() ?? "";
      const contents = mime === "text/html" ? sanitizeActivitypubHtml(text) : document.createDocumentFragment();
      if (mime === "text/plain") contents.append(document.createTextNode(text));
      const mentions = this.mentions();
      if (mentions.length) {
        const walker = document.createTreeWalker(contents, NodeFilter.SHOW_TEXT);
        const nodes: Text[] = [];
        while (walker.nextNode()) {
          const node = walker.currentNode as Text;
          if (!node.parentElement?.closest("a, code, pre")) nodes.push(node);
        }
        for (const node of nodes) {
          const parts = mentionParts(node.data, mentions);
          if (!parts.some(part => part.href)) continue;
          node.replaceWith(...parts.map(part => {
            if (!part.href) return document.createTextNode(part.text);
            const link = document.createElement("a");
            link.href = part.href;
            link.dataset["apMention"] = part.href;
            link.textContent = part.text;
            return link;
          }));
        }
      }
      const blobUrls = new Set<string>();
      const pending = new Map<string, Promise<ArrayBuffer>>();
      let disposed = false;
      onCleanup(() => {
        disposed = true;
        target.replaceChildren();
        for (const url of blobUrls) URL.revokeObjectURL(url);
      });
      const placeholder = (src: string | null, alt: string, declared: boolean, avatar = false): HTMLSpanElement => {
        const label = document.createElement("span");
        label.textContent = alt || "Image not loaded";
        const url = httpUrl(src);
        if (!url || url.protocol !== "https:" || !allowed(url.href, declared)) return label;
        let request = pending.get(url.href);
        if (!request) {
          request = invoke<ArrayBuffer>("read_ap_image", {url: url.href, followRedirects, connectionId});
          pending.set(url.href, request);
        }
        void request.then(bytes => {
          if (disposed) return;
          const img = document.createElement("img");
          img.alt = alt;
          img.style.maxInlineSize = "100%";
          if (avatar) {
            img.style.inlineSize = "64px";
            img.style.blockSize = "64px";
            img.style.objectFit = "cover";
          }
          const objectUrl = URL.createObjectURL(new Blob([bytes]));
          blobUrls.add(objectUrl);
          img.src = objectUrl;
          label.replaceWith(img);
        }).catch(() => {
          if (!disposed) label.textContent = alt ? alt + " (image unavailable)" : "Image unavailable";
        });
        return label;
      };
      for (const link of contents.querySelectorAll("a")) {
        if (!httpUrl(link.getAttribute("href"))) link.removeAttribute("href");
      }
      for (const img of contents.querySelectorAll("img")) {
        img.replaceWith(placeholder(img.getAttribute("src"), img.getAttribute("alt") ?? "", false));
      }
      const header = document.createDocumentFragment();
      for (const {url, alt, role} of this.images()) {
        const row = document.createElement("p");
        row.append(placeholder(url, alt, true, role === "icon"));
        (role === "attachment" ? contents : header).append(row);
      }
      target.replaceChildren(header, contents);
    });
  }

  protected open(event: MouseEvent): void {
    const anchor = (event.target as Element | null)?.closest("a[href]");
    if (!anchor) return;
    event.preventDefault();
    const mention = (anchor as HTMLAnchorElement).dataset["apMention"];
    if (mention) {
      this.mentionOpen.emit(mention);
      return;
    }
    const url = httpUrl(anchor.getAttribute("href"));
    if (url && this.linkOpen()?.(url.href)) return;
    if (url) void openUrl(url.href).catch(() => {});
  }
}
