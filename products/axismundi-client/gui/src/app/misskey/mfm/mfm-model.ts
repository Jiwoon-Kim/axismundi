// MFM (Misskey Flavored Markdown) as Misskey web 2026.12.1 draws it (frontend-shared/js/mfm-renderer.ts), read by
// mfm-js 0.28.0, the parser Misskey itself pins. Only for the Misskey API's notes: a text is MFM here because the
// Misskey API says so, never because of the server's name or how the text looks. Angular-free for `node --test`.

import * as mfm from "mfm-js";

export type MfmNode = mfm.MfmNode;

/** Who wrote the text: a remote author's emoji and mentions resolve against their server. */
export type MfmAuthor = {host: string | null};

/** mfm-js `parse` for a note's text or warning; `parseSimple` (text and emoji only) for a name. */
export function parseMfm(text: string, plain = false): MfmNode[] {
  return plain ? mfm.parseSimple(text) : mfm.parse(text);
}

/** A link this app opens: http or https, with no credentials in it. */
export function httpUrl(value: string): URL | null {
  const url = URL.parse(value);
  return url && ["http:", "https:"].includes(url.protocol) && !url.username && !url.password ? url : null;
}

/** MkUrl's display: the scheme, the host and port, then the rest, as separate parts. */
export function urlParts(value: string): {schema: string; hostname: string; port: string; rest: string} | null {
  const url = httpUrl(value);
  if (!url) return null;
  const path = url.pathname === "/" ? "" : url.pathname;
  let rest = path + url.search + url.hash;
  try { rest = decodeURI(rest); } catch { /* a malformed escape is shown as given */ }
  return {schema: url.protocol, hostname: url.hostname, port: url.port, rest};
}

/**
 * The mention as MkMention writes it: `@user`, with `@host` when the account is on another server than this one. A
 * mention without a host in a remote author's text means that author's server (mfm-renderer's `mention` case).
 */
export function mentionText(node: {username: string; host: string | null}, author: MfmAuthor | null, localHost: string): string {
  const host = node.host ?? author?.host ?? null;
  return host && host !== localHost ? `@${node.username}@${host}` : `@${node.username}`;
}

/**
 * Where a custom emoji's image is: a local author's by this server's list, a remote author's by the note's own
 * `emojis` (mfm-renderer's `emojiCode` case). Null when unknown, and the shortcode shows as text.
 */
export function emojiUrl(name: string, author: MfmAuthor | null, noteEmojis: Record<string, string>, local: ReadonlyMap<string, string>): string | null {
  const url = author?.host == null ? local.get(name) : noteEmojis[name];
  return url && httpUrl(url) ? url : null;
}

/**
 * `$[name …]` functions. NON-STANDARD: their effects (motion, size, colour, position) are not drawn yet; the text
 * inside always is. `x2`–`x4` and `scale` only mark where Misskey would enlarge it.
 */
export function fnLabel(node: {name: string}): string {
  return `$[${node.name}]`;
}

/** extract-url-from-mfm: the distinct URLs of a text (links not marked silent), a fragment apart counting once. */
export function urlsOf(nodes: MfmNode[]): string[] {
  const found = mfm.extract(nodes, node => node.type === "url" || (node.type === "link" && !node.props.silent))
    .map(node => (node as mfm.MfmUrl | mfm.MfmLink).props.url);
  const out: string[] = [];
  for (const url of found) {
    const bare = url.split("#")[0];
    if (!out.some(kept => kept.split("#")[0] === bare)) out.push(url);
  }
  return out;
}

/**
 * An emoji image's bytes as an object URL, or null when its view was closed while they were being read: nothing then
 * owns the URL to revoke it, so none is made.
 */
export async function emojiObjectUrl(read: () => Promise<ArrayBuffer>, signal: AbortSignal): Promise<string | null> {
  const bytes = await read();
  return signal.aborted ? null : URL.createObjectURL(new Blob([bytes]));
}

/**
 * One request for one image at a time: a reader asking while the same `key` is being read gets the same bytes, and
 * the entry goes once they arrive or fail. Each reader makes (and revokes) its own object URL from them.
 */
export function sharedRead<T>(pending: Map<string, Promise<T>>, key: string, start: () => Promise<T>): Promise<T> {
  const running = pending.get(key);
  if (running) return running;
  const read = start().finally(() => { if (pending.get(key) === read) pending.delete(key); });
  pending.set(key, read);
  return read;
}
