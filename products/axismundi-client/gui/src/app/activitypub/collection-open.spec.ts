import assert from "node:assert/strict";
import { test } from "node:test";
import type { ItemView, MemberView } from "./actor-list.ts";
import { defaultViewMode, isCollectionRole, rowKind, viewRows } from "./collection-open.ts";

const view = (fields: Partial<ItemView>): ItemView => ({
  id: null, types: [], name: null, nameLang: null, nameMap: null, summary: null, summaryLang: null, summaryMap: null,
  preferredUsername: null, content: null, contentLang: null, contentMediaType: null, published: null, mediaRefs: [],
  url: null, actor: null, object: null, attributedTo: null, inReplyTo: null, updated: null, to: [], cc: [], audience: [],
  tags: [], ...fields,
});
const activity = (id: string, type: string, object: ItemView["object"] = null): MemberView =>
  ({form: "embedded", partial: false, view: view({id, types: [type], actor: ["https://a.test/actor"], object})});

test("the entry property decides rows; a bare IRI stays generic", () => {
  assert.equal(rowKind("followers"), "actors");
  assert.equal(rowKind("liked"), "objects");
  assert.equal(rowKind("replies"), "objects");
  assert.equal(rowKind("likes"), "activity-actors");
  assert.equal(rowKind("outbox"), "activities");
  assert.equal(rowKind(null), "generic");
  assert.equal(isCollectionRole("outbox"), true);
  assert.equal(isCollectionRole("endpoints"), false);
});

test("an Outbox starts as a feed on a profile and as Activities in the acting Actor's own space", () => {
  assert.equal(defaultViewMode({role: "outbox", entryPoint: "profile"}), "feed");
  assert.equal(defaultViewMode({role: "outbox", entryPoint: "own"}), "activity");
  assert.equal(defaultViewMode({role: "inbox", entryPoint: "own"}), "activity");
  assert.equal(defaultViewMode({role: "followers", entryPoint: "own"}), null);
  assert.equal(defaultViewMode({role: null, entryPoint: "document"}), null);
});

test("the feed keeps posts and members it cannot classify, in server order; the Activity view keeps all", () => {
  const members: MemberView[] = [
    activity("https://a.test/1", "Like", {form: "reference", id: "https://b.test/note"}),
    activity("https://a.test/2", "Create", {form: "embedded", identified: true,
      view: view({id: "https://a.test/note", types: ["Note"], content: "<p>hello <b>world</b></p>"})}),
    {form: "reference", id: "https://a.test/3"},
    activity("https://a.test/4", "Announce", {form: "reference", id: "https://c.test/note"}),
    activity("https://a.test/5", "Follow", {form: "reference", id: "https://d.test/actor"}),
  ];
  assert.deepEqual(viewRows(members, "activity").map(row => row.id),
    ["https://a.test/1", "https://a.test/2", "https://a.test/3", "https://a.test/4", "https://a.test/5"]);
  const feed = viewRows(members, "feed");
  assert.deepEqual(feed.map(row => [row.id, row.type, row.unread]),
    [["https://a.test/2", "Create", false], ["https://a.test/3", null, true], ["https://a.test/4", "Announce", false]]);
  assert.deepEqual(feed[0].object, {id: "https://a.test/note", label: "hello world", type: "Note"});
});
