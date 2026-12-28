import assert from "node:assert/strict";
import test from "node:test";
import { scaffoldLayout } from "./scaffold-layout.ts";

test("navigation rail keeps search over the list and reads beside it", () => {
  assert.deepEqual(scaffoldLayout("navigation-rail", true),
    {appBarScope: "pane", navigation: "rail", reading: "side", compose: "fab"});
});

test("search app bar spans the window, switches apps by menu and opens a message in place of the list", () => {
  assert.deepEqual(scaffoldLayout("search-app-bar", true),
    {appBarScope: "window", navigation: "menu", reading: "replace", compose: "panel"});
});

test("a compact window reads one pane at a time with either setting", () => {
  assert.equal(scaffoldLayout("navigation-rail", false).reading, "replace");
  assert.equal(scaffoldLayout("navigation-rail", false).appBarScope, "pane");
  assert.equal(scaffoldLayout("search-app-bar", false).reading, "replace");
});

test("the search app bar keeps its bar in a compact window instead of falling back to the rail", () => {
  assert.deepEqual(scaffoldLayout("search-app-bar", false), scaffoldLayout("search-app-bar", true));
  assert.equal(scaffoldLayout("search-app-bar", false).navigation, "menu");
});
