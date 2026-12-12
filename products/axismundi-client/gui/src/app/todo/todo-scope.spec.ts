import assert from "node:assert/strict";
import { test } from "node:test";
import { listKey, newListTarget, partition } from "./todo-scope.ts";

const own = {id: "a2", isPersonal: true, isReadOnly: false};
const shared = {id: "a628", isPersonal: false, isReadOnly: false};

test("own Accounts come first; the rest are shared with me", () => {
  const {mine, shared: others} = partition([shared, own]);
  assert.deepEqual(mine.map(a => a.id), ["a2"]);
  assert.deepEqual(others.map(a => a.id), ["a628"]);
});

test("list keys keep equal ids from different Accounts apart", () => {
  assert.notEqual(listKey("a2", "L1"), listKey("a628", "L1"));
});

test("new list: a writable primary, else the one own Account, else no guess", () => {
  assert.equal(newListTarget([own, shared], "a628"), "a628");
  assert.equal(newListTarget([own, shared], undefined), "a2");
  assert.equal(newListTarget([own, shared], "a404"), "a2", "a primary the Session does not offer is ignored");
  assert.equal(newListTarget([own, {...own, id: "a3"}], undefined), null);
  assert.equal(newListTarget([{...own, isReadOnly: true}, shared], undefined), null);
});
