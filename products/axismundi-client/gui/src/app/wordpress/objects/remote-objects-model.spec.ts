import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { type RemoteObjectDetail, type RemoteObjectPage, cacheState, cacheStateLabel, hostName, readRemoteObjectsView,
  remoteObjectsRequest, remoteObjectsViewParams, sameRemoteObjectsView } from "./remote-objects-model.ts";

const fixture: {list: RemoteObjectPage; listView: RemoteObjectPage; get: RemoteObjectDetail} =
  JSON.parse(readFileSync(new URL("remote-objects.fixture.json", import.meta.url), "utf8"));
const NOW = new Date("2026-12-06T12:00:00Z");

test("the Rust fixture reads as the GUI types it: other servers' ids, one attributed Actor, cache only in edit", () => {
  for (const row of [...fixture.list.items, ...fixture.listView.items, fixture.get.object]) {
    assert.match(row.uuid, /^[0-9a-f-]{36}$/);
    assert.equal(row.origin, "remote");
    assert.equal(Array.isArray(row.attributed_to), false, "the cache keeps single attribution only");
    assert.ok(row.attributed_to.id);
    assert.equal(row.host, new URL(row.id).host);
  }
  for (const row of fixture.list.items) assert.ok(row.cache, "edit carries the cache record");
  for (const row of fixture.listView.items) assert.equal("cache" in row, false, "view does not");
  for (const row of [...fixture.list.items, ...fixture.listView.items]) assert.equal("document" in row, false);
  assert.ok(fixture.get.object.document !== undefined);
});

test("cache state follows the server's filter rule: failed, then stale by refresh time or expiry, else fresh", () => {
  const [ok, failing] = fixture.list.items;
  assert.equal(cacheState(ok.cache, NOW), "fresh");
  assert.equal(cacheState(failing.cache, NOW), "failed", "a failed refresh wins over the dates");
  assert.equal(cacheState({failure_count: 0, next_refresh_at: "2026-12-06T11:59:59Z"}, NOW), "stale");
  assert.equal(cacheState({failure_count: 0, next_refresh_at: "2026-12-06T12:00:00Z"}, NOW), "stale", "due at now is due");
  assert.equal(cacheState({failure_count: 0, next_refresh_at: null, expires_at: "2026-12-01T00:00:00Z"}, NOW), "stale",
    "without a refresh time the expiry decides");
  assert.equal(cacheState({failure_count: 0}, NOW), "fresh", "no dates: nothing is due");
  assert.equal(cacheState(undefined, NOW), null, "view has no cache record");
  assert.deepEqual(["fresh", "stale", "failed"].map(state => cacheStateLabel(state as "fresh")), ["Fresh", "Stale", "Failed"]);
});

test("the view round-trips through the URL", () => {
  const params: Record<string, string> = {search: "  reply  ", host: "Social.Example", attributedTo: "https://social.example/users/alice",
    type: "Article,Note,Wave", state: "stale", page: "1001"};
  const view = readRemoteObjectsView(key => params[key] ?? null);
  assert.deepEqual(view, {search: "reply", host: "social.example", attributedTo: "https://social.example/users/alice",
    types: ["Note", "Article"], state: "stale", page: 1001, perPage: 25});
  assert.deepEqual(remoteObjectsRequest(view).query, {search: "reply", host: "social.example",
    attributedTo: "https://social.example/users/alice", types: ["Note", "Article"], state: "stale"});
  assert.ok(sameRemoteObjectsView(view, readRemoteObjectsView(key => params[key] ?? null)));
  assert.equal(hostName("https://social.example/x"), "", "a host, not a URL");
  assert.equal(hostName("localhost:8884"), "localhost:8884");
  assert.equal(readRemoteObjectsView(key => (key === "state" ? "rotten" : null)).state, "");
  assert.deepEqual(remoteObjectsViewParams({search: " ", host: "", state: "", page: 1}), {search: null, host: null, state: null, page: null});
});
