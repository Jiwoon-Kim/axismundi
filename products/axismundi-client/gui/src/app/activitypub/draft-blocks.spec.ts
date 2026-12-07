import assert from "node:assert/strict";
import { test } from "node:test";
import { type KeyTerm, draftBlocks } from "./draft-blocks.ts";

const AS = "https://www.w3.org/ns/activitystreams#";
const term = (key: string, iri: string | null, status: KeyTerm["status"] = "term", languageMap = false): KeyTerm =>
  ({key, status, iri, languageMap});

test("every key belongs to exactly one block, the unknown ones included", () => {
  const doc = {"to": ["x"], "@context": "c", "type": "Note", "content": "hi", "https://example.test/ns#flag": true,
    "mystery": 1, "name": "Title"};
  const terms = [term("to", AS + "to"), term("@context", null, "keyword"), term("type", "@type"), term("content", AS + "content"),
    term("https://example.test/ns#flag", "https://example.test/ns#flag", "iri"), term("mystery", null, "undefined"),
    term("name", AS + "name")];
  const blocks = draftBlocks(doc, terms);
  const claimed = blocks.flatMap(block => block.kind === "content" ? Object.values(block.keys).filter(Boolean) : block.keys);
  assert.deepEqual([...claimed].sort(), Object.keys(doc).sort());
  assert.deepEqual(blocks.map(block => block.id),
    ["property:to", "property:@context", "property:type", "content", "property:https://example.test/ns#flag", "property:mystery"]);
  const content = blocks.find(block => block.kind === "content");
  assert.deepEqual(content?.keys, {name: "name", summary: null, content: "content"});
});

test("Content takes meaning, not names: a compact IRI counts, a language map or a non-string stays generic", () => {
  const doc = {"as:content": "hi", "nameMap": {"en": "T"}, "summary": ["not", "a", "string"]};
  const blocks = draftBlocks(doc, [term("as:content", AS + "content"), term("nameMap", AS + "name", "term", true), term("summary", AS + "summary")]);
  assert.deepEqual(blocks.map(block => block.id), ["content", "property:nameMap", "property:summary"]);
  assert.deepEqual(blocks[0].kind === "content" && blocks[0].keys, {name: null, summary: null, content: "as:content"});
});

test("a document no bundled context reads offers no Content block: a new `content` would mean nothing", () => {
  assert.deepEqual(draftBlocks({"content": "hi"}, [term("content", null, "undefined")]).map(block => block.id), ["property:content"]);
  assert.equal(draftBlocks({"type": "Note"}, [term("type", "@type")]).at(-1)?.id, "content");
});
