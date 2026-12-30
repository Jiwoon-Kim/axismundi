import { test } from "node:test";
import assert from "node:assert/strict";
import { formatTime, readVolume, seekFraction, stepVolume } from "./audio-player-model.ts";

test("time reads as Mastodon web's player: mm:ss, hours only from an hour", () => {
  assert.equal(formatTime(0), "00:00");
  assert.equal(formatTime(9.9), "00:09");
  assert.equal(formatTime(182.5), "03:02");
  assert.equal(formatTime(3661), "01:01:01");
  assert.equal(formatTime(Number.NaN), "00:00");
});

test("the volume starts at half, and keeps a stored one", () => {
  assert.deepEqual(readVolume(null), {volume: 0.5, muted: false});
  assert.deepEqual(readVolume("not json"), {volume: 0.5, muted: false});
  assert.deepEqual(readVolume('{"volume":0.2,"muted":true}'), {volume: 0.2, muted: true});
  assert.deepEqual(readVolume('{"volume":7}'), {volume: 0.5, muted: false});
});

test("a volume step stays in range and mutes at zero", () => {
  assert.deepEqual(stepVolume({volume: 0.1, muted: false}, -0.15), {volume: 0, muted: true});
  assert.deepEqual(stepVolume({volume: 0.95, muted: true}, 0.15), {volume: 1, muted: false});
});

test("the seek point is clamped and mirrored right to left", () => {
  assert.equal(seekFraction(150, 100, 200, false), 0.25);
  assert.equal(seekFraction(150, 100, 200, true), 0.75);
  assert.equal(seekFraction(0, 100, 200, false), 0);
  assert.equal(seekFraction(400, 100, 200, false), 1);
  assert.equal(seekFraction(150, 100, 0, false), 0);
});
