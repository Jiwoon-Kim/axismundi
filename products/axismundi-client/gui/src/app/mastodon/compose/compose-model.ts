import type { MastodonStatus } from "../timeline/timeline-model.ts";

/** `GET /api/v2/instance` configuration and `/api/v1/instance/languages`, as `mastodon_compose_setup` answers. */
export type MastodonComposeSetup = {
  maxCharacters: number;
  charactersReservedPerUrl: number;
  languages: {code: string; name: string}[];
};

export type Visibility = "public" | "unlisted" | "private" | "direct";

/** What `mastodon_post_status` sends (core `mastodon_compose::NewStatus`). */
export type NewStatus = {
  status: string;
  spoilerText: string;
  visibility: Visibility;
  language: string | null;
  inReplyToId: string | null;
};

const ORDER: Visibility[] = ["public", "unlisted", "private", "direct"];

/** The account's default visibility, `public` when the server gave none it knows. */
export function visibilityOf(value: string | null | undefined): Visibility {
  return ORDER.find(item => item === value) ?? "public";
}

/**
 * Mastodon web's privacyPreference, the visibility a reply opens with: no more open than the post it answers, nor
 * than the account's default. It is only where the draft starts: as in Mastodon web (and its server), the person may
 * open it further from the menu afterwards. A private message has no menu, so a reply to one stays one.
 */
export function replyVisibility(replied: string, preferred: Visibility): Visibility {
  return ORDER[Math.max(ORDER.indexOf(visibilityOf(replied)), ORDER.indexOf(preferred), 0)]!;
}

/**
 * Mastodon web's statusToTextMentions: the replied account, then everyone it mentioned, each once and in that order,
 * leaving out the signed-in account; each followed by a space.
 */
export function replyMentions(status: Pick<MastodonStatus, "account" | "mentions">, me: string | null): string {
  const handles: string[] = [];
  if (status.account.id !== me) handles.push(status.account.acct);
  for (const mention of status.mentions) if (mention.id !== me) handles.push(mention.acct);
  return [...new Set(handles)].map(acct => `@${acct} `).join("");
}

export type Draft = {
  text: string;
  spoilerText: string;
  visibility: Visibility;
  language: string | null;
  replyTo: MastodonStatus | null;
};

/**
 * Mastodon web's COMPOSE_REPLY: the mentions, a starting visibility no more open than the replied post
 * (replyVisibility), the replied post's language (else the account's), and its content warning carried over.
 */
export function replyDraft(status: MastodonStatus, me: string | null, preferred: Visibility, language: string | null): Draft {
  return {
    text: replyMentions(status, me),
    spoilerText: status.spoilerText,
    visibility: replyVisibility(status.visibility, preferred),
    language: status.language || language,
    replyTo: status,
  };
}

export function newDraft(preferred: Visibility, language: string | null): Draft {
  return {text: "", spoilerText: "", visibility: preferred, language, replyTo: null};
}

/** Mastodon web's selectComposerIsChanged, for what this composer has: text other than it started with, or a warning. */
export function changed(draft: Draft, initialText: string): boolean {
  return draft.text !== initialText || draft.spoilerText.trim().length > 0;
}

/** The header, as Mastodon web's ComposeFormHeader (post, reply, private reply, message). */
export function composeTitle(draft: Pick<Draft, "visibility" | "replyTo">): string {
  const direct = draft.visibility === "direct";
  if (draft.replyTo) return direct ? "New private reply" : "New reply";
  return direct ? "New message" : "New post";
}

/** The submit button: "Send" for a private message or private reply, else "Publish". */
export function publishLabel(draft: Pick<Draft, "visibility">): string {
  return draft.visibility === "direct" ? "Send" : "Publish";
}

/** The visibility button's text (ComposeVisibilityButtonText). */
export function visibilityText(visibility: Visibility): string {
  switch (visibility) {
    case "public": return "Public";
    case "unlisted": return "Public, hidden from search";
    case "private": return "Followers (+ mentions)";
    default: return "-";
  }
}

/**
 * Mastodon web's visibility menu: "Public" keeps a hidden-from-search choice (or the account's unlisted default);
 * "Followers" is private; the "Hide from search results" box turns public and unlisted into each other and is off
 * for a followers-only post.
 */
export function chooseVisibility(current: Visibility, choice: "public" | "private" | "unlisted", preferred: Visibility): Visibility {
  if (choice === "private") return "private";
  if (choice === "public") return current === "private" ? (preferred === "unlisted" ? "unlisted" : "public") : current;
  if (current === "private") return current;
  return current === "public" ? "unlisted" : "public";
}

