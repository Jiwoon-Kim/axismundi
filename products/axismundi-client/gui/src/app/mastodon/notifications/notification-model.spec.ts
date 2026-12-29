import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import {
  type MastodonNotificationGroup, type MastodonNotificationPage, notificationIcon, notificationLabel, notificationLayout, storedFilter,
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
