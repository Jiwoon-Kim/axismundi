/**
 * The editor's blocks: screen units over a JSON-LD document, never a second copy of it. A block claims keys by what
 * they mean (their IRI, resolved in Rust), not by name or position: JSON key order means nothing, so `to` above
 * `type` and `cc` at the end still land in one group. Every key belongs to exactly one block, and a key no dedicated
 * block claims is a generic property block (key + JSON value), so nothing the client does not know is hidden or lost.
 */

/** One top-level key as Rust read it through the client's bundled contexts (`ap_draft_terms`). */
export type KeyTerm = {
  key: string;
  status: "keyword" | "term" | "iri" | "undefined";
  iri: string | null;
  languageMap: boolean;
};

export type DraftBlock =
  | {kind: "content"; id: "content"; label: string; keys: ContentKeys}
  | {kind: "property"; id: string; label: string; keys: [string]; term: KeyTerm | null};

/** The plain-text keys the Content block edits, by role; null when the document has none yet. */
export type ContentKeys = {name: string | null; summary: string | null; content: string | null};

const AS = "https://www.w3.org/ns/activitystreams#";
const CONTENT_ROLES = ["name", "summary", "content"] as const;

/**
 * Blocks in document order (a block sits where its first key is). The Content block takes `name`, `summary` and
 * `content` when they are plain strings through a bundled context; a language map or any other shape stays a generic
 * block, because the Content block would not show it faithfully. It is offered even before any of them exists, as long
 * as the document reads through a bundled context (otherwise a new `content` key would mean nothing).
 */
export function draftBlocks(doc: Record<string, unknown>, terms: readonly KeyTerm[]): DraftBlock[] {
  const byKey = new Map(terms.map(term => [term.key, term]));
  const content: ContentKeys = {name: null, summary: null, content: null};
  const roleOf = (key: string) => {
    const term = byKey.get(key);
    if (!term || term.status === "undefined" || term.languageMap || typeof doc[key] !== "string") return null;
    return CONTENT_ROLES.find(role => term.iri === AS + role && content[role] === null) ?? null;
  };
  const blocks: DraftBlock[] = [];
  let contentPlaced = false;
  for (const key of Object.keys(doc)) {
    const role = roleOf(key);
    if (role) {
      content[role] = key;
      if (!contentPlaced) { blocks.push({kind: "content", id: "content", label: "Content", keys: content}); contentPlaced = true; }
      continue;
    }
    blocks.push({kind: "property", id: `property:${key}`, label: key, keys: [key], term: byKey.get(key) ?? null});
  }
  if (!contentPlaced && terms.some(term => term.status === "term")) {
    blocks.push({kind: "content", id: "content", label: "Content", keys: content});
  }
  return blocks;
}

/** What a generic block tells the writer about its key. Never a reason to refuse the key. */
export function termNote(term: KeyTerm | null): string {
  switch (term?.status) {
    case "keyword": return "JSON-LD keyword";
    case "term": return term.iri ?? "";
    case "iri": return "Full IRI";
    default: return "Not defined by a context the client knows. Kept as written; readers may ignore it.";
  }
}
