import { Component, DestroyRef, ElementRef, afterRenderEffect, computed, inject, input, signal, untracked, viewChild } from "@angular/core";
import DOMPurify from "dompurify";
import { applyReadingColors } from "./mail-dark-text";
import { MailBodyTheme, type BodyScheme } from "./settings/mail-body-theme";
import { decideImage, filterSrcset, siteOrigin } from "./wordpress/wordpress-images";

/**
 * Named for who made the HTML, not for an object type. "mail": an HTML message (the original behaviour).
 * "wordpress": a WordPress post body (content.rendered, docs/BRIEF-WP-REST-POSTS.md "본문 읽기") — adds figures,
 * pictures, video and audio, keeps srcset, decides each image by where its request goes (wordpress-images.ts:
 * the connected site and Photon), and turns iframes into links or drops them. ActivityPub content is not this:
 * it comes from any server, carries media as attachments, and gets a profile of its own when it is read.
 */
export type FrameProfile = "mail" | "wordpress";

export interface SafeMarkup { fragment: DocumentFragment; images: string[]; hasCssImages: boolean }

const inlineImage = /^data:image\/(?:png|jpeg|gif|webp|avif|bmp);base64,[A-Za-z0-9+/=]+$/;

function defaultStyles(tokens: string, profile: FrameProfile = "mail"): string {
  const wordpress = profile === "wordpress" ? `
    img, video { max-width:100%; height:auto; }
    figure { margin:16px 0; } figcaption { font:var(--mat-sys-body-small); color:var(--mat-sys-on-surface-variant); margin-top:4px; }
    [data-held-image] { display:inline-block; padding:8px 12px; border-radius:8px; font:var(--mat-sys-label-medium);
      background:var(--mat-sys-surface-container-high); color:var(--mat-sys-on-surface-variant); }
    [data-embed-link] { display:block; padding:12px 16px; border-radius:12px; background:var(--mat-sys-surface-container); }` : "";
  return `@layer app-defaults {${wordpress}
    html { ${tokens} background:var(--mat-sys-surface); color:var(--mat-sys-on-surface); }
    body { display:flow-root; margin:12px; font:var(--mat-sys-body-large, 16px system-ui); overflow-wrap:break-word; }
    a { color:var(--mat-sys-primary); }
    a[data-reader-button-link] { text-decoration:none; }
    img:not([width]) { max-width:100%; }
    table:not([style*="max-width"]) { max-width:100%; }
    pre { white-space:pre-wrap; }
  }`;
}

export function supportsCredentialless(): boolean {
  return "credentialless" in HTMLIFrameElement.prototype;
}

/** A post's iframes: an embed WordPress wrapped (figure.wp-block-embed) becomes a link to its source; any other is dropped. */
function replaceFrames(root: DocumentFragment): void {
  for (const frame of [...root.querySelectorAll("iframe")]) {
    const src = frame.getAttribute("src") ?? "";
    const embed = frame.closest("figure.wp-block-embed");
    let url: URL | null = null;
    try { url = src.startsWith("https://") ? new URL(src) : null; } catch { url = null; }
    if (embed && url && !frame.classList.contains("wp-embedded-content")) {
      const link = document.createElement("a");
      link.setAttribute("href", url.href);
      link.setAttribute("data-embed-link", "");
      link.textContent = `Embedded content · ${url.host}`;
      frame.replaceWith(link);
    } else {
      // A WordPress post embed keeps its blockquote link next to the frame; ads and unknown frames go.
      frame.remove();
    }
  }
}

/**
 * CSS can request images too (url(), image-set()), and the image decision only reads src and srcset: a
 * stylesheet or declaration naming a host the CSP allows would load without being decided. A post keeps its
 * inline formatting (colour, alignment, sizes) but loses every declaration that names a URL, and its style
 * elements (content.rendered carried none in the 2026-11-29 sample).
 */
