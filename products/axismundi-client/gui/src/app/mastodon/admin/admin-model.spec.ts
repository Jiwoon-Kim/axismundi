import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import { type AdminAccount, type AdminError, type AdminReport, type Page, accountState, areas, categoryLabel, errorText, handle }
  from "./admin-model.ts";
import type { MastodonSummary } from "../mastodon-model.ts";

const fixture: {accounts: Page<AdminAccount>; report: AdminReport; forbidden: AdminError} =
  JSON.parse(readFileSync(new URL("../mastodon-admin.fixture.json", import.meta.url), "utf8"));
const summaries: Record<"moderator" | "alice", {mastodon: MastodonSummary}> =
  JSON.parse(readFileSync(new URL("../mastodon.fixture.json", import.meta.url), "utf8"));

test("the IPC shapes carry what the lists and readers show", () => {
  const [alice] = fixture.accounts.items;
  assert.equal(fixture.accounts.next, "117864380422270054");
  assert.equal(alice!.account.acct, "alice");
  assert.equal(alice!.role, null, "the everyone role has no name");
  assert.equal(handle(alice!), "@alice");
  assert.equal(accountState(alice!), "Active");
  const {report} = fixture;
  assert.equal(report.reporter.acct, "alice");
  assert.equal(report.target.acct, "moderator");
  assert.equal(report.statuses[0]!.text, "Axismundi admin test post");
  assert.equal(categoryLabel(report.category), "Other");
});

test("a 403 closes its own area, and says so", () => {
  assert.equal(fixture.forbidden.status, 403);
  assert.equal(errorText(fixture.forbidden, "reports"), "The server refused reports: this sign-in's scopes or the account's role do not allow it.");
  assert.equal(errorText({status: 500, message: "Mastodon: HTTP 500."}, "reports"), "Mastodon: HTTP 500.");
});

test("areas follow the role, and the scope is told apart", () => {
  const moderator = areas(summaries.moderator.mastodon);
  assert.deepEqual(moderator.offered, ["reports", "accounts"]);
  assert.deepEqual(moderator.open, [], "read alone opens nothing");
  const granted = (scopes: string[]) => {
    const summary = structuredClone(summaries.moderator.mastodon);
    summary.me.grantedScopes = scopes;
    return areas(summary).open;
  };
  assert.deepEqual(granted(["read", "admin:read"]), ["reports", "accounts"]);
  assert.deepEqual(granted(["read", "admin:read:reports"]), ["reports"], "a finer scope opens its own area");
  assert.deepEqual(areas(summaries.alice.mastodon).offered, []);
});

test("states, most restrictive first", () => {
  const base = fixture.accounts.items[0]!;
  assert.equal(accountState({...base, suspended: true, silenced: true}), "Suspended");
  assert.equal(accountState({...base, silenced: true}), "Limited");
  assert.equal(accountState({...base, approved: false}), "Pending");
  assert.equal(handle({...base, domain: "remote.example"}), "@alice@remote.example");
});