// NON-STANDARD: Mastodon web finds links and mentions with its twitter-text-derived extractor (url_regex.ts,
// uts58); this is a simpler match, so a link or handle it reads differently can make the count here differ by a few
// characters. The server's own count (StatusLengthValidator) decides, and its refusal is shown as it comes.
const URL = /(?<![\p{L}\p{N}@.])https?:\/\/[^\s<>"]+[^\s<>".,:;!?'")\]}]/giu;
const MENTION = /(?<![\p{L}\p{N}_/])@([\p{L}\p{N}_]+(?:[.-][\p{L}\p{N}_]+)*)(?:@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+)?/gu;

/**
 * Mastodon's countable length (StatusLengthValidator, compose counter.ts): the content warning and the text in
 * grapheme clusters, each link counting as `urlLength` characters and each mention as `@username` without its domain.
 */
export function countedLength(text: string, spoilerText: string, urlLength: number): number {
  const countable = text.replace(MENTION, (_whole, user: string) => `@${user}`).replace(URL, "x".repeat(urlLength));
  return graphemes(spoilerText + countable);
}

function graphemes(text: string): number {
  let count = 0;
  for (const _ of new Intl.Segmenter(undefined, {granularity: "grapheme"}).segment(text)) count++;
  return count;
}

/** Mastodon web's composer errors: nothing to post, or longer than the server takes. */
export function composeErrors(draft: Pick<Draft, "text" | "spoilerText">, max: number, urlLength: number): ("empty" | "too-long")[] {
  const errors: ("empty" | "too-long")[] = [];
  if (!(draft.text + draft.spoilerText).trim()) errors.push("empty");
  if (countedLength(draft.text, draft.spoilerText, urlLength) > max) errors.push("too-long");
  return errors;
}

/** The status sent for a draft. */
export function newStatus(draft: Draft): NewStatus {
  return {
    status: draft.text,
    spoilerText: draft.spoilerText,
    visibility: draft.visibility,
    language: draft.language,
    inReplyToId: draft.replyTo?.id ?? null,
  };
}

/** A language as the menu shows it: Mastodon web's [code, name, localName], the name in the language itself. */
export type LanguageChoice = {code: string; name: string; localName: string};

/**
 * The language's own name (Mastodon's LanguagesHelper localName). NON-STANDARD: the API's languages carry only the
 * English name, so the own name comes from the platform's Intl data, falling back to that English name.
 */
export function localLanguageName(code: string, name: string): string {
  try {
    // A language the platform has no data for is answered in the default locale (jv as "자바어"): not its own name.
    const names = new Intl.DisplayNames([code], {type: "language", fallback: "none"});
    if (new Intl.Locale(names.resolvedOptions().locale).language !== new Intl.Locale(code).language) return name;
    const own = names.of(code);
    return own ? own.charAt(0).toLocaleUpperCase(code) + own.slice(1) : name;
  } catch {
    return name;
  }
}

/**
 * Mastodon web's useLanguageList without a search: the server's list, the current language at the top. NON-STANDARD:
 * Mastodon then puts the person's most used languages (a web setting) and a guess from the text first; neither
 * exists here, so the account's default posting language stands second in their place.
 */
export function languageList(all: readonly {code: string; name: string}[], current: string | null,
  own: string | null): LanguageChoice[] {
  const first = [current, own].filter((code, i, list): code is string => !!code && list.indexOf(code) === i);
  const byCode = new Map(all.map(language => [language.code, language]));
  return [...first.map(code => byCode.get(code) ?? {code, name: code}), ...all.filter(language => !first.includes(language.code))]
    .map(language => ({...language, localName: localLanguageName(language.code, language.name)}));
}

/**
 * Mastodon web's language search: over the code, the name and the own name, at most five. NON-STANDARD: Mastodon
 * ranks with fuzzysort; this ranks a whole match, then a word starting with the query, then the query anywhere,
 * each in the list's order, and finds no out-of-order letters.
 */
export function searchLanguages(list: readonly LanguageChoice[], query: string, limit = 5): LanguageChoice[] {
  const q = query.trim().toLocaleLowerCase();
  if (!q) return [...list];
  const rank = (language: LanguageChoice): number => {
    const keys = [language.code, language.name, language.localName].map(key => key.toLocaleLowerCase());
    if (keys.some(key => key === q)) return 0;
    if (keys.some(key => key.split(/[\s()-]+/u).some(word => word.startsWith(q)))) return 1;
    if (keys.some(key => key.includes(q))) return 2;
    return 3;
  };
  return list.map((language, i) => ({language, i, r: rank(language)})).filter(entry => entry.r < 3)
    .sort((a, b) => a.r - b.r || a.i - b.i).slice(0, limit).map(entry => entry.language);
}