function removeStyleRequests(root: DocumentFragment): void {
  root.querySelectorAll("style").forEach(element => element.remove());
  for (const element of root.querySelectorAll<HTMLElement>("[style]")) {
    const style = element.style;
    for (const property of [...style]) {
      if (/url\s*\(|image-set\s*\(/i.test(style.getPropertyValue(property))) style.removeProperty(property);
    }
    // A declaration the parser rejected can still be in the attribute text; drop the attribute then.
    if (/url\s*\(|image-set\s*\(/i.test(element.getAttribute("style") ?? "")) element.removeAttribute("style");
    if (!element.getAttribute("style")?.trim()) element.removeAttribute("style");
  }
}

export function cleanMarkup(html: string, profile: FrameProfile = "mail"): SafeMarkup | null {
  if (!DOMPurify.isSupported) return null;
  // Parsing into a detached template keeps resource attributes inert before sanitising.
  const template = document.createElement("template");
  template.innerHTML = html;
  const wordpress = profile === "wordpress";
  if (wordpress) replaceFrames(template.content);
  const fragment = DOMPurify.sanitize(template.content, {
    RETURN_DOM_FRAGMENT: true,
    ALLOWED_TAGS: ["a", "b", "blockquote", "br", "caption", "center", "code", "col", "colgroup", "dd", "del",
      "div", "dl", "dt", "em", "h1", "h2", "h3", "h4", "h5", "h6", "hr", "i", "img", "li", "ol",
      "font", "p", "pre", "s", "small", "span", "strong", "style", "sub", "sup", "table", "tbody", "td", "tfoot", "th",
      "thead", "tr", "u", "ul",
      ...(wordpress ? ["figure", "figcaption", "picture", "source", "video", "audio", "mark", "cite", "abbr", "kbd", "q", "time"] : [])],
    ALLOWED_ATTR: ["align", "alt", "bgcolor", "border", "cellpadding", "cellspacing", "class", "color",
      "colspan", "dir", "face", "height", "href", "id", "lang", "media", "rowspan", "size", "src", "style", "title", "valign", "width",
      ...(wordpress ? ["srcset", "sizes", "poster", "controls", "type", "datetime", "data-embed-link"] : [])],
    ADD_URI_SAFE_ATTR: ["align", "bgcolor", "border", "cellpadding", "cellspacing", "color", "colspan",
      "face", "height", "media", "rowspan", "size", "valign", "width"],
    ALLOW_DATA_ATTR: false,
    ALLOW_ARIA_ATTR: false,
    ALLOWED_URI_REGEXP: /^(?:https?:|mailto:|cid:)/i,
  });
  if (wordpress) removeStyleRequests(fragment);
  if (!fragment.textContent?.trim() && !fragment.querySelector("img[src]")) return null;
  const images = [...fragment.querySelectorAll("img[src]")].map(img => img.getAttribute("src")!);
  const hasCssImages = [...fragment.querySelectorAll("style, [style]")].some(node =>
    /url\s*\(|image-set\s*\(/i.test(node.getAttribute("style") ?? node.textContent ?? ""));
  return {fragment, images, hasCssImages};
}

@Component({
  selector: "app-safe-html-frame",
  template: '<iframe #frame sandbox="allow-same-origin" referrerpolicy="no-referrer" title="Formatted content" [style.height.px]="height()" (load)="loaded()" ></iframe>',
  styles: [':host{display:block;min-inline-size:0} iframe{display:block;width:100%;border:0;background:var(--mat-sys-surface)}'],
})
export class SafeHtmlFrameComponent {
  readonly html = input.required<string>();
  readonly resolveResource = input.required<(url: string) => string | null>();
  readonly openLink = input.required<(url: string) => void>();
  readonly allowRemote = input(false);
  readonly profile = input<FrameProfile>("mail");
  /** For "wordpress": a URL on the site (the post's link); its origin is the site whose images load at once. */
  readonly site = input<string | null>(null);
  /** For "wordpress": load other sites' images served through Photon without asking (Settings › Privacy). */
  readonly photonExternal = input(true);
  readonly scheme = input<BodyScheme>("light");
  private readonly theme = inject(MailBodyTheme);
  private readonly loadedDocument = signal<Document | null>(null);
  private readonly frame = viewChild.required<ElementRef<HTMLIFrameElement>>("frame");
  protected readonly height = signal(96);
  private stop?: () => void;
  private readonly markup = computed(() => cleanMarkup(this.html(), this.profile()));

  constructor() {
    inject(DestroyRef).onDestroy(() => this.stop?.());
    afterRenderEffect(() => {
      // The only markup sink is this sandboxed document, never the app's DOM.
      const frame = this.frame().nativeElement;
      const markup = this.markup();
      const wordpress = this.profile() === "wordpress";
      const site = wordpress ? siteOrigin(this.site()) : null;
      // A WordPress post loads its site's and Photon's pictures without asking, so its frame is credentialless whenever
      // the browser can make it so; a message loads remote content only when the reader allowed it.
      const remote = (wordpress || this.allowRemote()) && supportsCredentialless();
      const external = this.allowRemote() && remote;
      const {resolve, scheme, tokens} = untracked(() => ({
        resolve: this.resolveResource(), scheme: this.scheme(), tokens: this.theme.tokens(),
      }));
      this.loadedDocument.set(null);
      frame.toggleAttribute("credentialless", remote);
      frame.style.colorScheme = scheme;
      this.stop?.();
      const fragment = markup?.fragment.cloneNode(true) as DocumentFragment | undefined;
      if (wordpress && fragment) this.decideWordPressMedia(fragment, site, remote, external, this.photonExternal());
      for (const img of wordpress ? [] : fragment?.querySelectorAll("img") ?? []) {
        const original = img.getAttribute("src") ?? "";
        const url = resolve(original);
        img.removeAttribute("src");
        if (/^cid:/i.test(original)) img.setAttribute("data-inline-src", original);
        if (url && (inlineImage.test(url) || (remote && /^https:\/\//i.test(url)))) {
          img.setAttribute("src", url);
        } else if (/^https?:\/\//i.test(original)) {
          // A sender's inline display style can override the hidden attribute.
          const blocked = document.createElement("template");
          blocked.setAttribute("data-blocked-image", "");
          img.replaceWith(blocked);
          blocked.content.append(img);
        }
      }
      for (const link of fragment?.querySelectorAll("a[href]") ?? []) {
        link.setAttribute("data-link", link.getAttribute("href")!);
        link.setAttribute("href", "#");
      }
      const serial = document.createElement("template");
      if (fragment) serial.content.append(fragment);
      const font = new URL("/assets/fonts/roboto-flex/axismundi-roboto-flex.woff2", document.baseURI);
      // Hosts only: the path rule (Photon's first segment, the site's uploads) is applied while sanitising.
      const sources = wordpress
        ? ` ${site?.origin ?? ""} https://i0.wp.com https://i1.wp.com https://i2.wp.com https://i3.wp.com${external ? " https:" : ""}`
        : remote ? " https:" : "";
      const csp = `default-src 'none'; img-src data:${remote ? sources : ""}; media-src${remote && wordpress ? sources : " 'none'"}; style-src 'unsafe-inline'; font-src ${font.href}; form-action 'none'; base-uri 'none'; frame-src 'none'`;
      frame.srcdoc = `<!doctype html><html style="color-scheme:${scheme}"><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${csp}"><meta name="referrer" content="no-referrer"><style id="app-defaults">${defaultStyles(tokens, this.profile())}</style><style>
        @font-face{font-family:"Roboto Flex";src:url("${font.href}") format("woff2");font-weight:100 1000;font-display:swap}
        [data-reader-dark-text]{color:var(--mat-sys-on-surface)!important}
        [data-reader-dark-text="link"]{color:var(--mat-sys-primary)!important}
        [data-reader-dark-panel]{background-color:var(--mat-sys-surface-container)!important}
      </style></head><body>${serial.innerHTML}</body></html>`;
    });
    afterRenderEffect(() => {
      const tokens = this.theme.tokens();
      const defaults = this.loadedDocument()?.head.querySelector("#app-defaults");
      const css = defaultStyles(tokens, this.profile());
      if (defaults && defaults.textContent !== css) defaults.textContent = css;
    });
    afterRenderEffect(() => {
      const scheme = this.scheme();
      this.frame().nativeElement.style.colorScheme = scheme;
      this.theme.tokens();
      const doc = this.loadedDocument();
      if (!doc) return;
      doc.documentElement.style.colorScheme = scheme;
      for (const name of ["data-reader-dark-text", "data-reader-dark-panel", "data-reader-button-link"]) {
        for (const node of doc.querySelectorAll(`[${name}]`)) node.removeAttribute(name);
      }
      applyReadingColors(doc, scheme === "dark");
    });
    afterRenderEffect(() => {
      const resolve = this.resolveResource();
      for (const img of this.loadedDocument()?.querySelectorAll("img[data-inline-src]") ?? []) {
        const url = resolve(img.getAttribute("data-inline-src")!);
        if (url && inlineImage.test(url) && img.getAttribute("src") !== url) img.setAttribute("src", url);
      }
    });
  }

  /**
   * WordPress post images and media: each URL (src, every srcset candidate, poster, source) is decided by where its
   * request goes. A held image is replaced by a note naming its host; media that cannot load becomes a link.
   * Nothing loads at all when the frame cannot be credentialless.
   */
  private decideWordPressMedia(root: DocumentFragment, site: URL | null, remote: boolean, external: boolean, photon: boolean): void {
    const decide = (url: string) => {
      const decision = decideImage(url, site, external, photon);
      return remote || decision.action !== "load" || decision.source === "inline" ? decision : {...decision, action: "hold" as const};
    };
    for (const source of [...root.querySelectorAll("picture source[srcset]")]) {
      const kept = filterSrcset(source.getAttribute("srcset")!, decide);
      if (kept) source.setAttribute("srcset", kept); else source.remove();
    }
    for (const img of [...root.querySelectorAll("img")]) {
      const decision = decide(img.getAttribute("src") ?? "");
      const srcset = img.getAttribute("srcset");
      if (srcset) {
        const kept = decision.action === "load" ? filterSrcset(srcset, decide) : null;
        if (kept) img.setAttribute("srcset", kept); else img.removeAttribute("srcset");
      }
      if (decision.action === "load") { img.setAttribute("loading", "lazy"); continue; }
      img.closest("picture")?.querySelectorAll("source").forEach(source => source.remove());
      if (decision.action === "drop") { img.remove(); continue; }
      const note = document.createElement("span");
      const alt = img.getAttribute("alt");
      note.setAttribute("data-held-image", "");
      note.setAttribute("role", "img");
      note.setAttribute("aria-label", `External image from ${decision.source}${alt ? `: ${alt}` : ""}`);
      note.textContent = `External image · ${decision.source}`;
      img.replaceWith(note);
    }
    for (const media of [...root.querySelectorAll("video, audio")]) {
      media.removeAttribute("autoplay");
      media.setAttribute("preload", "none");
      media.setAttribute("controls", "");
      const poster = media.getAttribute("poster");
      if (poster && decide(poster).action !== "load") media.removeAttribute("poster");
      const urls = [media.getAttribute("src"), ...[...media.querySelectorAll("source")].map(source => source.getAttribute("src"))]
        .filter((url): url is string => !!url);
      if (urls.length && urls.every(url => decide(url).action === "load")) continue;
      const link = document.createElement("a");
      link.setAttribute("href", urls[0] ?? "#");
      link.setAttribute("data-embed-link", "");
      link.textContent = `${media.tagName === "VIDEO" ? "Video" : "Audio"} · ${urls[0] ? decideImage(urls[0], site).source : "unavailable"}`;
      media.replaceWith(link);
    }
  }

  protected loaded(): void {
    this.stop?.();
    const frame = this.frame().nativeElement;
    const doc = frame.contentDocument;
    if (!doc?.body || !doc.head.querySelector("#app-defaults")) return;
    this.loadedDocument.set(doc);
    const click = (event: MouseEvent) => {
      const target = event.target as Element | null;
      const link = target?.closest?.("a[data-link]");
      if (!link) return;
      event.preventDefault();
      if (event.type === "click" && event.button === 0) this.openLink()(link.getAttribute("data-link")!);
    };
    doc.addEventListener("click", click, true);
    doc.addEventListener("auxclick", click, true);
    const measure = () => {
      const body = doc.body;
      const style = doc.defaultView?.getComputedStyle(body);
      const top = body.getBoundingClientRect().top + (doc.defaultView?.scrollY ?? 0);
      // The document's own scroll height too: fractional layout rounded it 1px past the body sum, and that pixel
      // showed a scrollbar inside the frame (2026-11-30, a WordPress post: 2394 vs 2395).
      this.height.set(Math.max(1, Math.ceil(top + Math.max(body.offsetHeight, body.scrollHeight)
        + (parseFloat(style?.marginBottom ?? "") || 0)), doc.documentElement.scrollHeight));
    };
    const resize = new ResizeObserver(measure);
    resize.observe(doc.body);
    doc.addEventListener("load", measure, true);
    measure();
    this.stop = () => {
      resize.disconnect();
      doc.removeEventListener("load", measure, true);
      doc.removeEventListener("click", click, true);
      doc.removeEventListener("auxclick", click, true);
    };
  }
}
