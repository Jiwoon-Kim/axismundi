import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import {
  type MastodonAccountPage, type MastodonListedAccount, type MastodonRelationship, accountsTotal, lastActive, listBlock,
  listedFromProfile, meBelongs, remoteDomain, withMeFirst,
} from "./account-list-model.ts";
import type { MastodonProfile } from "../timeline/timeline-model.ts";

const fixture: {follows: MastodonAccountPage; relationships: MastodonRelationship[]; profile: MastodonProfile} =
  JSON.parse(readFileSync(new URL("../mastodon-timeline.fixture.json", import.meta.url), "utf8"));

test("a list page and relationships come in the shape the rows read", () => {
  const row = fixture.follows.items[0]!;
  assert.equal(typeof row.account.followersCount, "number");
  assert.equal(typeof row.statusesCount, "number");
  assert.ok(row.verified === null || row.verified.includes("<a"));
  assert.equal(fixture.follows.next, "9");
  const rel = fixture.relationships[0]!;
  assert.deepEqual(Object.keys(rel).sort(), ["blockedBy", "blocking", "followedBy", "following", "id", "muting", "requested"]);
  assert.equal(typeof row.account.locked, "boolean");
  assert.equal(typeof fixture.profile.hideCollections, "boolean");
  assert.equal(typeof fixture.profile.limited, "boolean");
});

test("the total and the remote domain read as Mastodon web's", () => {
  assert.equal(accountsTotal(1), "1 account");
  assert.equal(accountsTotal(44), "44 accounts");
  assert.equal(remoteDomain("bob"), null);
  assert.equal(remoteDomain("bob@example.org"), "example.org");
});

test("the signed-in account is taken out of the list and put first where it belongs", () => {
  const row = (id: string) => ({...fixture.follows.items[0]!, account: {...fixture.follows.items[0]!.account, id}}) as MastodonListedAccount;
  const me = row("1");
  assert.deepEqual(withMeFirst([row("2"), me, row("3")], "1", me).map(r => r.account.id), ["1", "2", "3"]);
  // The relationship (or one's own profile) could not be read: the server's row for the signed-in account stays.
  assert.deepEqual(withMeFirst([row("2"), me], "1", null).map(r => r.account.id), ["2", "1"]);
  const rel = (following: boolean, followedBy: boolean) =>
    ({id: "9", following, requested: false, followedBy, blockedBy: false, blocking: false, muting: false});
  assert.equal(meBelongs("followers", rel(true, false)), true);
  assert.equal(meBelongs("followers", rel(false, true)), false);
  assert.equal(meBelongs("following", rel(false, true)), true);
  assert.equal(meBelongs("following", null), false);
  const mine = listedFromProfile(fixture.profile);
  assert.equal(mine.account.id, fixture.profile.id);
  assert.equal(mine.statusesCount, fixture.profile.statusesCount);
});

test("what keeps a list from showing, in Mastodon web's order", () => {
  const p = (extra: Partial<MastodonProfile>) => ({...fixture.profile, id: "9", suspended: false, limited: false, ...extra});
  const rel = (extra: Partial<MastodonRelationship>) =>
    ({id: "9", following: false, requested: false, followedBy: false, blockedBy: false, blocking: false, muting: false, ...extra});
  assert.equal(listBlock(p({suspended: true, limited: true}), rel({blockedBy: true}), "1", false), "suspended");
  assert.equal(listBlock(p({limited: true}), rel({blockedBy: true}), "1", false), "hidden");
  assert.equal(listBlock(p({limited: true}), rel({following: true}), "1", false), null);
  assert.equal(listBlock(p({limited: true}), rel({requested: true}), "1", false), null);
  assert.equal(listBlock(p({limited: true}), null, "9", false), null, "one's own profile");
  assert.equal(listBlock(p({limited: true}), null, "1", true), null, "shown anyway");
  assert.equal(listBlock(p({}), rel({blockedBy: true}), "1", false), "blocked");
  assert.equal(listBlock(p({}), null, "1", false), null);
});

