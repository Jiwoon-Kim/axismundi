import { test } from "node:test";
import assert from "node:assert/strict";
import { backdropColor, viewerStart, wrapIndex, zoomable } from "./media-viewer-model.ts";
import { averageColor } from "../timeline/blurhash.ts";
import type { MastodonMedia } from "../timeline/timeline-model.ts";

const media = (id: string, kind: string, url: string | null = `https://example.org/${id}.png`): MastodonMedia => ({
  id, kind, url, previewUrl: `https://example.org/${id}-small.png`, remoteUrl: null, description: `${id} alt`,
  width: 2000, height: 1000, blurhash: null, focus: null, duration: null, colors: null,
});

test("the viewer lists the status's images and starts at the one clicked", () => {
  const all = [media("a", "image"), media("v", "video"), media("b", "image"), media("c", "image")];
  const start = viewerStart(all, all[2]!);
  assert.deepEqual(start?.items.map(item => item.url), ["https://example.org/a.png", "https://example.org/b.png", "https://example.org/c.png"]);
  assert.equal(start?.index, 1);
  assert.equal(start?.items[1]?.description, "b alt");
});

test("a video, or an image with nothing to load, does not open the viewer", () => {
  const all = [media("a", "image"), media("v", "video"), media("n", "image", null)];
  assert.equal(viewerStart(all, all[1]!), null);
  all[2] = {...all[2]!, previewUrl: null};
  assert.equal(viewerStart(all, all[2]!), null);
});

test("an image with only a preview opens at the preview", () => {
  const only = media("p", "image", null);
  assert.equal(viewerStart([only], only)?.items[0]?.url, "https://example.org/p-small.png");
});

test("stepping wraps both ways", () => {
  assert.equal(wrapIndex(3, 3), 0);
  assert.equal(wrapIndex(-1, 3), 2);
  assert.equal(wrapIndex(0, 0), 0);
});

test("the backdrop keeps 30% of the blurhash's average colour", () => {
  // blurha.sh's example hash: characters 2..6 decode to an average of rgb(151, 150, 149).
  assert.equal(backdropColor(averageColor("LEHV6nWB2yk8pyo0adR*.7kCMdnj")), "rgb(45, 45, 45)");
  assert.equal(backdropColor(null), null);
  assert.equal(averageColor("nope"), null);
});

test("zoom is offered only for an image larger than the viewer", () => {
  assert.equal(zoomable({width: 2000, height: 1000}, 1600, 900), true);
  assert.equal(zoomable({width: 800, height: 600}, 1600, 900), false);
  assert.equal(zoomable({width: null, height: null}, 1600, 900), false);
});
