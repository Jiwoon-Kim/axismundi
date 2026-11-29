// Which images in a WordPress post body (content.rendered) load on their own. WordPress-specific: the
// connected site's origin and Jetpack Photon. Angular-free so `node --test` checks the rules.
//
// The rule is where the request goes, not where the picture came from (docs/BRIEF-WP-REST-POSTS.md,
// "본문 읽기"): the site's own origin and Jetpack Photon (i0–i3.wp.com) load at once, because a reader
// opening the post tells nobody new; any other host waits for the reader to allow external images,
// because that host would learn who opened the post and when. Photon URLs are kept as they are, not
// unwrapped to the original host as WordPress.com Reader does, since unwrapping would tell that host.

export type ImageAction = "load" | "hold" | "drop";
export interface ImageDecision {
  action: ImageAction;
  /** Where the picture comes from, for the reader: the site, or the host Photon fetched it from. */
  source: string;
  /** True when the source is not the site (shown next to a held or loaded external picture). */
  external: boolean;
}

const PHOTON = /^i[0-3]\.wp\.com$/i;
const INLINE = /^data:image\/(?:png|jpeg|gif|webp|avif|bmp);base64,[A-Za-z0-9+/=]+$/;

/** The site's origin, http allowed only on loopback (a local development site). */
export function siteOrigin(link: string | null | undefined): URL | null {
  if (!link) return null;
  try {
    const url = new URL(link);
    const loopback = url.hostname === "localhost" || url.hostname === "127.0.0.1" || url.hostname === "[::1]";
    return url.protocol === "https:" || (url.protocol === "http:" && loopback) ? url : null;
  } catch { return null; }
}

/**
 * Decides one image URL. `allowExternal` is the reader's per-post choice; `photonExternal` is the Privacy setting for
 * other sites' images served through Photon (on by default). Nothing that is not https loads (except the site's own
 * loopback http).
 */
export function decideImage(raw: string, site: URL | null, allowExternal = false, photonExternal = true): ImageDecision {
  const value = raw.trim();
  if (INLINE.test(value)) return {action: "load", source: "inline", external: false};
  let url: URL;
  try { url = new URL(value, site ?? undefined); } catch { return {action: "drop", source: "", external: true}; }
  if (site && url.origin === site.origin) return {action: "load", source: site.host, external: false};
  if (url.protocol !== "https:") return {action: "drop", source: url.host, external: true};
  if (PHOTON.test(url.hostname)) {
    const original = url.pathname.split("/")[1] ?? "";
    const own = !!site && original.toLowerCase() === site.host.toLowerCase();
    // Another site through Photon: loads unless the reader turned that off (Settings › Privacy).
    if (!own && !photonExternal && !allowExternal) return {action: "hold", source: original || url.host, external: true};
    return {action: "load", source: original || url.host, external: !own};
  }
  return {action: allowExternal ? "load" : "hold", source: url.host, external: true};
}

/**
 * Keeps the srcset candidates that would load, so the browser still picks a rendition for the frame's
 * width. Null when none is left (the attribute is then removed). Candidates are "url descriptor".
 */
export function filterSrcset(srcset: string, decide: (url: string) => ImageDecision): string | null {
  const kept = srcset.split(",").map(part => part.trim()).filter(Boolean).filter(candidate => {
    const url = candidate.split(/\s+/)[0];
    return !!url && decide(url).action === "load";
  });
  return kept.length ? kept.join(", ") : null;
}
