import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { belowMinimum, catalogueNote, normalizeScopes, scopeSections, isAdminRoute, management, type MastodonCatalogue, type MastodonSummary, roleLabel, routeRows, versionLabel }
  from "./mastodon-model.ts";

const fixture: Record<"moderator" | "alice", {username: string; server: string; mastodon: MastodonSummary; mastodon_document: object}> =
  JSON.parse(readFileSync(new URL("mastodon.fixture.json", import.meta.url), "utf8"));

test("the IPC shape carries what the connection list and Access need", () => {
  const {moderator} = fixture;
  assert.equal(moderator.username, "moderator");
  assert.equal(moderator.server, "https://localhost:18891");
  assert.equal(moderator.mastodon.instance.version, "5.0.4");
  assert.equal(moderator.mastodon.instance.endpoints.pkceS256, true);
  assert.deepEqual(moderator.mastodon.me.grantedScopes, ["read"]);
  assert.ok(moderator.mastodon.me.role?.permissionNames.includes("manage_reports"));
});

test("management opens on role and scope together", () => {
  assert.equal(management(fixture.moderator.mastodon), "needs-scope");
  const granted = structuredClone(fixture.moderator.mastodon);
  granted.me.grantedScopes = ["read", "admin:read"];
  assert.equal(management(granted), "open");
  assert.equal(management(fixture.alice.mastodon), "none");
});

test("labels", () => {
  assert.equal(roleLabel(fixture.moderator.mastodon), "Moderator");
  assert.equal(roleLabel(fixture.alice.mastodon), "No role");
  assert.equal(versionLabel(fixture.alice.mastodon), "Mastodon API · 5.0.4");
  const older = structuredClone(fixture.alice.mastodon);
  older.instance.version = "4.3.2";
  assert.equal(versionLabel(older), "Mastodon API · 4.3.2 · checked against 5.0.4");
});

const catalogue: MastodonCatalogue = JSON.parse(readFileSync(new URL("mastodon-routes.fixture.json", import.meta.url), "utf8"));

test("the route catalogue marks what this app calls", () => {
  assert.equal(catalogue.version, "5.0.4");
  assert.deepEqual(routeRows(catalogue, "", "in-app").map(route => route.path),
    ["/.well-known/oauth-authorization-server", "/api/v1/accounts/:account_id/followers"]);
  assert.deepEqual(routeRows(catalogue, "admin", "not-in-app").map(route => route.path), ["/api/v1/admin/accounts"]);
  assert.equal(routeRows(catalogue, "post", "all").length, 1, "a filter matches a method too");
  assert.ok(isAdminRoute(routeRows(catalogue, "admin", "all")[0]!));
});

test("a release below the supported minimum is told apart", () => {
  const at = (version: string) => { const s = structuredClone(fixture.alice.mastodon); s.instance.version = version; return belowMinimum(s); };
  assert.equal(fixture.alice.mastodon.minimumSupported, "5.0.4");
  assert.equal(at("5.0.4"), false);
  assert.equal(at("5.1.0"), false);
  assert.equal(at("5.0.4+glitch"), false);
  assert.equal(at("5.0.3"), true);
  assert.equal(at("4.3.0"), true);
  assert.equal(at("not a version"), false);
});

test("scopes: laid out as the server's application form, asked for without repeats", () => {
  assert.equal(catalogue.scopes.length, 8);
  const requestable = catalogue.scopes.filter(scope => scope.requestable).map(scope => scope.name).sort();
  assert.deepEqual(requestable, ["admin:read", "push", "read", "write"], "what the app registers");
  const names = scopeSections(catalogue.scopes).map(section => section.map(column => column.map(scope => scope.name)));
  assert.deepEqual(names, [
    [["read"], ["read:statuses"]],
    [["profile"]],
    [["write"], ["write:statuses"]],
    [["push"]],
    [["admin:read", "admin:read:reports"]],
  ], "read and write each use two columns, with profile between them");
  assert.deepEqual(normalizeScopes(["write", "admin:read", "write"]), ["admin:read", "read", "write"]);
  assert.deepEqual(normalizeScopes([]), ["read"]);
});

test("the current user carries verify_credentials' profile, counts and posting defaults", () => {
  const me = fixture.moderator.mastodon.me;
  assert.equal(me.note, "Test #axismundi", "the bio as text");
  assert.deepEqual(me.fields, [{name: "Site", value: "example.org", verifiedAt: null}]);
  assert.equal(me.followingCount, 2);
  assert.equal(me.privacy, "public");
});

test("the catalogue says when it is only a reference", () => {
  assert.match(catalogueNote(fixture.alice.mastodon, catalogue), /the version this server reports/);
  const other = structuredClone(fixture.alice.mastodon);
  other.instance.version = "4.3.0";
  assert.match(catalogueNote(other, catalogue), /reference list\. This server reports 4\.3\.0/);
});
