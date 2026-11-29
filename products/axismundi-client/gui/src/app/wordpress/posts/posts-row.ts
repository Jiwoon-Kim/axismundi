// The reader's title as text, and a row's thumbnail only when it loads without asking. Uses media-model's text rule and wordpress-images' image rule, which are tested where they live.

import { type MediaItem, plainText, thumbnailUrl } from "../media/media-model";
import { decideImage, siteOrigin } from "../wordpress-images";
import type { FeaturedMedia, PostItem } from "./posts-model";

export function postTitle(item: PostItem): string {
  return plainText(item.title?.rendered ?? "").trim();
}

/**
 * The row's thumbnail: a small rendition, kept only when it would load without asking (the site's own origin or
 * Photon serving the site's uploads). Anything else leaves the slot empty — a row never tells another host that
 * the list was opened.
 */
export function featuredThumb(media: FeaturedMedia | undefined, siteUrl: string | null | undefined): string | null {
  if (!media) return null;
  const url = thumbnailUrl(media as MediaItem, ["medium", "thumbnail", "medium_large"]);
  if (!url) return null;
  const decision = decideImage(url, siteOrigin(siteUrl));
  return decision.action === "load" && !decision.external ? url : null;
}
