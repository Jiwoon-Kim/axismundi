import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { management, type MastodonSummary, roleLabel, versionLabel } from "./mastodon-model.ts";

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
