import assert from "node:assert/strict";
import { test } from "node:test";
import { editMember, insertMention, isHtmlBody, mentionParts, parseDocument, publicAudience, setRecipients } from "./composer-model.ts";

test("recipient presets change only the actual To and Cc properties", () => {
  const raw = '{"type":"Note","to":"https://example.test/old","cc":["https://example.test/cc"],"audience":"https://example.test/a"}';
  for (const recipient of [publicAudience, "https://example.test/followers", null]) {
    const value = parseDocument(setRecipients(raw, recipient));
    assert.deepEqual(value, {type: "Note", audience: "https://example.test/a", ...(recipient ? {to: [recipient]} : {})});
  }
});

test("HTML Notes, including the default media type, are not plain text", () => {
  assert.equal(isHtmlBody({type: "Note", content: "<p>Hello</p>"}), true);
  assert.equal(isHtmlBody({type: "Note", mediaType: "Text/HTML; charset=utf-8"}), true);
  assert.equal(isHtmlBody({type: "Note", mediaType: "text/plain"}), false);
});

test("structured edits preserve unknown JSON source and do not change audience", () => {
  const raw = '{"type":"Note","content":"Hi @jo","to":{"id":"https://example.test/a"},"custom":9007199254740993123}';
  const updated = insertMention(raw, "Hi @jo", 3, 6, {name: "@joe", href: "https://example.test/joe"});
  assert.ok(updated.includes("9007199254740993123"));
  assert.deepEqual(parseDocument(updated)?.["to"], {id: "https://example.test/a"});
  assert.equal(parseDocument(updated)?.["content"], "Hi @joe ");
  assert.ok(editMember(updated, "content", "Hey").includes("9007199254740993123"));
  assert.equal(parseDocument('{"type":'), null);
});

test("only unambiguous exact mention tokens become links", () => {
  const joe = {name: "@joe", href: "https://example.test/joe"};
  const text = "Joe, joe@mail.example, @joey and @joe.";
  const parts = mentionParts(text, [joe, {name: "Joe", href: joe.href}]);
  assert.deepEqual(parts.filter(part => part.href), [{text: "@joe", href: joe.href}]);
  assert.equal(parts.map(part => part.text).join(""), text);
  assert.equal(mentionParts(text, [joe, {...joe, href: "https://example.test/other"}]).some(part => part.href), false);
});

test("editing one key in place keeps every other key, value and its position, unknown extensions included", () => {
  const raw = '{\n  "@context": ["https://www.w3.org/ns/activitystreams", {"ex": "https://example.test/ns#"}],\n  "ex:color": {"@value": "red", "x": [1, 2]},\n  "type": "Note",\n  "content": "old",\n  "mystery": null\n}';
  const edited = editMember(raw, "content", "new <b>text</b>");
  assert.equal(edited, raw.replace('"content": "old"', '"content": "new <b>text</b>"'));
  const added = editMember(raw, "summary", "s");
  assert.deepEqual(Object.keys(parseDocument(added) ?? {}), ["@context", "ex:color", "type", "content", "mystery", "summary"]);
  assert.ok(added.startsWith(raw.slice(0, raw.lastIndexOf("\n}"))));
});
