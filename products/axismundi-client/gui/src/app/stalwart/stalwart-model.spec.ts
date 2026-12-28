import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { areas, bytes, offered, type Overview, type Page, range, type RoleRow, type Rows, rolesLabel } from "./stalwart-model.ts";

const fixture: {admin: Overview; alice: Overview; rolePage: Page} =
  JSON.parse(readFileSync(new URL("stalwart.fixture.json", import.meta.url), "utf8"));

test("the admin gets both areas, a plain user only their own settings", () => {
  assert.deepEqual(areas(fixture.admin), ["account", "management"]);
  assert.deepEqual(areas(fixture.alice), ["account"]);
  assert.equal(offered(fixture.alice, "accounts"), false);
  assert.equal(fixture.alice.settings.kind, "allowed");
});

test("the Rust fixture exposes the fields the screens read", () => {
  const accounts = fixture.admin.accounts;
  assert.equal(accounts.kind, "allowed");
  if (accounts.kind !== "allowed") return;
  const [alice, team] = accounts.items;
  assert.equal(alice.emailAddress, "alice@example.org");
  assert.deepEqual(alice.aliases, ["alice.work"]);
  assert.equal(rolesLabel(fixture.admin, alice), "User, c");
  assert.deepEqual(team.permissions, {mode: "Merge", enabled: ["emailSend"], disabled: ["emailReceive"]});
  assert.equal(team.quotas["maxDiskQuota"], 1073741824);
  assert.ok(!("credentials" in alice));
  const roles = fixture.admin.roles;
  assert.ok(roles.kind === "allowed" && roles.more && roles.total === 4);
  const page = fixture.rolePage;
  assert.ok(page.kind === "allowed" && page.position === 1);
  assert.equal((page as unknown as Rows<RoleRow>).items[0].roleIds[0], "b");
});

test("a page says where it sits, and a cut list never reads as the whole", () => {
  const rows = (position: number, n: number, total: number | null, more: boolean): Rows<unknown> =>
    ({items: Array(n).fill(0), position, total, more});
  assert.equal(range(rows(0, 100, 342, true)), "1–100 of 342");
  assert.equal(range(rows(100, 100, null, true)), "101–200, more may follow");
  assert.equal(range(rows(200, 3, null, false)), "201–203");
  assert.equal(range(rows(0, 0, 0, false)), "");
});

test("sizes read in binary units", () => {
  assert.equal(bytes(861), "861 B");
  assert.equal(bytes(28208703), "26.9 MB");
  assert.equal(bytes(null), "—");
});
