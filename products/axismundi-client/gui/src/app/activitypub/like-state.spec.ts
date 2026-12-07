import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { type LikeState, collectionLabel, likeLabel, likePressed } from "./like-state.ts";

const states: LikeState[] = JSON.parse(readFileSync(new URL("like-state.fixture.json", import.meta.url), "utf8"));

test("Rust's Like states drive the button: an unknown result repeats its own request", () => {
  assert.deepEqual(states.map(state => state.state), ["unknown", "liking", "liked", "liked", "unliking", "unliked"]);
  // Pressing sends an Undo only for a recorded Like (or an Undo still waiting); "liking" presses Like again.
  assert.deepEqual(states.map(likePressed), [false, false, true, true, true, false]);
  // A Like the server gave no IRI for cannot be undone from here; "unknown" is not "not liked", it just offers Like.
  assert.deepEqual(states.map(state => likeLabel(state).canUndo), [false, false, true, false, true, false]);
  assert.equal(likeLabel(states[0]).note, null);
  assert.match(likeLabel(states[1]).note ?? "", /not known/);
});

test("A collection button names its count only when the server gave one", () => {
  assert.equal(collectionLabel("likes", 20), "20 likes");
  assert.equal(collectionLabel("likes", 1), "1 like");
  assert.equal(collectionLabel("replies", 0), "0 replies");
  assert.equal(collectionLabel("shares", null), "Shares");
});
