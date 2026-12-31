import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { filterHides, filterList, filterTitles, filterVerdict, nextExpiry, serverContext } from "./filter-model.ts";
import type { MastodonFilterResult, MastodonHomePage, MastodonStatus } from "./timeline-model.ts";

const fixture: {home: MastodonHomePage} =
  JSON.parse(readFileSync(new URL("../mastodon-timeline.fixture.json", import.meta.url), "utf8"));
const NOW = Date.parse("2025-06-01T00:00:00Z");

function result(id: string, action: string, context = ["home"], expiresAt: string | null = null): MastodonFilterResult {
  return {filter: {id, title: `F${id}`, context, expiresAt, filterAction: action}, keywordMatches: [], statusMatches: []};
}

function row(filtered: MastodonFilterResult[], author = "7"): MastodonStatus {
  const base = fixture.home.items[0]!;
  const shown = base.reblog ?? base;
  return {...shown, reblog: null, account: {...shown.account, id: author}, filtered};
}

test("the IPC fixture carries the boosted status's filter results", () => {
  const boost = fixture.home.items[0]!;
  assert.ok(boost.reblog, "the first row is a boost");
  const [food, pictures] = boost.reblog.filtered;
  assert.deepEqual([food!.filter.title, food!.filter.filterAction, food!.filter.context], ["Food", "warn", ["home", "public"]]);
  assert.equal(pictures!.filter.filterAction, "blur");
  assert.equal(pictures!.filter.expiresAt, "2026-01-01T00:00:00.000Z");
});

test("a boost is judged by the boosted status's results and author", () => {
  const boost = fixture.home.items[0]!;
  const verdict = filterVerdict(boost, "home", null, NOW);
  assert.deepEqual(verdict, {action: "warn", titles: ["Food", "Pictures"], media: ["Pictures"]});
  assert.equal(filterVerdict(boost, "home", boost.reblog!.account.id, NOW).action, null, "the reader's own post, boosted");
  assert.equal(filterVerdict(boost, "home", boost.account.id, NOW).action, "warn", "boosting is not writing it");
});

test("hide hides in lists and warns where the reader asked for the status", () => {
  const hidden = row([result("1", "hide", ["home", "thread", "public", "account", "notifications"])]);
  for (const place of ["home", "thread", "public", "account", "notifications"] as const) {
    assert.equal(filterHides(hidden, place, null, NOW), true, place);
  }
  for (const place of ["detailed", "bookmarks", "favourites", "search"] as const) {
    assert.equal(filterVerdict(hidden, place, null, NOW).action, "warn", place);
  }
});

test("a filter applies only in its contexts and until it expires", () => {
  assert.deepEqual([serverContext("detailed"), serverContext("bookmarks"), serverContext("favourites"), serverContext("search")],
    ["thread", "home", "home", "public"]);
  const home = row([result("1", "hide", ["home"])]);
  assert.equal(filterVerdict(home, "public", null, NOW).action, null);
  assert.equal(filterVerdict(home, "bookmarks", null, NOW).action, "warn", "bookmarks read the home context");
  assert.equal(filterVerdict(row([result("1", "warn", ["thread"])]), "detailed", null, NOW).action, "warn");
  assert.equal(filterVerdict(row([result("1", "hide", ["home"], "2025-05-31T23:59:59Z")]), "home", null, NOW).action, null, "expired");
  assert.equal(filterVerdict(row([result("1", "hide", ["home"], "2025-06-01T00:00:01Z")]), "home", null, NOW).action, "hide");
});

test("blur alone only hides the media; hide wins over warn", () => {
  assert.deepEqual(filterVerdict(row([result("1", "blur")]), "home", null, NOW), {action: null, titles: ["F1"], media: ["F1"]});
  assert.equal(filterVerdict(row([result("1", "warn"), result("2", "hide")]), "home", null, NOW).action, "hide");
  assert.equal(filterVerdict(row([result("1", "hide")], "me"), "home", "me", NOW).action, null, "own posts are left alone");
});

test("a status with no filtered field, from an older backend, matches nothing", () => {
  const {filtered: _, ...old} = row([]);
  assert.equal(filterVerdict(old as MastodonStatus, "home", null, NOW).action, null);
});

test("a card wakes at the earliest expiry still to come", () => {
  const expiring = row([result("1", "warn", ["home"], "2025-06-01T02:00:00Z"), result("2", "blur", ["home"], "2025-06-01T01:00:00Z"),
    result("3", "warn", ["home"], "2025-05-01T00:00:00Z"), result("4", "warn")]);
  assert.equal(nextExpiry(expiring, NOW), Date.parse("2025-06-01T01:00:00Z"));
  assert.equal(nextExpiry(expiring, Date.parse("2025-06-01T01:00:00Z")), Date.parse("2025-06-01T02:00:00Z"), "the next one after it");
  assert.equal(nextExpiry(row([result("4", "warn")]), NOW), null, "a filter that never expires sets no timer");
});

test("titles read as Mastodon web joins them", () => {
  assert.equal(filterList(["A"]), "A");
  assert.equal(filterList(["A", "B", "C"]), "A, B, and C");
  assert.equal(filterTitles(["A", "B"]), "A, B");
});
