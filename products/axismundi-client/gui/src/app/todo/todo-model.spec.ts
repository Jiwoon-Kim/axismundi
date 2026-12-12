import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { access, applyChange, type Outcome, refusal, type Snapshot, todoRows, todosIn } from "./todo-model.ts";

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

test("Todo mutations affect only their item and leave the original snapshot available for rollback", () => {
  const snapshot = fixture.snapshot;
  const [first, second] = snapshot.todos;
  const completed = applyChange(snapshot, {kind: "setDone", id: first.id, done: !first.done}, first.id);
  const renamed = applyChange(completed, {kind: "renameTodo", id: second.id, title: "Renamed"}, second.id);
  assert.equal(renamed.todos[0].done, !first.done);
  assert.equal(renamed.todos[1].title, "Renamed");
  assert.equal(completed.todos[1], second);
  assert.equal(snapshot.todos[0], first);
});

test("a create acknowledged after a refresh does not duplicate its server id", () => {
  const change = {kind: "createTodo", listId: "L1", title: "New"} as const;
  const after = applyChange(fixture.snapshot, change, "new-id");
  assert.equal(after.todos.at(-1)?.id, "new-id");
  assert.equal(applyChange(after, change, "new-id"), after);
});

test("subtodos render below their parent and become standalone when their parent is deleted", () => {
  const snapshot = fixture.snapshot;
  assert.deepEqual(todoRows(todosIn(snapshot, "L1")).map(({todo, depth}) => [todo.id, depth]), [
    ["T1", 0], ["T3", 1],
  ]);
  const removed = applyChange(snapshot, {kind: "destroyTodo", id: "T1"}, "T1");
  assert.deepEqual(todoRows(todosIn(removed, "L1")).map(({todo, depth}) => [todo.id, depth]), [["T3", 0]]);
});
