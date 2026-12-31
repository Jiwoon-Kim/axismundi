/**
 * The Unicode Emoji 18.0 RGI catalogue the app bundles (assets/emoji/unicode, copied from the Axismundi emoji plugin),
 * for any emoji picker. Nothing here knows a server: what a picked emoji becomes is the caller's.
 */

/** The Unicode Emoji version of the bundled catalogue (assets/emoji/unicode/rgi-<version>). */
export const UNICODE_EMOJI_VERSION = "18.0";

/** The emoji-test.txt groups in file order, each with its file and the reaction picker's Material Symbol. */
export const UNICODE_GROUPS = [
  {name: "Smileys & Emotion", file: "smileys-and-emotion.json", icon: "sentiment_satisfied"},
  {name: "People & Body", file: "people-and-body.json", icon: "emoji_people"},
  {name: "Animals & Nature", file: "animals-and-nature.json", icon: "pets"},
  {name: "Food & Drink", file: "food-and-drink.json", icon: "restaurant"},
  {name: "Travel & Places", file: "travel-and-places.json", icon: "travel"},
  {name: "Activities", file: "activities.json", icon: "sports_soccer"},
  {name: "Objects", file: "objects.json", icon: "lightbulb"},
  {name: "Symbols", file: "symbols.json", icon: "tag"},
  {name: "Flags", file: "flags.json", icon: "flag"},
] as const;
export type UnicodeGroupName = typeof UNICODE_GROUPS[number]["name"];

/** One catalogue entry: the fully-qualified sequence, its CLDR short name, keywords and emoji-test.txt subgroup. */
export type UnicodeEmoji = {emoji: string; name: string; keywords: string[]; subgroup: string};

/** Whether a sequence carries a Fitzpatrick modifier (U+1F3FB..U+1F3FF), by code point. */
export function hasSkinTone(text: string): boolean {
  return Array.from(text).some(ch => { const cp = ch.codePointAt(0)!; return cp >= 0x1f3fb && cp <= 0x1f3ff; });
}

/**
 * A group file's items as the picker lists them. Toned variants are left out, as in the plugin's pickers: they would
 * multiply People several times over, and choosing a tone is a control of its own that does not exist yet. A
 * sequence is passed on whole, never cut or rebuilt.
 */
export function groupItems(file: unknown): UnicodeEmoji[] {
  const items = (file as {items?: unknown} | null)?.items;
  if (!Array.isArray(items)) return [];
  return items.flatMap(item => {
    const entry = item as {emoji?: unknown; name?: unknown; keywords?: unknown; subgroup?: unknown};
    if (typeof entry.emoji !== "string" || !entry.emoji || hasSkinTone(entry.emoji)) return [];
    const keywords = Array.isArray(entry.keywords) ? entry.keywords.filter((k): k is string => typeof k === "string") : [];
    return [{emoji: entry.emoji, name: typeof entry.name === "string" ? entry.name : "", keywords,
      subgroup: typeof entry.subgroup === "string" ? entry.subgroup : ""}];
  });
}

/** Subgroup names that read badly when only their hyphens are turned into spaces. */
const SUBGROUP_LABELS: Readonly<Record<string, string>> = {
  "flag": "Flags",
  "country-flag": "Country and region flags",
  "subdivision-flag": "Subdivision flags",
  "av-symbol": "Audio and video",
  "alphanum": "Letters and numbers",
  "other-symbol": "Other symbols",
  "other-object": "Other objects",
  "place-other": "Other places",
  "plant-other": "Other plants",
};

/**
 * A subgroup's heading: emoji-test.txt's name with its hyphens as spaces and a capital first letter ("face-smiling"
 * reads "Face smiling"), or the wording above where that reads badly. The words are this app's; the subgroups and
 * their order are the catalogue's.
 */
export function subgroupLabel(subgroup: string): string {
  const label = SUBGROUP_LABELS[subgroup] ?? subgroup.replaceAll("-", " ");
  return label.charAt(0).toUpperCase() + label.slice(1);
}

/** A group's items cut into runs of one subgroup, in catalogue order (the file is already in that order). */
export type SubgroupRun = {subgroup: string; label: string; items: UnicodeEmoji[]};
export function subgroupRuns(items: readonly UnicodeEmoji[]): SubgroupRun[] {
  const runs: SubgroupRun[] = [];
  for (const item of items) {
    const last = runs.at(-1);
    if (last && last.subgroup === item.subgroup) last.items.push(item);
    else runs.push({subgroup: item.subgroup, label: subgroupLabel(item.subgroup), items: [item]});
  }
  return runs;
}

/**
 * The search over names and keywords: a name starting with the query, then a word or keyword starting with it, then
 * the query anywhere in the name; each in catalogue order, at most `limit` (the reaction picker's 200).
 */
export function searchUnicode(items: readonly UnicodeEmoji[], query: string, limit = 200): UnicodeEmoji[] {
  const q = query.trim().toLowerCase();
  if (!q) return [];
  const rank = (item: UnicodeEmoji): number => {
    const name = item.name.toLowerCase();
    if (name.startsWith(q)) return 0;
    if (name.split(/[\s:,-]+/u).some(word => word.startsWith(q)) || item.keywords.some(k => k.toLowerCase().startsWith(q))) return 1;
    if (name.includes(q)) return 2;
    return 3;
  };
  return items.map((item, i) => ({item, i, r: rank(item)})).filter(entry => entry.r < 3)
    .sort((a, b) => a.r - b.r || a.i - b.i).slice(0, limit).map(entry => entry.item);
}
