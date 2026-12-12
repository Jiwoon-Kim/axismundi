import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { access, type Outcome, refusal, type Snapshot, todosIn } from "./todo-model.ts";

const fixture: {snapshot: Snapshot; outcome: {applied: Outcome; rejected: Outcome}} =
  JSON.parse(readFileSync(new URL("todo.fixture.json", import.meta.url), "utf8"));

test("the Rust fixture exposes the fields Todo reads", () => {
  const [mine, shared] = fixture.snapshot.lists;
  assert.equal(fixture.snapshot.accountId, "a1");
  assert.equal(access(mine), "owner");
  assert.equal(mine.sharedWith, 1);
  assert.equal(access(shared), "read");
  assert.equal(shared.sharedWith, null);
  assert.deepEqual(todosIn(fixture.snapshot, "L2").map(todo => [todo.title, todo.done]), [["Finished", true]]);
});

test("a per-item refusal reads as the server's type", () => {
  assert.equal(refusal(fixture.outcome.applied), null);
  assert.equal(refusal(fixture.outcome.rejected), "forbidden");
});
