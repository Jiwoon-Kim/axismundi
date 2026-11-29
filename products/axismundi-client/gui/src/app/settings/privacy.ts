// Settings › Privacy: what loads without asking. Kept on this device (localStorage), as Appearance is.
// Angular-free so `node --test` checks the defaults.

export const PRIVACY_KEY = "axismundi.privacy";

export interface Privacy {
  /**
   * WordPress post images from other sites that Jetpack Photon (i0–i3.wp.com) serves. The request goes to Photon,
   * not to the other site, so on by default (owner, 2026-11-30); off, they wait for "Show external images" like
   * any other host. The site's own images through Photon always load — the site chose Photon as its CDN.
   */
  photonExternalImages: boolean;
}

export function readPrivacy(raw: string | null): Privacy {
  let value: Partial<Privacy> | null = null;
  try { value = JSON.parse(raw ?? "null"); } catch { /* Invalid stored preference. */ }
  return {photonExternalImages: typeof value?.photonExternalImages === "boolean" ? value.photonExternalImages : true};
}
