import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { type CommentPage, type StatusTotal, type WpComment, buildThread, guestIpMark, commentAuthor, commentsRequest, commentsViewParams,
  filterChips, parentPost, readCommentsView, registeredAuthor, sameCommentsView, statusLabel } from "./comments-model.ts";

// The IPC contract: Rust serializes real core answers and compares them with this file (BRIEF-WP-REST-USERS-COMMENTS.md).
const fixture: {list: CommentPage; get: WpComment; statusTotals: StatusTotal[]} =
  JSON.parse(readFileSync(new URL("comments.fixture.json", import.meta.url), "utf8"));

test("the Rust fixture reads as the GUI types it", () => {
  assert.deepEqual(fixture.list.items.map(comment => [comment.id, comment.parent, comment.author]), [[11, 0, 1], [12, 11, 0], [14, 13, 0]]);
  assert.equal(fixture.get.status, "approved");
});

test("a card names its author, links only registered ones, and names the post it answers", () => {
  const [registered, guest, nameless] = fixture.list.items;
  assert.equal(commentAuthor(registered), "Admin");
  assert.equal(registeredAuthor(registered), 1);
  assert.equal(registeredAuthor(guest), null, "a guest has no Users link");
  assert.equal(commentAuthor(nameless), "Anonymous");
  assert.deepEqual(parentPost(registered), {id: 42, type: "post", title: "Hello world!"});
  assert.deepEqual(parentPost({id: 1, post: 7, _embedded: {up: [{code: "rest_forbidden"}]}}), {id: 7, type: null, title: null});
  assert.deepEqual(parentPost({id: 1, post: 7}), {id: 7, type: null, title: null});
});

test("a guest is marked with the first two parts of the address, a registered author never", () => {
  assert.equal(guestIpMark({author: 0, author_ip: "118.235.12.34"}), "118.235");
  assert.equal(guestIpMark({author: 0, author_ip: "2001:db8::1"}), "2001:db8");
  assert.equal(guestIpMark({author: 3, author_ip: "118.235.12.34"}), null);
  assert.equal(guestIpMark({author: 0}), null, "view context sends no address");
  assert.equal(guestIpMark({author: 0, author_ip: "not an ip"}), null);
});

test("only what is not plainly approved gets a status chip", () => {
  assert.equal(statusLabel("approved"), null);
  assert.equal(statusLabel("hold"), "Pending");
  assert.equal(statusLabel("spam"), "Spam");
});

test("the filter chips follow wp-admin's order; an unknown count has no number", () => {
  assert.deepEqual(filterChips(fixture.statusTotals, null).map(chip => `${chip.label} ${chip.total}`),
    ["All 3", "Mine null", "Pending 1", "Approved 2", "Spam 0", "Trash 0"]);
  assert.equal(filterChips(fixture.statusTotals, 0)[1].total, 0);
});

test("the view round-trips through the URL and becomes the request", () => {
  const view = readCommentsView(key => ({status: "hold", search: " spam ", page: "2"} as Record<string, string>)[key] ?? null);
  assert.deepEqual(view, {filter: "hold", search: "spam", page: 2, perPage: 25});
  assert.deepEqual(commentsRequest(view, null), {page: 2, perPage: 25, query: {status: "hold", search: "spam"}});
  assert.deepEqual(commentsRequest({...view, filter: "", search: ""}, 1)?.query, {}, "the default is WordPress's (approved)");
  assert.deepEqual(commentsRequest({...view, filter: "mine", search: ""}, 1)?.query, {status: "all", author: [1]});
  assert.equal(commentsRequest({...view, filter: "mine"}, null), null, "Mine waits for users/me");
  assert.equal(readCommentsView(key => key === "status" ? "approved" : null).filter, "", "only request words");
  assert.deepEqual(commentsViewParams({filter: "", search: "", page: 1}), {status: null, search: null, page: null});
  assert.ok(!sameCommentsView(view, {...view, filter: "all"}));
});

test("the thread nests replies under their parent and keeps orphans at the top", () => {
  const thread = buildThread(fixture.list.items);
  assert.deepEqual(thread.map(entry => [entry.comment.id, entry.depth, entry.orphan]), [[11, 0, false], [12, 1, false], [14, 0, true]]);
});

test("a deep thread stops indenting and names whom it answers; a cycle hides nothing", () => {
  const chain: WpComment[] = [1, 2, 3, 4, 5].map(id => ({id, parent: id - 1, author_name: `A${id}`}));
  const thread = buildThread(chain, 3);
  assert.deepEqual(thread.map(entry => [entry.comment.id, entry.depth, entry.replyTo]),
    [[1, 0, null], [2, 1, null], [3, 2, null], [4, 3, null], [5, 3, "A4"]]);
  const loop = buildThread([{id: 1, parent: 2}, {id: 2, parent: 1}, {id: 3, parent: 0}]);
  assert.deepEqual(loop.map(entry => entry.comment.id).sort(), [1, 2, 3]);
});
