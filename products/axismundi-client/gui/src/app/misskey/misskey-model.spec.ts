import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { accessList, accessSections, type MisskeyWriteFailure, writeFailure, accountLabel, groupState, withGroup, documentedLabel, evidence, instanceLabel, type MisskeyApiDocument, type MisskeySummary, permissionView, policyRows, routeGroups, tokenRule, versionNote } from "./misskey-model.ts";

const api: MisskeyApiDocument = JSON.parse(readFileSync(new URL("misskey-api.fixture.json", import.meta.url), "utf8"));

const fixture: Record<"admin" | "alice", {username: string; server: string; misskey: MisskeySummary; misskey_document: object; mastodon: null}> =
  JSON.parse(readFileSync(new URL("misskey.fixture.json", import.meta.url), "utf8"));

test("the IPC shape carries the instance, the account and its token's permissions", () => {
  const {alice, admin} = fixture;
  assert.equal(alice.username, "alice");
  assert.equal(alice.misskey.me.handle, "@alice@localhost:18892");
  assert.equal(alice.server, "https://localhost:18892");
  assert.equal(alice.mastodon, null);
  assert.equal(alice.misskey.instance.version, "2026.12.1");
  // alice's connection was changed in Access to two permissions; the administrator's has the defaults.
  assert.deepEqual(alice.misskey.me.permissions, ["read:account", "write:reactions"]);
  assert.equal(admin.misskey.me.permissions.length, 39);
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

test("endpoints group by the permission each documents, internal and unpermissioned apart", () => {
  const view = permissionView(api, ["read:account", "write:reactions"]);
  assert.deepEqual(view.general.map(row => [row.name, row.asked, row.endpoints.map(e => e.name)]),
    [["read:account", true, ["clips/show", "i"]], ["write:notes", false, ["notes/create"]]]);
  assert.deepEqual(view.admin.map(row => row.name), ["read:admin:roles"]);
  assert.deepEqual(view.askedUnused, ["write:reactions"], "asked, but no endpoint in this document requires it");
  assert.deepEqual(view.loginNoPermission.map(e => e.name), ["export-custom-emojis"]);
  assert.deepEqual(view.open.map(e => e.name), ["charts/notes", "notes/show"]);
  assert.deepEqual(view.internal.map(e => e.name), ["auth/accept"]);
});

test("the app-token rule keeps documented facts apart from what was seen", () => {
  const find = (name: string) => api.endpoints.find(e => e.name === name)!;
  const token = ["read:account"], v = "2026.12.1";
  assert.equal(tokenRule(find("i"), token, v), "Scope check passes");
  assert.equal(tokenRule(find("notes/create"), token, v), "Scope check fails: needs write:notes");
  assert.equal(tokenRule(find("clips/show"), [], v), "Scope check fails: needs read:account", "a permission is checked even without login");
  assert.equal(tokenRule(find("export-custom-emojis"), token, v), "Refused to app tokens (login, no permission)");
  assert.equal(tokenRule(find("notes/show"), token, v), "No scope check");
  assert.equal(tokenRule(find("auth/accept"), token, v), "Refused to app tokens (internal)");
  // Read from 2026.12.1's source: not asserted for another release or a fork.
  assert.equal(tokenRule(find("i"), token, "2027.1.0"), "Unconfirmed on this version");
  assert.equal(tokenRule(find("auth/accept"), token, "2026.12.1-fork.3"), "Unconfirmed on this version");
  assert.equal(documentedLabel(find("notes/show")), "No permission · No login");
  assert.equal(documentedLabel(find("auth/accept")), "No permission · Login · Internal");
  assert.equal(documentedLabel(undefined), "Not in /api.json");
});

test("Change access asks for exactly the picks, with read:account, in the catalogue's order", () => {
  const catalogue = {required: "read:account", general: ["read:account", "read:drive", "write:notes"], admin: ["read:admin:drive", "write:admin:drive"]};
  assert.deepEqual(accessList(catalogue, ["read:admin:drive", "write:notes", "write:unknown"]), ["read:account", "write:notes", "read:admin:drive"]);
  const asking = accessList(catalogue, ["read:drive"]);
  assert.equal(groupState(catalogue.general, asking), "some");
  assert.equal(groupState(catalogue.admin, asking), "none");
  assert.deepEqual(withGroup(catalogue, asking, catalogue.general, true), catalogue.general);
  assert.deepEqual(withGroup(catalogue, catalogue.general, catalogue.general, false), ["read:account"], "clearing keeps what the connection needs");
  assert.equal(groupState(catalogue.admin, withGroup(catalogue, asking, catalogue.admin, true)), "all");
});

test("Change access shows General and Administration as Read beside Write, every name in one column", () => {
  const catalogue = {required: "read:account", general: ["read:account", "read:drive", "write:notes"], admin: ["read:admin:drive", "write:admin:drive", "read:admin:meta"]};
  const sections = accessSections(catalogue);
  assert.deepEqual(sections.map(s => [s.title, s.columns.map(c => [c.title, c.list])]), [
    ["General", [["Read", ["read:account", "read:drive"]], ["Write", ["write:notes"]]]],
    ["Administration", [["Read", ["read:admin:drive", "read:admin:meta"]], ["Write", ["write:admin:drive"]]]],
  ]);
  // Clearing the Write column leaves the reads; selecting Read on Administration adds only its reads.
  const general = sections[0]!, admin = sections[1]!;
  const reads = withGroup(catalogue, catalogue.general, general.columns[1]!.list, false);
  assert.deepEqual(reads, ["read:account", "read:drive"]);
  assert.deepEqual(withGroup(catalogue, reads, admin.columns[0]!.list, true), ["read:account", "read:drive", "read:admin:drive", "read:admin:meta"]);
  assert.equal(groupState(general.list, reads), "some");
});

test("A write failure offers Access only when the token lacks the permission, not for roles, suspension or limits", () => {
  const failures: MisskeyWriteFailure[] = JSON.parse(readFileSync(new URL("misskey-write-failures.fixture.json", import.meta.url), "utf8"));
  assert.deepEqual(failures.map(f => [f.kind, writeFailure(f).access]),
    [["token", true], ["token", true], ["role", false], ["suspended", false], ["rateLimited", false], ["failed", false]]);
  assert.equal(writeFailure(failures[1]).message, "The current token does not have write:reactions.");
  assert.deepEqual(writeFailure("The request did not complete"), {message: "The request did not complete", access: false});
});
