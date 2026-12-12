import assert from "node:assert/strict";
import { test } from "node:test";
import { accountsIn, initialScope, listKey, newListTarget, scopeValue } from "./todo-scope.ts";

const accounts = [{id: "a2", isReadOnly: false}, {id: "a628", isReadOnly: false}];

test("a remembered valid choice wins over the primary", () => {
  assert.deepEqual(initialScope("a:a628", accounts, "a2"), {accountId: "a628"});
  assert.equal(initialScope("all", accounts, "a2"), "all");
});

test("a stale choice falls back to the primary, then to all", () => {
  assert.deepEqual(initialScope("a:a999", accounts, "a2"), {accountId: "a2"});
  assert.equal(initialScope("a:a999", accounts, undefined), "all");
  assert.equal(initialScope(null, accounts, "a404"), "all", "a primary the Session does not offer for Todo is ignored");
});

test("scope round-trips through storage and filters Accounts", () => {
  assert.deepEqual(initialScope(scopeValue({accountId: "a2"}), accounts, undefined), {accountId: "a2"});
  assert.deepEqual(accountsIn({accountId: "a628"}, accounts).map(a => a.id), ["a628"]);
  assert.equal(accountsIn("all", accounts).length, 2);
});

test("list keys keep equal ids from different Accounts apart", () => {
  assert.notEqual(listKey("a2", "L1"), listKey("a628", "L1"));
});

test("the all view never picks a new-list target silently", () => {
  assert.equal(newListTarget("all", accounts), null);
  assert.equal(newListTarget("all", [{id: "a2", isReadOnly: false}, {id: "a9", isReadOnly: true}]), "a2");
  assert.equal(newListTarget({accountId: "a628"}, accounts), "a628");
});
