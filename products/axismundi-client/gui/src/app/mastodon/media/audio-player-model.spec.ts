import { test } from "node:test";
import assert from "node:assert/strict";
import { formatTime, frequencyBands, readVolume, seekFraction, springStep, stepVolume } from "./audio-player-model.ts";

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

test("visualizer bands are Mastodon's: bins 100..600, -100..-10 dB as sqrt(1 - |dB|/100), silence 0", () => {
  const data = new Float32Array(1024).fill(-Infinity);
  assert.deepEqual(frequencyBands(data, 3), [0, 0, 0]);
  data.fill(-10, 100, 600);
  // 500 bins in chunks of 167: the last holds 166 and is still divided by 167, as Mastodon's.
  const loud = frequencyBands(data, 3), full = Math.sqrt(0.9);
  assert.ok(Math.abs(loud[0]! - full) < 1e-6 && Math.abs(loud[1]! - full) < 1e-6, "loud is sqrt(0.9)");
  assert.ok(Math.abs(loud[2]! - full * 166 / 167) < 1e-6);
  data.fill(-200, 100, 600);
  assert.deepEqual(frequencyBands(data, 3), [0, 0, 0], "below -100 dB is clamped to it");
  const ramp = new Float32Array(1024).fill(-Infinity);
  ramp.fill(-10, 434, 600);
  const [low, mid, high] = frequencyBands(ramp, 3);
  assert.equal(low, 0);
  assert.ok(mid! < high! && high! > 0.9, "the loud bins land in the last chunk");
});

test("the spring settles on its target and a long frame is cut short", () => {
  let spring = {value: 50, velocity: 0};
  for (let i = 0; i < 120; i++) spring = springStep(spring, 60, 1 / 60);
  assert.ok(Math.abs(spring.value - 60) < 0.05);
  const once = springStep({value: 50, velocity: 0}, 60, 10);
  assert.deepEqual(once, springStep({value: 50, velocity: 0}, 60, 1 / 15));
});
