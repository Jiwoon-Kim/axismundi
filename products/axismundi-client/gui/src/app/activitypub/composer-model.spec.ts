import assert from "node:assert/strict";
import { test } from "node:test";
import { editMember, insertMention, mentionParts, parseDocument } from "./composer-model.ts";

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
