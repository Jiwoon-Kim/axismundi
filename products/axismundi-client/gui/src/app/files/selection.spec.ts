import assert from "node:assert/strict";
import test from "node:test";
import { NOTHING, everything, pick, step, type Selection } from "./selection.ts";

const order = ["a", "b", "c", "d", "e"];
const ids = (selection: Selection) => [...selection.ids].sort();

test("a plain click selects that item alone and makes it the anchor", () => {
  const one = pick(everything(order), order, "c", false, false);
  assert.deepEqual(ids(one), ["c"]);
  assert.equal(one.anchor, "c");
  assert.equal(one.lead, "c");
});

test("Ctrl/Cmd adds and removes one item, keeping the rest", () => {
  let selection = pick(NOTHING, order, "b", false, false);
  selection = pick(selection, order, "d", true, false);
  assert.deepEqual(ids(selection), ["b", "d"]);
  selection = pick(selection, order, "b", true, false);
  assert.deepEqual(ids(selection), ["d"]);
  assert.equal(selection.lead, "b", "the item just acted on leads, even when it was removed");
});

test("Shift selects from the anchor in screen order, either way, replacing the rest", () => {
  let selection = pick(NOTHING, order, "b", false, false);
  selection = pick(selection, order, "d", false, true);
  assert.deepEqual(ids(selection), ["b", "c", "d"]);
  selection = pick(selection, order, "a", false, true);
  assert.deepEqual(ids(selection), ["a", "b"], "the anchor stays where the range started");
  assert.equal(selection.anchor, "b");
});

test("Ctrl+Shift adds a range to what is already selected", () => {
  let selection = pick(NOTHING, order, "a", false, false);
  selection = pick(selection, order, "c", true, false);
  selection = pick(selection, order, "e", true, true);
  assert.deepEqual(ids(selection), ["a", "c", "d", "e"]);
});

test("Shift with no anchor, or one that left the folder, selects just the clicked item", () => {
  assert.deepEqual(ids(pick(NOTHING, order, "c", false, true)), ["c"]);
  const gone: Selection = {ids: new Set(["x"]), anchor: "x", lead: "x"};
  assert.deepEqual(ids(pick(gone, order, "c", false, true)), ["c"]);
});

test("arrows move the lead and select it alone; Shift extends from the anchor", () => {
  let selection = step(NOTHING, order, 1, false);
  assert.deepEqual(ids(selection), ["a"], "Down with nothing selected starts at the first item");
  assert.deepEqual(ids(step(NOTHING, order, -1, false)), ["e"], "Up starts at the last");
  selection = step(selection, order, 1, true);
  selection = step(selection, order, 1, true);
  assert.deepEqual(ids(selection), ["a", "b", "c"]);
  selection = step(selection, order, -1, true);
  assert.deepEqual(ids(selection), ["a", "b"]);
  selection = step(selection, order, 1, false);
  assert.deepEqual(ids(selection), ["c"]);
});

test("steps stop at the ends; Home and End jump there", () => {
  const last = step(pick(NOTHING, order, "d", false, false), order, 3, false);
  assert.deepEqual(ids(last), ["e"]);
  assert.deepEqual(ids(step(last, order, -Infinity, false)), ["a"]);
  assert.deepEqual(ids(step(pick(NOTHING, order, "b", false, false), order, Infinity, true)), ["b", "c", "d", "e"]);
  assert.equal(step(NOTHING, [], 1, false), NOTHING);
});

test("select all leaves the first item as anchor and lead", () => {
  const all = everything(order);
  assert.deepEqual(ids(all), order);
  assert.equal(all.anchor, "a");
});
