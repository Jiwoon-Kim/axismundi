import assert from "node:assert/strict";
import test from "node:test";
import { RETRY_DELAYS_MS, politely } from "./politely.ts";

test("429 is asked again after a pause, twice at most; anything else fails at once", async () => {
  const waited: number[] = [];
  const wait = async (ms: number) => { waited.push(ms); };
  let calls = 0;
  assert.equal(await politely(async () => { if (++calls < 3) throw {status: 429}; return "ok"; }, wait), "ok");
  assert.deepEqual(waited, [...RETRY_DELAYS_MS]);

  calls = 0; waited.length = 0;
  await assert.rejects(politely(async () => { calls++; throw {status: 429}; }, wait), {status: 429});
  assert.equal(calls, 3);

  calls = 0; waited.length = 0;
  await assert.rejects(politely(async () => { calls++; throw {status: 500}; }, wait), {status: 500});
  assert.deepEqual([calls, waited], [1, []]);
  await assert.rejects(politely(async () => { throw null; }, wait));
});
