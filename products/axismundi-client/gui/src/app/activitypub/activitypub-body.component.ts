import { Component, ElementRef, effect, input, viewChild } from "@angular/core";
import { invoke } from "@tauri-apps/api/core";
import { openUrl } from "@tauri-apps/plugin-opener";
import DOMPurify from "dompurify";
import type { DisplayImage } from "./collection-resource";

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

@Component({
  selector: "app-activitypub-body",
  template: '<div #body class="content" [class.plain]="mediaType() === \'text/plain\'" dir="auto" [attr.lang]="language()" (click)="open($event)" (auxclick)="open($event)"></div>',
  styles: ":host { display: block; } .content { overflow-wrap: anywhere; } .plain { white-space: pre-wrap; }",
})
export class ActivitypubBodyComponent {
  readonly text = input<string | null>(null);
  readonly mediaType = input<string | null>(null);
  readonly language = input<string | null>(null);
  readonly images = input<readonly DisplayImage[]>([]);
  readonly followRedirects = input(false);
  readonly allowImage = input.required<(url: string) => boolean>();
  readonly policyKey = input.required<unknown>();
  private readonly body = viewChild<ElementRef<HTMLDivElement>>("body");

  constructor() {
    effect((onCleanup) => {
      this.policyKey();
      const target = this.body()?.nativeElement;
      if (!target) return;
      const allowed = this.allowImage();
      const followRedirects = this.followRedirects();
      const mime = this.mediaType();
      const text = this.text() ?? "";
      const contents = mime === "text/html" ? sanitizeActivitypubHtml(text) : document.createDocumentFragment();
      if (mime === "text/plain") contents.append(document.createTextNode(text));
      const blobUrls = new Set<string>();
      const pending = new Map<string, Promise<ArrayBuffer>>();
      let disposed = false;
      onCleanup(() => {
        disposed = true;
        target.replaceChildren();
        for (const url of blobUrls) URL.revokeObjectURL(url);
      });
      const placeholder = (src: string | null, alt: string, avatar = false): HTMLSpanElement => {
        const label = document.createElement("span");
        label.textContent = alt || "Image not loaded";
        const url = httpUrl(src);
        if (!url || url.protocol !== "https:" || !allowed(url.href)) return label;
        let request = pending.get(url.href);
        if (!request) {
          request = invoke<ArrayBuffer>("read_ap_image", {url: url.href, followRedirects});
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
        img.replaceWith(placeholder(img.getAttribute("src"), img.getAttribute("alt") ?? ""));
      }
      const header = document.createDocumentFragment();
      for (const {url, alt, role} of this.images()) {
        const row = document.createElement("p");
        row.append(placeholder(url, alt || "ActivityPub image", role === "icon"));
        (role === "attachment" ? contents : header).append(row);
      }
      target.replaceChildren(header, contents);
    });
  }

  protected open(event: MouseEvent): void {
    const anchor = (event.target as Element | null)?.closest("a[href]");
    if (!anchor) return;
    event.preventDefault();
    const url = httpUrl(anchor.getAttribute("href"));
    if (url) void openUrl(url.href).catch(() => {});
  }
}
