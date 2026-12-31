import { test } from "node:test";
import assert from "node:assert/strict";
import { boostButton, interacted, withAnswer } from "./interaction-model.ts";
import type { MastodonStatus } from "./timeline-model.ts";

const status = {id: "1", favourited: false, reblogged: false, favouritesCount: 2, reblogsCount: 1, visibility: "public",
  account: {id: "7"}} as unknown as MastodonStatus;

test("a like's answer changes only the like, a boost's only the boost, and a write on its way only its flag", () => {
  assert.equal(interacted(status, undefined, undefined, undefined), status);
  const like = {favourited: true, favouritesCount: 3, at: 10};
  const boost = {reblogged: true, reblogsCount: 4, at: 20};
  assert.deepEqual(pick(interacted(status, {like}, undefined, undefined)), [true, false, 3, 1]);
  assert.deepEqual(pick(interacted(status, {boost}, undefined, undefined)), [false, true, 2, 4]);
  assert.deepEqual(pick(interacted(status, {like, boost}, undefined, undefined)), [true, true, 3, 4], "neither undoes the other");
  assert.deepEqual(pick(interacted(status, {like}, {reblogged: true}, undefined)), [true, true, 3, 1]);
  assert.deepEqual(pick(interacted(status, undefined, {favourited: true}, undefined)), [true, false, 2, 1]);
});

test("answers in either order: a late like's answer, made before the boost, does not undo the boost", () => {
  // Both sent from a post with neither; the server took the like first, so its answer says reblogged: false.
  const likeAnswer = {...status, favourited: true, favouritesCount: 3, reblogged: false, reblogsCount: 1};
  const boostAnswer = {...status, favourited: true, favouritesCount: 3, reblogged: true, reblogsCount: 2};
  const boostFirst = withAnswer(withAnswer(undefined, "reblogged", boostAnswer, 10), "favourited", likeAnswer, 20);
  const likeFirst = withAnswer(withAnswer(undefined, "favourited", likeAnswer, 10), "reblogged", boostAnswer, 20);
  for (const answered of [boostFirst, likeFirst]) {
    assert.deepEqual(pick(interacted(status, answered, undefined, undefined)), [true, true, 3, 2]);
  }
  // The same the other way round: the server took the boost first, so the boost's answer says favourited: false.
  const early = withAnswer(withAnswer(undefined, "favourited", {...status, favourited: true, favouritesCount: 3}, 10),
    "reblogged", {...status, favourited: false, reblogged: true, reblogsCount: 2}, 20);
  assert.deepEqual(pick(interacted(status, early, undefined, undefined)), [true, true, 3, 2]);
});

test("a copy read after an answer shows as read; one read before it, or of unknown age, takes the answer", () => {
  const like = {favourited: true, favouritesCount: 3, at: 10};
  assert.deepEqual(pick(interacted(status, {like}, undefined, 5)), [true, false, 3, 1], "read before the answer");
  assert.deepEqual(pick(interacted(status, {like}, undefined, 15)), [false, false, 2, 1], "read after: the server's newer copy");
  assert.deepEqual(pick(interacted(status, {like}, {favourited: true}, 15)), [true, false, 2, 1], "a write on its way still shows");
});

test("boost follows Mastodon web: public and unlisted, one's own followers-only post, never another's", () => {
  assert.deepEqual(boostButton(status, "1"), {label: "Boost", disabled: false, hint: null});
  assert.equal(boostButton({...status, visibility: "unlisted"}, null).disabled, false);
  assert.deepEqual(boostButton({...status, visibility: "private"}, "7"), {label: "Boost", disabled: false, hint: "Share again with your followers"});
  assert.equal(boostButton({...status, visibility: "private"}, "8").disabled, true);
  assert.equal(boostButton({...status, visibility: "direct"}, "7").disabled, true);
  assert.deepEqual(boostButton({...status, reblogged: true, visibility: "private"}, "8"), {label: "Unboost", disabled: false, hint: null});
});

function pick(s: MastodonStatus) {
  return [s.favourited, s.reblogged, s.favouritesCount, s.reblogsCount];
}
