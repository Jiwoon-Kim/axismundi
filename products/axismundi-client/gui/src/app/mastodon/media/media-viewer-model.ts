import type { MastodonMedia } from "../timeline/timeline-model.ts";

/**
 * What the media viewer shows: images, videos and GIFVs, and where to start. The viewer is handed this list, never the status, so the
 * route that opens it decides which media may be opened (a status's warning and sensitive media stay its own
 * decision); another route can later hand the same shape after its own rules.
 */
export type ViewerItem = {
  /** An image is shown still, a video in the player, a GIFV as a silent loop (Mastodon web's media modal). */
  kind: ViewerKind;
  /** The full-size image, or the video's file, loaded when the item is shown. */
  url: string;
  /** The small copy the feed already shows, standing in until the full one arrives. */
  previewUrl: string | null;
  description: string | null;
  width: number | null;
  height: number | null;
  blurhash: string | null;
  /** A video's length from the server, shown until the file says its own. */
  duration: number | null;
};

export type ViewerKind = "image" | "video" | "gifv";

/** Where a video handed over from the card goes on: its position, and whether it was playing (Mastodon's onOpenVideo). */
export type ViewerStart = {time: number; playing: boolean};

/**
 * `followRedirects`: whether the images are read through redirects (each hop still checked by the loader). Off for
 * Mastodon, whose media URLs are its own; on for Misskey, whose remote files' `url` is the media proxy (307).
 */
export type ViewerData = {items: ViewerItem[]; index: number; connectionId: number | null; start?: ViewerStart; followRedirects?: boolean};

/**
 * The status's images, videos and GIFVs for the viewer, in the status's own order (the order its author gave), starting
 * at the one clicked; null when the clicked media cannot be viewed. Audio is not listed: as Mastodon web's media modal,
 * and as the carousels of other networks, sound does not step with pictures. An image may open at its preview; a video
 * or GIFV needs its file.
 */
export function viewerStart(media: readonly MastodonMedia[], clicked: MastodonMedia): {items: ViewerItem[]; index: number} | null {
  const viewable = media.filter(item => item.kind === "image" ? item.url || item.previewUrl : (item.kind === "video" || item.kind === "gifv") && item.url);
  const index = viewable.findIndex(item => item.id === clicked.id);
  if (index < 0) return null;
  return {index, items: viewable.map(viewerItem)};
}

/** One medium as the viewer shows it. */
export function viewerItem(item: MastodonMedia): ViewerItem {
  return {
    kind: item.kind as ViewerKind, url: (item.url ?? item.previewUrl)!, previewUrl: item.previewUrl,
    description: item.description, width: item.width, height: item.height, blurhash: item.blurhash, duration: item.duration,
  };
}

/** The largest box of a ratio that fits the view, for a video (whose element would otherwise take the width). */
export function fitBox(width: number | null, height: number | null, viewWidth: number, viewHeight: number): {width: number; height: number} {
  const ratio = width && height ? width / height : 16 / 9;
  const fitted = Math.min(viewWidth, viewHeight * ratio);
  return {width: Math.round(fitted), height: Math.round(fitted / ratio)};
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
