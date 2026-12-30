import type { MastodonMedia } from "../timeline/timeline-model.ts";

/**
 * What the media viewer shows: images and where to start. The viewer is handed this list, never the status, so the
 * route that opens it decides which media may be opened (a status's warning and sensitive media stay its own
 * decision); another route can later hand the same shape after its own rules.
 */
export type ViewerImage = {
  /** The full-size copy, loaded when the image is shown. */
  url: string;
  /** The small copy the feed already shows, standing in until the full one arrives. */
  previewUrl: string | null;
  description: string | null;
  width: number | null;
  height: number | null;
  blurhash: string | null;
};

export type ViewerData = {items: ViewerImage[]; index: number; connectionId: number | null};

/**
 * The status's images for the viewer, starting at the one clicked; null when the clicked media is not an image.
 * NON-STANDARD: Mastodon web's media modal also steps through video and GIFV; those open as before until playback
 * is its own slice, so only images are listed here.
 */
export function viewerStart(media: readonly MastodonMedia[], clicked: MastodonMedia): {items: ViewerImage[]; index: number} | null {
  const images = media.filter(item => item.kind === "image" && (item.url || item.previewUrl));
  const index = images.findIndex(item => item.id === clicked.id);
  if (index < 0) return null;
  return {
    index,
    items: images.map(item => ({
      url: (item.url ?? item.previewUrl)!, previewUrl: item.previewUrl, description: item.description,
      width: item.width, height: item.height, blurhash: item.blurhash,
    })),
  };
}

/** Mastodon web's step: past the last image is the first, before the first is the last. */
export function wrapIndex(index: number, count: number): number {
  return count ? ((index % count) + count) % count : 0;
}

/**
 * The backdrop for an image: Mastodon web darkens the blurhash's average colour (`multiply` by black at 0.7, which
 * keeps 30% of each channel); null without one, for the default overlay.
 */
export function backdropColor(color: {r: number; g: number; b: number} | null): string | null {
  if (!color) return null;
  const dark = (value: number) => Math.round(value * 0.3);
  return `rgb(${dark(color.r)}, ${dark(color.g)}, ${dark(color.b)})`;
}

/** Mastodon web offers "Zoom to actual size" only for an image larger than the viewer, either way. */
export function zoomable(image: {width: number | null; height: number | null}, viewWidth: number, viewHeight: number): boolean {
  return (image.width ?? 0) > viewWidth || (image.height ?? 0) > viewHeight;
}
