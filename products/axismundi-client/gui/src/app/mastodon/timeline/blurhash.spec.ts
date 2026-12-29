import assert from "node:assert/strict";
import { test } from "node:test";
import { decodeBlurhash, isBlurhash } from "./blurhash.ts";

// The example hash on blurha.sh: 4×3 components.
const EXAMPLE = "LEHV6nWB2yk8pyo0adR*.7kCMdnj";

test("a blurhash's length follows its component count", () => {
  assert.ok(isBlurhash(EXAMPLE));
  assert.ok(!isBlurhash(EXAMPLE.slice(0, -2)), "a hash missing a component is refused");
  assert.ok(!isBlurhash("L€HV6nWB2yk8pyo0adR*.7kCMdnj"), "a character outside base83 is refused");
  assert.ok(!isBlurhash(""));
});

test("decoding gives opaque pixels whose average is the hash's base colour", () => {
  const pixels = decodeBlurhash(EXAMPLE, 32, 32)!;
  assert.equal(pixels.length, 32 * 32 * 4);
  let r = 0, g = 0, b = 0;
  for (let i = 0; i < pixels.length; i += 4) {
    assert.equal(pixels[i + 3], 255);
    r += pixels[i]!; g += pixels[i + 1]!; b += pixels[i + 2]!;
  }
  const n = 32 * 32;
  // The DC term "HV6n" is rgb(151, 150, 149) in sRGB; the AC terms average out near it (gamma bends it a little).
  for (const [got, want] of [[r / n, 151], [g / n, 150], [b / n, 149]] as const) {
    assert.ok(Math.abs(got - want) < 25, `${got} near ${want}`);
  }
  assert.equal(decodeBlurhash("nope", 4, 4), null);
});