test("last active reads a date as Mastodon web's long relative time", () => {
  const now = Date.parse("2026-12-30T09:00:00Z");
  assert.equal(lastActive(null, now), "-");
  assert.equal(lastActive("2026-12-30", now), "today");
  assert.equal(lastActive("2026-12-29", now), "1 day ago");
  assert.equal(lastActive("2026-12-23", now), "7 days ago");
  assert.match(lastActive("2026-12-20", now), /^Dec 2\d$/);
  assert.match(lastActive("2025-03-04", now), /2025/);
  assert.equal(lastActive("2027-01-05", now), "today", "a future date reads as now");
});

test("the follow button reads the relationship as Mastodon web's useFollowButton", async () => {
  const {followButton, followConfirm} = await import("./account-list-model.ts");
  const open = {id: "9", acct: "bob", locked: false, suspended: false, moved: false};
  const locked = {...open, locked: true};
  const rel = (extra: Partial<MastodonRelationship>): MastodonRelationship =>
    ({id: "9", following: false, requested: false, followedBy: false, blockedBy: false, blocking: false, muting: false, ...extra});
  const read = (account: typeof open, r: MastodonRelationship | null, short = false, withUnmute = true) => {
    const s = followButton(account, r, short, withUnmute);
    return [s.label, s.action, s.disabled, s.secondary, s.hidden].join("|");
  };
  assert.equal(followButton(open, null, false, true).reading, true);
  assert.equal(read(open, null), "Follow||true|false|false");
  assert.equal(read(open, rel({})), "Follow|follow|false|false|false");
  assert.equal(read(locked, rel({})), "Request to follow|follow|false|false|false");
  assert.equal(read(locked, rel({}), true), "Request|follow|false|false|false");
  assert.equal(read(open, rel({followedBy: true})), "Follow back|follow|false|false|false");
  assert.equal(read(locked, rel({followedBy: true})), "Request to follow|follow|false|false|false", "a locked account is asked");
  assert.equal(read(open, rel({following: true, followedBy: true})), "Unfollow|unfollow|false|true|false");
  assert.equal(read(locked, rel({requested: true})), "Cancel request|withdraw|false|true|false");
  assert.equal(read(locked, rel({requested: true}), true), "Cancel|withdraw|false|true|false");
  assert.equal(read(open, rel({blockedBy: true})), "Follow|follow|true|false|false");
  assert.equal(read({...open, suspended: true}, rel({})), "Follow|follow|true|false|false");
  assert.equal(read({...open, moved: true}, rel({})), "Follow|follow|true|false|true", "moved and not followed: hidden");
  assert.equal(read({...open, moved: true}, rel({following: true})), "Unfollow|unfollow|false|true|false");
  // Not this app's yet: shown, disabled.
  assert.equal(read(open, rel({blocking: true})), "Unblock||true|true|false");
  assert.equal(read(open, rel({muting: true})), "Unmute||true|false|false");
  assert.equal(read(open, rel({muting: true, following: true}), false, false), "Unfollow|unfollow|false|true|false", "the header skips unmute");
  assert.deepEqual(followConfirm("unfollow", "bob@x.org"), {title: "Unfollow @bob@x.org?", message: "", button: "Unfollow"});
  assert.equal(followConfirm("withdraw", "bob").title, "Withdraw request to follow @bob?");
});

test("only the server's following moving changes the counts", async () => {
  const {followCountChange} = await import("./account-list-model.ts");
  const rel = (extra: Partial<MastodonRelationship>): MastodonRelationship =>
    ({id: "9", following: false, requested: false, followedBy: false, blockedBy: false, blocking: false, muting: false, ...extra});
  assert.equal(followCountChange(rel({}), rel({following: true})), 1);
  assert.equal(followCountChange(rel({following: true}), rel({})), -1);
  assert.equal(followCountChange(rel({}), rel({requested: true})), 0, "a request is not a follower yet");
  assert.equal(followCountChange(rel({requested: true}), rel({})), 0, "nor is withdrawing it");
  assert.equal(followCountChange(rel({following: true}), rel({following: true})), 0);
  assert.equal(followCountChange(null, rel({following: true})), 0, "no known state before: nothing to move from");
});
