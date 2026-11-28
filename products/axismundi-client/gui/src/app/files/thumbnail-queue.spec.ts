import assert from "node:assert/strict";
import test from "node:test";
import { ThumbnailQueue } from "./thumbnail-queue.ts";

/** A queue whose requests finish only when the test says so. */
function harness(limit: number) {
  const sent: string[] = [];
  const finish = new Map<string, () => void>();
  const queue = new ThumbnailQueue<string>(limit, key => {
    sent.push(key);
    return new Promise<void>(resolve => finish.set(key, resolve));
  });
  const settle = async (key: string) => { finish.get(key)!(); finish.delete(key); for (let i = 0; i < 5; i++) await Promise.resolve(); };
  return {queue, sent, settle};
}

test("no more than the limit is in flight, and the rest go out as answers come back", async () => {
  const {queue, sent, settle} = harness(2);
  for (const key of ["a", "b", "c", "d"]) queue.want(key, key);
  await Promise.resolve();
  assert.deepEqual(sent, ["a", "b"]);
  assert.equal(queue.waitingCount, 2);
  await settle("a");
  assert.deepEqual(sent, ["a", "b", "c"]);
});

test("tiles scrolled past before their turn are never sent", async () => {
  const {queue, sent, settle} = harness(1);
  for (let i = 0; i < 50; i++) queue.want(`k${i}`, `k${i}`);
  // The view moved on: everything but the last three left it.
  for (let i = 0; i < 47; i++) queue.drop(`k${i}`);
  assert.equal(queue.waitingCount, 3);
  await Promise.resolve();
  await settle("k0");
  await settle("k47");
  await settle("k48");
  assert.deepEqual(sent, ["k0", "k47", "k48", "k49"]);
});

test("a key waiting or in flight is not queued twice; clear drops only what is not sent", async () => {
  const {queue, sent, settle} = harness(1);
  queue.want("a", "a"); queue.want("a", "a"); queue.want("b", "b"); queue.want("b", "b");
  await Promise.resolve();
  queue.want("a", "a");
  assert.equal(queue.waitingCount, 1);
  queue.clear();
  await settle("a");
  assert.deepEqual(sent, ["a"]);
  assert.equal(queue.runningCount, 0);
});

test("a failed request frees its place", async () => {
  const sent: string[] = [];
  const queue = new ThumbnailQueue<string>(1, async key => { sent.push(key); throw new Error("no"); });
  queue.want("a", "a"); queue.want("b", "b");
  for (let i = 0; i < 10; i++) await Promise.resolve();
  assert.deepEqual(sent, ["a", "b"]);
});
