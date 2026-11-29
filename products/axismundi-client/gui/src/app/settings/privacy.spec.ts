import assert from "node:assert/strict";
import test from "node:test";
import { readPrivacy } from "./privacy.ts";

test("external images through Photon load by default; only a stored false turns them off", () => {
  assert.equal(readPrivacy(null).photonExternalImages, true);
  assert.equal(readPrivacy("not json").photonExternalImages, true);
  assert.equal(readPrivacy('{"photonExternalImages":"no"}').photonExternalImages, true);
  assert.equal(readPrivacy('{"photonExternalImages":false}').photonExternalImages, false);
});
