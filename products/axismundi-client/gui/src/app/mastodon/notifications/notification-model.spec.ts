import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import {
  type MastodonNotificationGroup, type MastodonNotificationPage, type MastodonNotificationPolicy, type MastodonRequestPage, type MastodonUnread, notificationIcon, notificationLabel, notificationLayout, storedFilter,
} from "./notification-model.ts";

const fixture: {notifications: MastodonNotificationPage} =
  JSON.parse(readFileSync(new URL("../mastodon-timeline.fixture.json", import.meta.url), "utf8"));
const rows = fixture.notifications.items;
const kind = (k: string): MastodonNotificationGroup => rows.find(row => row.kind === k)!;
const sentence = (row: MastodonNotificationGroup, me: string | null = "1") => {
  const label = notificationLabel(row, me, "social.example");
  return (label.name ? label.name.displayName || label.name.username : "") + label.text;
};

test("groups read as Mastodon web words them", () => {
  assert.equal(fixture.notifications.next, "41");
  assert.equal(sentence(kind("favourite")), "Ana and 2 others liked your post");
  assert.equal(sentence(kind("follow")), "bo followed you");
  assert.equal(sentence(kind("admin.report")), "Reporter reported 2 posts from spammer@elsewhere.example for spam");
  assert.equal(notificationLayout(kind("favourite")), "group");
  assert.equal(notificationLayout(kind("follow")), "group");
});

test("a mention is labelled by what it is to the signed-in account", () => {
  const mention = kind("mention");
  assert.equal(notificationLayout(mention), "status");
  assert.equal(sentence(mention), "Reply");
  assert.equal(notificationIcon(mention, "1"), "reply");
  assert.equal(sentence(mention, "99"), "Mention");
  assert.equal(notificationIcon(mention, "99"), "alternate_email");
  const direct = {...mention, status: {...mention.status!, visibility: "direct"}};
  assert.equal(sentence(direct), "Private reply");
  assert.equal(sentence(direct, "99"), "Message");
});

test("one other is singular, and a type this app does not know keeps its row", () => {
  assert.equal(sentence({...kind("favourite"), count: 2}), "Ana and 1 other liked your post");
  const unknown = kind("something_new");
  assert.equal(notificationLayout(unknown), "plain");
  assert.equal(sentence(unknown), "Ana (something_new)");
});

test("a notification about a post that did not come with it draws nothing, as Mastodon web", () => {
  assert.equal(notificationLayout({...kind("mention"), status: null}), "none");
  assert.equal(notificationLayout({...kind("favourite"), status: null}), "group");
});

test("the filter stored on this device falls back to All", () => {
  assert.equal(storedFilter(null), "all");
  assert.equal(storedFilter("mentions"), "mentions");
  assert.equal(storedFilter("favourite"), "all");
});

test("rows above the read marker are unread, as Mastodon web compares ids", async () => {
  const {isUnread, unreadShown, capped} = await import("./notification-model.ts");
  const all: {unread: MastodonUnread} = fixture as never;
  assert.equal(all.unread.marker, "44");
  assert.deepEqual(rows.map(row => isUnread(row, "44")), rows.map(row => row.pageMaxId !== null && Number(row.pageMaxId) > 44));
  assert.equal(unreadShown(rows, "44"), 2);
  assert.equal(unreadShown(rows, null), rows.filter(row => row.pageMaxId !== null).length);
  assert.equal(isUnread({...rows[0]!, pageMaxId: "100"}, "99"), true);
  assert.equal(capped(99), "99");
  assert.equal(capped(100), "99+");
});

test("the policy and the filtered inbox read as Mastodon web words them", async () => {
  const {POLICY_ROWS, pendingFrom} = await import("./notification-model.ts");
  const data: {policy: MastodonNotificationPolicy; requests: MastodonRequestPage} = fixture as never;
  assert.deepEqual(POLICY_ROWS.map(row => data.policy[row.key]), ["accept", "accept", "accept", "filter", "filter", "accept"]);
  assert.equal(data.policy.pendingRequestsCount, 1);
  assert.equal(pendingFrom(data.policy.pendingRequestsCount), "From one person you may know");
  assert.equal(pendingFrom(3), "From 3 people you may know");
  const request = data.requests.items[0]!;
  assert.equal(request.id, "5");
  assert.equal(request.count, 2);
  assert.equal(request.account.id, "3");
});

test("a filtered sender's page draws as Mastodon web's ungrouped notifications", async () => {
  const {ungroupedLayout, shortNumber, followersText} = await import("./notification-model.ts");
  assert.equal(ungroupedLayout(kind("mention")), "bare");
  assert.equal(ungroupedLayout(kind("follow")), "account");
  assert.equal(ungroupedLayout(kind("favourite")), "status");
  assert.equal(ungroupedLayout(kind("admin.report")), "group");
  assert.equal(ungroupedLayout({...kind("favourite"), status: null}), "none");
  assert.deepEqual([44, 999, 5936, 12345, 1_250_000, 23_000_000].map(shortNumber), ["44", "999", "5.9K", "12K", "1.2M", "23M"]);
  assert.deepEqual(followersText(1), {counter: "1", text: " Follower"});
  assert.deepEqual(followersText(44), {counter: "44", text: " Followers"});
});

/** An answer the test settles by hand, as a slow IPC reply. */
function pending<T>() {
  let settle!: (value: T) => void;
  const promise = new Promise<T>(done => { settle = done; });
  return {promise, settle};
}

test("a read sent before a write, or overtaken by a later read, is not shown", async () => {
  const {Latest} = await import("./notification-model.ts");
  // The refresh's policy read leaves first; the save goes out and answers; the old read arrives last.
  const turn = new Latest();
  let shown = "accept";
  const read = pending<string>(), save = pending<string>();
  const readTicket = turn.take();
  void read.promise.then(value => { if (turn.holds(readTicket)) shown = value; });
  turn.take();
  void save.promise.then(value => { turn.take(); shown = value; });
  save.settle("filter");
  await save.promise;
  read.settle("accept");
  await read.promise;
  assert.equal(shown, "filter");
  // Two reads: the second answers first, the first's late answer does not replace it.
  const first = pending<string>(), second = pending<string>();
  const a = turn.take(), b = turn.take();
  void first.promise.then(value => { if (turn.holds(a)) shown = value; });
  void second.promise.then(value => { if (turn.holds(b)) shown = value; });
  second.settle("drop");
  await second.promise;
  first.settle("accept");
  await first.promise;
  assert.equal(shown, "drop");
});

test("after accepting, the list is read again only once the server says the merge is done", async () => {
  const {waitMerged} = await import("./notification-model.ts");
  const answers = [false, Promise.reject(new Error("offline")), false, true];
  let asked = 0;
  const sleeps: number[] = [];
  const merged = await waitMerged(() => Promise.resolve(answers[asked++]!), async ms => { sleeps.push(ms); }, () => false, 10, 1500);
  assert.equal(merged, true);
  assert.equal(asked, 4);
  assert.deepEqual(sleeps, [1500, 1500, 1500]);
  // Never merged in time: false after the tries, so nothing is read again on a guess.
  let tries = 0;
  assert.equal(await waitMerged(async () => { tries++; return false; }, async () => {}, () => false, 3, 0), false);
  assert.equal(tries, 3);
  // Another connection (or a newer wait) while an ask is out: its true answer is not acted on.
  let gone = false;
  const slow = pending<boolean>();
  const waiting = waitMerged(() => slow.promise, async () => {}, () => gone, 5, 0);
  gone = true;
  slow.settle(true);
  assert.equal(await waiting, false);
});
