import assert from "node:assert/strict";
import test from "node:test";
import { decideImage, filterSrcset, siteOrigin } from "./wordpress-images.ts";

const site = siteOrigin("https://designbusan.ai.kr/2026/09/01/post/");

test("the site's own pictures and Photon load at once, other hosts wait", () => {
  assert.deepEqual(decideImage("https://designbusan.ai.kr/wp-content/uploads/a.png", site),
    {action: "load", source: "designbusan.ai.kr", external: false});
  assert.deepEqual(decideImage("https://i0.wp.com/designbusan.ai.kr/wp-content/uploads/a.webp?w=1024&ssl=1", site),
    {action: "load", source: "designbusan.ai.kr", external: false});
  // Photon fetching another host: the request still goes to Photon, so it loads, marked external.
  assert.deepEqual(decideImage("https://i2.wp.com/blog.gravatar.com/wp-content/uploads/b.png?ssl=1", site),
    {action: "load", source: "blog.gravatar.com", external: true});
  // Settings › Privacy off: other sites through Photon wait; the site's own through Photon still loads.
  assert.deepEqual(decideImage("https://i2.wp.com/blog.gravatar.com/wp-content/uploads/b.png?ssl=1", site, false, false),
    {action: "hold", source: "blog.gravatar.com", external: true});
  assert.equal(decideImage("https://i2.wp.com/blog.gravatar.com/b.png", site, true, false).action, "load");
  assert.equal(decideImage("https://i0.wp.com/designbusan.ai.kr/wp-content/uploads/a.webp", site, false, false).action, "load");
  assert.equal(decideImage("https://upload.wikimedia.org/x.jpg", site, false, true).action, "hold");
  assert.deepEqual(decideImage("https://upload.wikimedia.org/x.jpg", site),
    {action: "hold", source: "upload.wikimedia.org", external: true});
  assert.equal(decideImage("https://picsum.photos/400", site, true).action, "load");
  // Lookalikes are not Photon.
  assert.equal(decideImage("https://i9.wp.com/designbusan.ai.kr/a.png", site).action, "hold");
  assert.equal(decideImage("https://evil.example/i0.wp.com/designbusan.ai.kr/a.png", site).action, "hold");
});

test("nothing but https leaves the frame, except the site's own loopback http and inline data", () => {
  assert.equal(decideImage("http://other.example/a.png", site, true).action, "drop");
  assert.equal(decideImage("javascript:alert(1)", site, true).action, "drop");
  assert.equal(decideImage("data:image/png;base64,iVBORw0KGgo=", site).action, "load");
  assert.equal(decideImage("data:text/html;base64,PHA+", site, true).action, "drop");
  const local = siteOrigin("http://localhost:8884/?p=1");
  assert.equal(decideImage("http://localhost:8884/wp-content/uploads/a.png", local).action, "load");
  assert.equal(decideImage("/wp-content/uploads/a.png", local).action, "load");
  assert.equal(siteOrigin("http://designbusan.ai.kr/"), null);
});

test("srcset keeps the candidates that load, so a rendition is still chosen", () => {
  const decide = (url: string) => decideImage(url, site);
  const srcset = "https://i0.wp.com/designbusan.ai.kr/a.webp?w=1024&ssl=1 1024w, https://i0.wp.com/designbusan.ai.kr/a.webp?resize=300%2C169&ssl=1 300w, https://tracker.example/a.png 768w";
  assert.equal(filterSrcset(srcset, decide),
    "https://i0.wp.com/designbusan.ai.kr/a.webp?w=1024&ssl=1 1024w, https://i0.wp.com/designbusan.ai.kr/a.webp?resize=300%2C169&ssl=1 300w");
  assert.equal(filterSrcset("https://tracker.example/a.png 1x", decide), null);
});
