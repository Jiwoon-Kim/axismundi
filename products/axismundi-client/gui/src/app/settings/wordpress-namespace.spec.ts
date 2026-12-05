import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { formatNamespaceJson, namespaceResources } from "./wordpress-connection.ts";

test("namespace fixture preserves the original index and summarizes endpoint methods and args", () => {
  const fixture = JSON.parse(readFileSync(new URL("./wordpress-namespace.fixture.json", import.meta.url), "utf8"));
  const raw = JSON.parse(fixture.raw);
  const routes = raw.routes as Record<string, {
    endpoints: {methods: string[]; args: Record<string, unknown> | []}[];
  }>;
  assert.equal(fixture.namespace, raw.namespace);
  assert.deepEqual(fixture.routes, Object.entries(routes).map(([path, route]) => ({
    path,
    methods: [...new Set(route.endpoints.flatMap(endpoint => endpoint.methods))].sort(),
    args: [...new Set(route.endpoints.flatMap(endpoint => Object.keys(endpoint.args)))].sort(),
  })));
});

test("resource discovery keeps unrecognized collections without treating regex routes as resources", () => {
  const paths = ["/wp/v2/posts", "/wp/v2/posts/(?P<id>[0-9]+)", "/wp/v2/pages", "/wp/v2/activity-log-events"];
  const routes = paths.map(path => ({path, methods: ["GET"], args: []}));
  assert.deepEqual(namespaceResources(routes, ["posts"]).map(row => [row.name, row.status]), [
    ["activity-log-events", "Advertised · Not in this app"],
    ["Pages", "Advertised · Not in this app"], ["Posts", "In this app · Read-only"],
  ]);
  assert.equal(namespaceResources(routes, []).find(row => row.name === "Posts")?.status, "Advertised · Not in this app");
  // Users has its own read-only screen, whatever post types the site reports.
  assert.equal(namespaceResources([{path: "/wp/v2/users", methods: ["GET"], args: []}], [])[0].status, "In this app · Read-only");
});

test("formatted JSON is separate from the received text", () => {
  const raw = '{"namespace":"wp/v2","routes":{},"_links":{}}';
  assert.equal(formatNamespaceJson(raw), '{\n  "namespace": "wp/v2",\n  "routes": {},\n  "_links": {}\n}');
});
