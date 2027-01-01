import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { accountLabel, evidence, instanceLabel, type MisskeySummary, policyRows, routeGroups, versionNote } from "./misskey-model.ts";

const fixture: Record<"admin" | "alice", {username: string; server: string; misskey: MisskeySummary; misskey_document: object; mastodon: null}> =
  JSON.parse(readFileSync(new URL("misskey.fixture.json", import.meta.url), "utf8"));

test("the IPC shape carries the instance, the account and its token's permissions", () => {
  const {alice, admin} = fixture;
  assert.equal(alice.username, "alice");
  assert.equal(alice.misskey.me.handle, "@alice@localhost:18892");
  assert.equal(alice.server, "https://localhost:18892");
  assert.equal(alice.mastodon, null);
  assert.equal(alice.misskey.instance.version, "2026.12.1");
  assert.deepEqual(alice.misskey.me.permissions, ["read:account"]);
  assert.equal(instanceLabel(alice.misskey.instance), "localhost:18892 · Misskey 2026.12.1");
  assert.equal(versionNote(alice.misskey), "Checked against Misskey 2026.12.1");
  // Measured on 2026.12.1: with no role assigned, the administrator's policies are alice's.
  assert.deepEqual(admin.misskey.me.policies, alice.misskey.me.policies);
});

test("account flags and roles are separate facts", () => {
  assert.equal(accountLabel(fixture.admin.misskey.me), "Administrator (no role)");
  assert.equal(accountLabel(fixture.alice.misskey.me), "User (no role)");
  const roled = structuredClone(fixture.alice.misskey.me);
  roled.roles = [{id: "r", name: "Supporter", color: null, isAdministrator: false, isModerator: false}];
  assert.equal(accountLabel(roled), "User · roles Supporter");
});

test("routes group by first segment and filter by name or use", () => {
  const routes = [{name: "admin/roles/list", used: false}, {name: "i", used: true}, {name: "i/revoke-token", used: true},
    {name: "meta", used: true}, {name: "notes/timeline", used: false}];
  assert.deepEqual(routeGroups(routes, "", "all").map(group => [group.group, group.routes.length]), [["admin", 1], ["i", 2], ["meta", 1], ["notes", 1]]);
  assert.deepEqual(routeGroups(routes, "", "used").map(group => group.group), ["i", "meta"]);
  assert.deepEqual(routeGroups(routes, "ROLE", "all").flatMap(group => group.routes.map(route => route.name)), ["admin/roles/list"]);
});

test("policies read as rows", () => {
  assert.deepEqual(policyRows({a: true, b: 20, c: ["x"]}), [{key: "a", value: "true"}, {key: "b", value: "20"}, {key: "c", value: "[\"x\"]"}]);
  assert.deepEqual(policyRows(null), []);
});

test("only endpoints this app saw answer are confirmed", () => {
  assert.equal(evidence("i"), "Answered with this token");
  assert.equal(evidence("endpoints"), "Answered without a token");
  assert.equal(evidence("i/revoke-token"), "Unconfirmed");
  assert.equal(evidence("admin/roles/list"), "Unconfirmed");
});
