import type { MastodonTag } from "../timeline/timeline-model";

/**
 * The hashtag a link in Mastodon HTML stands for, as Mastodon web's HandledLink reads it
 * (components/status/handled_link.tsx): its text starts with `#` (or the full-width `＃`), or the text just before it
 * ends with one, and it has no `%`. Null for any other link.
 */
export function hashtagOf(text: string, textBefore: string | null): string | null {
  const marked = /^[#＃]/.test(text);
  if ((!marked && !/[#＃]$/.test(textBefore ?? "")) || text.includes("%")) return null;
  const name = (marked ? text.slice(1) : text).trim();
  return name || null;
}

// Mastodon web's comparison (components/status/hashtag_utils.ts): the server folds case and accents in tag names.
const collator = new Intl.Collator(undefined, {sensitivity: "base"});

/**
 * The server's spelling of a hashtag the status's text names, from the status's own `tags`; the text's spelling when
 * the status has no such tag (a bio, or a link the server did not take as a tag). The link's `href` is not compared:
 * a remote post's links point at the remote server's tag pages, the status's `tags` at the user's own.
 */
export function tagName(name: string, tags: readonly MastodonTag[]): string {
  const wanted = name.normalize("NFKC");
  return tags.find(tag => collator.compare(tag.name.normalize("NFKC"), wanted) === 0)?.name ?? name;
}

export function tagLink(name: string): string[] {
  return ["/mastodon/tags", name];
}

/** Mastodon web's empty hashtag column (features/hashtag_timeline). */
export const HASHTAG_EMPTY = "There is nothing in this hashtag yet.";

/** Mastodon web's menu item (components/hashtag_menu.tsx). */
export function browseText(name: string): string {
  return `Browse posts in #${name}`;
}
