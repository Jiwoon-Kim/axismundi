/**
 * How Mastodon REST text reads, apart from the DOM: custom emoji shortcodes and the markup classes the server writes.
 * Mastodon only; ActivityPub, Misskey and the others read their own text their own way.
 */

/** A custom emoji as the entity carrying it declares it (core `mastodon_timeline::Emoji`). */
export type MastodonEmoji = {shortcode: string; url: string; staticUrl: string};

export type TextPart = {text: string} | {emoji: MastodonEmoji};

/** Mastodon's shortcode spelling (`CustomEmoji::SHORTCODE_RE_FRAGMENT`). */
const SHORTCODE = /:([a-zA-Z0-9_]{2,}):/g;

/**
 * `text` split into plain runs and the emoji its own entity declared. A `:name:` the entity did not declare stays text:
 * the same shortcode can be another picture on another server, so nothing is looked up anywhere else.
 */
export function emojiParts(text: string, emojis: readonly MastodonEmoji[]): TextPart[] {
  if (!emojis.length || !text.includes(":")) return text ? [{text}] : [];
  const known = new Map(emojis.map(emoji => [emoji.shortcode, emoji]));
  const parts: TextPart[] = [];
  let plain = "", from = 0;
  SHORTCODE.lastIndex = 0;
  for (let match = SHORTCODE.exec(text); match; match = SHORTCODE.exec(text)) {
    const emoji = known.get(match[1]!);
    if (!emoji) {
      // The closing colon may open the next shortcode (`:not:known:`).
      SHORTCODE.lastIndex = match.index + 1;
      continue;
    }
    plain += text.slice(from, match.index);
    if (plain) parts.push({text: plain});
    plain = "";
    parts.push({emoji});
    from = match.index + match[0].length;
  }
  plain += text.slice(from);
  if (plain) parts.push({text: plain});
  return parts;
}

/**
 * The classes Mastodon's sanitizer keeps (`ALLOWED_CLASS_TRANSFORMER`): microformats, `mention` / `hashtag`, the
 * shortened-link pair — `<span class="invisible">https://</span><span class="ellipsis">example.org/long</span>` —
 * and `quote-inline`, the "RE: link" line for apps that do not show quotes.
 */
export function keptClasses(value: string): string {
  return value.split(/[\t\n\f\r ]/).filter(name =>
    /^(h|p|u|dt|e)-/.test(name) || /^(mention|hashtag|ellipsis|invisible|quote-inline)$/.test(name)).join(" ");
}
