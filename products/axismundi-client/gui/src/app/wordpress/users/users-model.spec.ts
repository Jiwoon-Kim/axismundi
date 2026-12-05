import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { type UserPage, type WpUser, readUsersView, sameUsersView, userName, userRoles, usersRequest, usersScopeNote, usersViewParams }
  from "./users-model.ts";

// The IPC contract: Rust serializes real core answers and compares them with this file (BRIEF-WP-REST-USERS-COMMENTS.md).
const fixture: {viewList: UserPage; editList: UserPage; get: WpUser} =
  JSON.parse(readFileSync(new URL("users.fixture.json", import.meta.url), "utf8"));

test("the Rust fixture reads as the GUI types it", () => {
  assert.equal(fixture.viewList.context, "view");
  assert.equal(fixture.editList.context, "edit");
  assert.deepEqual(fixture.editList.items[0].roles, ["administrator"]);
  assert.equal(fixture.viewList.items[0].roles, undefined);
  assert.equal(fixture.get.description, "Runs the site.");
});

test("the scope note says what WordPress left out, from the context Rust read with", () => {
  assert.match(usersScopeNote(fixture.viewList) ?? "", /published posts/);
  assert.equal(usersScopeNote(fixture.editList), null);
  assert.equal(usersScopeNote(null), null);
});

test("a user is named by name, then slug, then id", () => {
  assert.equal(userName(fixture.editList.items[0]), "Admin");
  assert.equal(userName(fixture.editList.items[1]), "subscriber-9");
  assert.equal(userName({id: 4}), "User #4");
});

test("roles are shown only when the page carried them", () => {
  assert.equal(userRoles(fixture.viewList.items[0]), null);
  assert.equal(userRoles(fixture.editList.items[0]), "Administrator");
  assert.equal(userRoles(fixture.editList.items[1]), "No role");
  assert.equal(userRoles({roles: ["shop_manager"]}), "Shop manager");
});

test("the view round-trips through the URL and becomes the request", () => {
  const view = readUsersView(key => ({search: "  ann ", page: "3"} as Record<string, string>)[key] ?? null);
  assert.deepEqual(view, {search: "ann", page: 3, perPage: 25});
  assert.deepEqual(usersRequest(view), {page: 3, perPage: 25, query: {search: "ann"}});
  assert.deepEqual(usersRequest({...view, search: ""}).query, {});
  assert.deepEqual(readUsersView(key => key === "page" ? "0" : null).page, 1);
  assert.deepEqual(usersViewParams({search: " ", page: 1}), {search: null, page: null});
  assert.ok(sameUsersView(view, {...view}));
  assert.ok(!sameUsersView(view, {...view, page: 2}));
});
