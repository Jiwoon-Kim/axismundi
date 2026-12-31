import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { readFileSync } from "node:fs";
import test from "node:test";
import { NOTO_EMOJI_VERSION } from "./emoji-font.ts";
import { UNICODE_EMOJI_VERSION } from "./unicode-catalogue-model.ts";

const read = (path: string) => readFileSync(new URL(path, import.meta.url));
const FONT = "../../assets/fonts/noto-color-emoji/axismundi-noto-colrv1.woff2";

// The font and its face are generated together; a font replaced without the script leaves the face's record behind.
test("the bundled Noto font is the one its generated face and source notes record", () => {
  const digest = createHash("sha256").update(read(FONT)).digest("hex").toUpperCase();
  const face = read("../../emoji-font.css").toString("utf8");
  assert.ok(face.includes(`Noto Color Emoji ${NOTO_EMOJI_VERSION} (COLRv1, WOFF2 SHA-256 ${digest})`), "emoji-font.css");
  assert.ok(read("../../assets/fonts/noto-color-emoji/source.txt").toString("utf8").includes(digest), "source.txt");
  assert.ok(read("../../../../scripts/build-noto-emoji-font.py").toString("utf8").includes(`VERSION = "${NOTO_EMOJI_VERSION}"`), "the generator");
  // A text-only character outside the font must not ask for the file; the space is left out on purpose.
  assert.ok(face.includes("unicode-range: U+23, U+2A, U+30-39, U+A9") && !/U\+20[,;-]/.test(face.split("unicode-range:")[1]!.slice(0, 30)));
});

test("the version Appearance shows for the picker's list is the bundled catalogue's", () => {
  const flags = JSON.parse(read(`../../assets/emoji/unicode/rgi-${UNICODE_EMOJI_VERSION}/flags.json`).toString("utf8"));
  assert.equal(flags.unicodeVersion, UNICODE_EMOJI_VERSION);
});
