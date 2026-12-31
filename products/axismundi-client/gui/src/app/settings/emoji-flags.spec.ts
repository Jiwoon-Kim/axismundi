import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { readFileSync } from "node:fs";
import test from "node:test";

// The client bundles a copy of the emoji plugin's Noto flag subset. A second copy drifts unless something checks it.
const FONTS = "../../assets/fonts/noto-color-emoji-flags/";
const SOURCE = "../../../../../wordpress/plugins/axismundi-emoji/assets/fonts/noto-color-emoji/axismundi-noto-colrv1-flags.woff2";
const sha256 = (path: string) => createHash("sha256").update(readFileSync(new URL(path, import.meta.url))).digest("hex").toUpperCase();

test("the bundled flag font is the emoji plugin's subset, byte for byte, with the hash its source notes record", () => {
  const copy = sha256(FONTS + "axismundi-noto-colrv1-flags.woff2");
  assert.equal(copy, sha256(SOURCE));
  assert.equal(copy, "E75981A2F2C74DAE6C2538FC9ADDA92C3033AABE27763B15C89FBE4C04204562");
  assert.ok(readFileSync(new URL(FONTS + "source.txt", import.meta.url), "utf8").includes(copy), "source.txt records the hash");
});
