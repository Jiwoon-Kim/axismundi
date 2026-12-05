import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { type RoleTotal, type UserPage, type WpUser, avatarFor, capabilityLists, localeName, readUsersView, roleCandidates,
  roleChips, rowsCarryRoles, sameUsersView, userLogin, userName, userRoles, usersRequest, usersViewParams } from "./users-model.ts";

// The IPC contract: Rust serializes real core answers and compares them with this file (BRIEF-WP-REST-USERS-COMMENTS.md).
const fixture: {list: UserPage; get: WpUser; listEdit: UserPage; getEdit: WpUser; roleTotals: RoleTotal[]} =
  JSON.parse(readFileSync(new URL("users.fixture.json", import.meta.url), "utf8"));

test("the Rust fixture reads as the GUI types it", () => {
  assert.deepEqual(fixture.list.items.map(user => user.id), [1, 9]);
  assert.equal(fixture.list.items[0].roles, undefined);
  assert.equal(fixture.get.description, "Runs the site.");
  assert.deepEqual(fixture.listEdit.items.map(user => user.roles), [["administrator"], [], ["shop_manager", "author"]]);
  assert.equal(fixture.getEdit.locale, "ko_KR");
});

test("a user is named by name, then slug, then id; the login only when it says something more", () => {
  assert.equal(userName(fixture.list.items[0]), "Admin");
  assert.equal(userName(fixture.list.items[1]), "subscriber-9");
  assert.equal(userName({id: 4}), "User #4");
  assert.equal(userLogin(fixture.listEdit.items[0]), "admin");
  assert.equal(userLogin(fixture.listEdit.items[1]), null, "the name already is the login");
  assert.equal(userLogin({id: 2, name: "admin", slug: "admin"}), null);
});

test("roles are shown only when the answer carried them, and only then is there a filter", () => {
  assert.equal(userRoles(fixture.list.items[0]), null);
  assert.equal(userRoles({roles: ["administrator"]}), "Administrator");
  assert.equal(userRoles({roles: []}), "No role");
  assert.equal(userRoles({roles: ["shop_manager"]}), "Shop manager");
  assert.ok(!rowsCarryRoles(fixture.list));
  assert.ok(rowsCarryRoles(fixture.listEdit));
});

test("the filter counts WordPress's roles and the ones seen, and offers those with users", () => {
  const seen = fixture.listEdit.items.flatMap(user => user.roles ?? []);
  assert.deepEqual(roleCandidates(seen), ["administrator", "editor", "author", "contributor", "subscriber", "shop_manager"]);
  assert.equal(roleCandidates(Array.from({length: 30}, (_, i) => `r${i}`)).length, 20);
  assert.deepEqual(roleCandidates(["bad,role", ""]).length, 5);
  assert.deepEqual(roleChips(fixture.roleTotals).map(chip => `${chip.label} ${chip.total}`),
    ["Administrator 3", "Author 2", "Shop manager 1"]);
  assert.equal(roleChips(fixture.roleTotals, "editor").find(chip => chip.role === "editor")?.total, 0, "a counted 0 stays");
  assert.deepEqual(roleChips(null, "administrator"), [{role: "administrator", label: "Administrator", total: null}],
    "an uncounted role is named, not given 0");
  assert.deepEqual(roleChips(null), []);
});

test("the view round-trips through the URL and becomes the request, role filter included", () => {
  const view = readUsersView(key => ({search: "  ann ", page: "3", role: "editor"} as Record<string, string>)[key] ?? null);
  assert.deepEqual(view, {search: "ann", role: "editor", page: 3, perPage: 25});
  assert.deepEqual(usersRequest(view), {page: 3, perPage: 25, query: {search: "ann", roles: ["editor"]}, fresh: false});
  assert.deepEqual(usersRequest({...view, search: "", role: ""}, true).query, {});
  assert.equal(usersRequest(view, true).fresh, true);
  assert.equal(readUsersView(key => key === "role" ? "a,b" : null).role, "");
  assert.deepEqual(readUsersView(key => key === "page" ? "0" : null).page, 1);
  assert.deepEqual(usersViewParams({search: " ", role: "", page: 1}), {search: null, role: null, page: null});
  assert.ok(sameUsersView(view, {...view}));
  assert.ok(!sameUsersView(view, {...view, role: ""}));
});

test("an avatar is one picture at several sizes: the smallest big enough, else the largest", () => {
  const urls = fixture.getEdit.avatar_urls;
  assert.match(avatarFor(urls, 40)!, /s=48$/);
  assert.match(avatarFor(urls, 80)!, /s=96$/);
  assert.match(avatarFor(urls, 200)!, /s=96$/);
  assert.equal(avatarFor({}, 40), null);
  assert.equal(avatarFor({"48": "data:x"}, 40), null);
});

test("the reader's facts: capabilities split as reported, the locale named", () => {
  assert.deepEqual(capabilityLists(fixture.getEdit)?.granted, ["administrator", "edit_posts", "list_users", "manage_options"]);
  assert.deepEqual(capabilityLists({capabilities: {read: true, edit_posts: false}}), {granted: ["read"], denied: ["edit_posts"]});
  assert.equal(capabilityLists(fixture.get), null);
  assert.equal(localeName("ko_KR"), "Korean (South Korea) (ko_KR)");
  assert.equal(localeName(""), null);
});
