import { test } from "node:test";
import assert from "node:assert/strict";
import { backdropColor, fitBox, viewerStart, wrapIndex, zoomable } from "./media-viewer-model.ts";
import { averageColor } from "../timeline/blurhash.ts";
import type { MastodonMedia } from "../timeline/timeline-model.ts";

const media = (id: string, kind: string, url: string | null = `https://example.org/${id}.png`): MastodonMedia => ({
  id, kind, url, previewUrl: `https://example.org/${id}-small.png`, remoteUrl: null, description: `${id} alt`,
  width: 2000, height: 1000, blurhash: null, focus: null, duration: null, colors: null,
});

test("the viewer lists images, videos and GIFVs in the status's order, without audio, from the one clicked", () => {
  const all = [media("a", "image"), media("v", "video"), media("s", "audio"), media("g", "gifv"), media("b", "image")];
  const start = viewerStart(all, all[3]!);
  assert.deepEqual(start?.items.map(item => [item.kind, item.url]), [
    ["image", "https://example.org/a.png"], ["video", "https://example.org/v.png"],
    ["gifv", "https://example.org/g.png"], ["image", "https://example.org/b.png"],
  ]);
  assert.equal(start?.index, 2);
  assert.equal(start?.items[3]?.description, "b alt");
});

test("audio, a video without its file, or an image with nothing to load, does not open the viewer", () => {
  const all = [media("a", "image"), media("s", "audio"), media("v", "video", null), media("n", "image", null)];
  assert.equal(viewerStart(all, all[1]!), null);
  assert.equal(viewerStart(all, all[2]!), null);
  assert.deepEqual(viewerStart(all, all[0]!)?.items.length, 2);
  all[3] = {...all[3]!, previewUrl: null};
  assert.equal(viewerStart(all, all[3]!), null);
});

test("a video is fitted to the view at its ratio, 16:9 without one", () => {
  assert.deepEqual(fitBox(1280, 720, 1000, 800), {width: 1000, height: 563});
  assert.deepEqual(fitBox(720, 1280, 1000, 800), {width: 450, height: 800});
  assert.deepEqual(fitBox(null, null, 1600, 800), {width: 1422, height: 800});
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
