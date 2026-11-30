import assert from "node:assert/strict";
import test from "node:test";
import { findShown, readShown, shownFor } from "./shown-connection.ts";

const stalwart = {id: 1, saved_key: "jmap:admin@example.org"};
const designbusan = {id: 3, saved_key: "wp:kimjiwoon96@designbusan.ai.kr"};
const unsaved = {id: 4, saved_key: null};

test("the remembered connection comes back after a reload, not the first one", () => {
  const shown = readShown(JSON.stringify(shownFor(designbusan)));
  assert.equal(findShown([stalwart, designbusan], shown), designbusan);
  // Restored in another order and with new run ids after a restart: still found by its saved key.
  assert.equal(findShown([{...designbusan, id: 9}, {...stalwart, id: 2}], shown)?.id, 9);
  // Not signed in (yet): nothing found, the caller keeps its default until it is.
  assert.equal(findShown([stalwart], shown), null);
});

test("an unsaved sign-in is found by id only while it is unsaved; a bad record is nothing", () => {
  const shown = readShown(JSON.stringify(shownFor(unsaved)));
  assert.equal(findShown([stalwart, unsaved], shown), unsaved);
  // After a restart id 4 may be a saved connection: not the one that was shown.
  assert.equal(findShown([{id: 4, saved_key: "jmap:alice"}], shown), null);
  for (const raw of [null, "", "x", "{}", "{\"id\":\"3\"}"]) assert.equal(readShown(raw), null, String(raw));
});
