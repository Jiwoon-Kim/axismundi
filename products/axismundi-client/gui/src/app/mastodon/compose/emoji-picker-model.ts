/**
 * The composer's emoji picker (Mastodon web's EmojiPickerButton, components/emoji/picker.tsx): the server's custom
 * emoji and the bundled Unicode catalogue (app/emoji). Laid out as the Axismundi emoji plugin's picker.
 */

/** `GET /api/v1/custom_emojis`, as core's mastodon_compose::CustomEmoji. */
export type MastodonCustomEmoji = {shortcode: string; url: string; staticUrl: string; category: string | null};

/** One server category inside the picker's fixed "Custom emoji" section. */
export type CustomGroup = {id: string; title: string; emojis: MastodonCustomEmoji[]};

/**
 * The server's categories, shown only inside the picker's one "Custom emoji" section (never as jumps of their own, so
 * the strip is the same on every server). Mastodon web's order: the emoji in no category first, as "Uncategorized"
 * here (the plugin's word for it), then each category by name.
 */
export function customGroups(emojis: readonly MastodonCustomEmoji[]): CustomGroup[] {
  const categories = new Map<string, MastodonCustomEmoji[]>();
  for (const emoji of emojis) {
    if (emoji.category) categories.set(emoji.category, [...categories.get(emoji.category) ?? [], emoji]);
  }
  const none = emojis.filter(emoji => !emoji.category);
  return [
    ...none.length ? [{id: "custom:", title: "Uncategorized", emojis: none}] : [],
    ...[...categories.keys()].sort().map(name => ({id: `custom:${name}`, title: name, emojis: categories.get(name)!})),
  ];
}

/**
 * The search over shortcodes, a leading colon ignored. NON-STANDARD: Mastodon web ranks with its emoji search
 * (features/emoji/search.ts); this takes a shortcode starting with the query, then one containing it, each in the
 * list's order.
 */
export function searchEmojis(emojis: readonly MastodonCustomEmoji[], query: string): MastodonCustomEmoji[] {
  const q = query.trim().replace(/^:+|:+$/g, "").toLowerCase();
  if (!q) return [];
  const code = (emoji: MastodonCustomEmoji) => emoji.shortcode.toLowerCase();
  return [...emojis.filter(emoji => code(emoji).startsWith(q)), ...emojis.filter(emoji => !code(emoji).startsWith(q) && code(emoji).includes(q))];
}

/** Mastodon web's allowedAroundShortCode (features/compose/form.tsx): what may stand right before a shortcode. */
const AROUND_SHORTCODE = "><\u0085\u0020\u00a0\u1680\u2000\u2001\u2002\u2003\u2004\u2005\u2006\u2007\u2008\u2009\u200a\u202f\u205f\u3000\u2028\u2029\u0009\u000a\u000b\u000c\u000d";

/**
 * Mastodon web's insertEmoji (reducers/compose.js): `:shortcode:` and a space at the caret, with a space before it
 * too when the character before would join it. The caret goes after the inserted space.
 */
export function insertShortcode(text: string, position: number, shortcode: string): {text: string; caret: number} {
  const at = Math.max(0, Math.min(position, text.length));
  const before = text[at - 1];
  const inserted = (before && !AROUND_SHORTCODE.includes(before) ? " " : "") + `:${shortcode}:`;
  return {text: `${text.slice(0, at)}${inserted} ${text.slice(at)}`, caret: at + inserted.length + 1};
}

/**
 * Mastodon web's insertEmoji for a Unicode emoji: the sequence and a space at the caret, the caret after them. The
 * sequence goes in whole.
 */
export function insertGlyph(text: string, position: number, glyph: string): {text: string; caret: number} {
  const at = Math.max(0, Math.min(position, text.length));
  return {text: `${text.slice(0, at)}${glyph} ${text.slice(at)}`, caret: at + glyph.length + 1};
}

/**
 * Recently picked, newest first: a custom emoji as `:shortcode:`, a Unicode one as its sequence (the plugin pickers'
 * recent list). NON-STANDARD: Mastodon web lists the most used, by count, topped up with defaults; this follows the
 * plugin's picker, as its layout does.
 */
export const RECENT_KEPT = 32;
/** The recent tiles shown: two lines of eight (Mastodon web's PER_LINE * LINES, the plugin's RECENT_SHOWN). */
export const RECENT_SHOWN = 16;
export function rememberRecent(recent: readonly string[], value: string): string[] {
  return [value, ...recent.filter(other => other !== value)].slice(0, RECENT_KEPT);
}

/** The recent list read back from storage: strings only, at most what is kept. */
export function readRecent(raw: string | null): string[] {
  let value: unknown = null;
  try { value = JSON.parse(raw ?? "null"); } catch { /* A broken value is no list. */ }
  return Array.isArray(value) ? value.filter((item): item is string => typeof item === "string" && !!item).slice(0, RECENT_KEPT) : [];
}
