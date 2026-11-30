import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import { addFilter, filterParams, filterableTaxonomies, removeFilter, sameFilters, termTree, treeTaxonomies } from "./posts-model.ts";
import { type FeaturedMedia, type PostItem, type PostPage, type WpType, LIST_FIELDS, authorIds, featuredIds, postAuthor,
  NO_EXTRAS, type PostEmbeds, assembleRows, extrasFromEmbeds, pageTermIds, readPostsView, readableTypes, rowChips, statusChoices, statusLabel, termFields, termGroups,
  viewParams, viewRequest, webLink } from "./posts-model.ts";

const fixture: {types: WpType[]; list: PostPage; portfolioList: PostPage; portfolioGet: PostItem; featuredMedia: FeaturedMedia[];
  authors: {id: number; name: string}[]} =
  JSON.parse(readFileSync(new URL("posts.fixture.json", import.meta.url), "utf8"));

test("the Rust fixture reads as the GUI types it", () => {
  assert.deepEqual(fixture.types.map(type => [type.slug, type.rest_base]), [["jetpack-portfolio", "jetpack-portfolio"], ["post", "posts"]]);
  assert.equal(fixture.portfolioList.items[0].type, "jetpack-portfolio");
  assert.equal(fixture.portfolioGet.content?.rendered, "<p>Project</p>");
  assert.equal(fixture.featuredMedia[0].id, 8);
});

test("navigation is advertised and readable here, in the app's order", () => {
  assert.deepEqual(readableTypes(fixture.types).map(type => type.label), ["Posts", "Portfolio"]);
  // A site without Jetpack Portfolio (wp-env): no Portfolio entry. Pages are advertised but not read here.
  const plain = fixture.types.filter(type => type.slug === "post").concat({...fixture.types[1], slug: "page", rest_base: "pages"});
  assert.deepEqual(readableTypes(plain).map(type => type.slug), ["post"]);
  assert.deepEqual(readableTypes([]), []);
});

test("a row asks for its fields only; the body comes with the post", () => {
  assert.ok(!LIST_FIELDS.split(",").includes("content"));
  for (const field of ["title", "excerpt", "featured_media", "status", "date", "link"]) assert.ok(LIST_FIELDS.includes(field));
});

test("featured ids are unique and positive, for one request", () => {
  assert.deepEqual(featuredIds([{id: 1, featured_media: 8}, {id: 2, featured_media: 0}, {id: 3, featured_media: 8}, {id: 4}, {id: 5, featured_media: 9}]),
    [8, 9]);
});

test("only an explicit false narrows the status chips", () => {
  assert.equal(statusChoices(false).length, 1);
  assert.equal(statusChoices(null).length, 6);
  assert.equal(statusChoices(true).length, 6);
  assert.equal(statusLabel("draft"), "Draft");
  assert.equal(statusLabel("future"), "Scheduled");
  assert.equal(statusLabel("custom"), "custom");
});

test("only http(s) links leave the app", () => {
  assert.equal(webLink("https://designbusan.ai.kr/portfolio/diptyque-ppt/"), "https://designbusan.ai.kr/portfolio/diptyque-ppt/");
  assert.equal(webLink("javascript:alert(1)"), null);
  assert.equal(webLink(undefined), null);
});

test("the author and the terms come from the post's embeds; a missing author is no name, not an error", () => {
  assert.equal(postAuthor(fixture.portfolioGet)?.name, "Editor");
  assert.equal(postAuthor({id: 1, _embedded: {author: [null]}}), null);
  assert.equal(postAuthor(null), null);
  assert.deepEqual(fixture.authors, [{id: 7, name: "Editor"}]);
  assert.deepEqual(authorIds([{id: 1, author: 7}, {id: 2, author: 7}, {id: 3, author: 0}, {id: 4}]), [7]);
  assert.ok(LIST_FIELDS.split(",").includes("author"));
});

test("terms are grouped by taxonomy and named by wp_taxonomies, the slug until it answers", () => {
  const post: PostItem = {id: 1, _embedded: {"wp:term": [
    [{id: 3, name: "Bing", taxonomy: "jetpack-portfolio-type"}],
    [],
    [{id: 5, name: "AI", taxonomy: "jetpack-portfolio-tag"}, {id: 6, name: "Art", taxonomy: "jetpack-portfolio-tag"}],
  ]}};
  assert.deepEqual(termGroups(post, null).map(group => [group.label, group.terms.map(term => term.name)]),
    [["jetpack-portfolio-type", ["Bing"]], ["jetpack-portfolio-tag", ["AI", "Art"]]]);
  assert.deepEqual(termGroups(post, {"jetpack-portfolio-type": {name: "프로젝트 형식"}}).map(group => group.label),
    ["프로젝트 형식", "jetpack-portfolio-tag"]);
  assert.deepEqual(termGroups(fixture.portfolioGet, null).map(group => group.taxonomy), ["jetpack-portfolio-type"]);
  assert.deepEqual(termGroups(null, null), []);
});

test("list rows: term fields from rest_base, ids per taxonomy for one lookup each, one line of named terms", () => {
  const taxonomies = {category: {name: "Categories", rest_base: "categories"}, post_tag: {name: "Tags", rest_base: "tags"},
    odd: {name: "Odd", rest_base: "bad/base"}};
  assert.deepEqual(termFields(taxonomies), ["categories", "tags"]);
  assert.deepEqual(termFields(null), []);
  const items = [{id: 1, categories: [3, 4], tags: [9]}, {id: 2, categories: [3], tags: []}, {id: 3}] as PostItem[];
  assert.deepEqual([...pageTermIds(items, taxonomies)], [["category", [3, 4]], ["post_tag", [9]]]);
  const text = (html: string) => html.replace(/<[^>]*>/g, "");
  const extras = {...NO_EXTRAS, terms: new Map([["category 3", "docs"], ["post_tag 9", "ai"]])};
  const [first, , third] = assembleRows(items, taxonomies, extras, text);
  // Category 4 has no name yet: no chip, but counted, so the row says there is more.
  assert.deepEqual(rowChips(first), {shown: [{taxonomy: "category", id: 3, name: "docs"}, {taxonomy: "post_tag", id: 9, name: "ai"}],
    more: 1});
  assert.equal(rowChips(first, 1).more, 2);
  assert.deepEqual(rowChips(third), {shown: [], more: 0});
});

test("a row is the item joined with whatever extras have arrived; missing extras are null, not errors", () => {
  const text = (html: string) => html.replace(/<[^>]*>/g, "").replace(/&amp;/g, "&");
  const item: PostItem = {id: 7, title: {rendered: "A &amp; B"}, excerpt: {rendered: "<p>one\n two</p>"}, status: "draft",
    date: "2026-01-01T00:00:00", author: 3, featured_media: 8, categories: [5]} as PostItem;
  const taxonomies = {category: {name: "Categories", rest_base: "categories"}};
  const [bare] = assembleRows([item], taxonomies, NO_EXTRAS, text);
  assert.deepEqual(bare, {id: 7, title: "A & B", excerpt: "one two", status: "draft", date: "2026-01-01T00:00:00",
    author: {id: 3, name: null}, terms: [{taxonomy: "category", id: 5, name: null}], featured: {id: 8, media: null}});
  const media = fixture.featuredMedia[0];
  const [full] = assembleRows([item], taxonomies, {media: new Map([[8, media]]), authors: new Map([[3, "Editor"]]),
    terms: new Map([["category 5", "docs"]])}, text);
  assert.equal(full.author?.name, "Editor");
  assert.equal(full.featured?.media, media);
  assert.equal(full.terms[0].name, "docs");
  const [plain] = assembleRows([{id: 9}], null, NO_EXTRAS, text);
  assert.deepEqual([plain.author, plain.featured, plain.terms, plain.date], [null, null, [], null]);
});

test("the view lives in the URL: defaults stay out, unknown values fall back", () => {
  const query = (entries: Record<string, string>) => (key: string) => entries[key] ?? null;
  const all = ["publish", "draft"];
  assert.deepEqual(readPostsView(query({}), all), {status: "publish", search: "", page: 1, perPage: 25, filters: []});
  assert.deepEqual(readPostsView(query({status: "draft", search: "wp", page: "3"}), all), {status: "draft", search: "wp", page: 3, perPage: 25, filters: []});
  // A status this account cannot use (only publish offered) and a bad page fall back.
  assert.deepEqual(readPostsView(query({status: "draft", page: "x"}), ["publish"]), {status: "publish", search: "", page: 1, perPage: 25, filters: []});
  for (const page of ["Infinity", "1e20", "4294967296", "2.5", "0", "-3", ""]) assert.equal(readPostsView(query({page}), all).page, 1, page);
  assert.equal(readPostsView(query({page: "4294967295"}), all).page, 4294967295);
  assert.deepEqual(viewParams({status: "publish", search: "  ", page: 1}), {status: null, search: null, page: null});
  assert.deepEqual(viewParams({status: "draft", page: 2}), {status: "draft", page: "2"});
  const request = viewRequest({status: "draft", search: "wp", page: 2, perPage: 25, filters: []}, {category: {rest_base: "categories"}});
  assert.deepEqual(request, {page: 2, perPage: 25, query: {fields: "id,type,title,excerpt,featured_media,status,date,link,author,categories",
    status: ["draft"], search: "wp"}});
  assert.equal("search" in viewRequest({status: "publish", search: "", page: 1, perPage: 25, filters: []}, null).query, false);
});

test("one wp_posts_embeds answer becomes the rows' extras: pictures by id, names unescaped, empty posts add nothing", () => {
  const embeds = (fixture as unknown as {postEmbeds: PostEmbeds[]}).postEmbeds;
  const text = (html: string) => html.replace(/&amp;/g, "&");
  const extras = extrasFromEmbeds(embeds, text);
  assert.deepEqual([...extras.authors], [[7, "Editor"]]);
  assert.deepEqual([...extras.terms], [["category 3", "Design & Art"]]);
  assert.deepEqual([...extras.media.keys()], [8]);
  const [row] = assembleRows([{id: 42, author: 7, featured_media: 8, categories: [3]} as PostItem],
    {category: {rest_base: "categories"}}, extras, text);
  assert.deepEqual([row.author?.name, row.terms[0].name, row.featured?.media?.id], ["Editor", "Design & Art", 8]);
});

test("filters: f.<field>=ids in the URL, any-of per field, author as one user and taxonomies as terms", () => {
  const entries: Record<string, string> = {"f.post_tag": "9,9,x,0", "f.category": "3,4", "f.author": "7", "f.bad/key": "1", "f.empty": ""};
  const view = readPostsView(key => entries[key] ?? null, ["publish"], 25, Object.keys(entries));
  // Sorted by key, bad values and keys dropped, ids unique.
  assert.deepEqual(view.filters, [{field: "author", operator: "isAny", value: [7]}, {field: "category", operator: "isAny", value: [3, 4]},
    {field: "post_tag", operator: "isAny", value: [9]}]);
  const request = viewRequest(view, null).query;
  assert.equal(request.author, 7);
  assert.deepEqual(request.terms, {category: [3, 4], post_tag: [9]});
  assert.equal("terms" in viewRequest({...view, filters: []}, null).query, false);

  let filters = addFilter([], "category", 3);
  filters = addFilter(filters, "category", 5);
  filters = addFilter(filters, "category", 5);
  filters = addFilter(filters, "author", 7);
  assert.deepEqual(filters, [{field: "category", operator: "isAny", value: [3, 5]}, {field: "author", operator: "isAny", value: [7]}]);
  const fewer = removeFilter(filters, "author", 7);
  assert.deepEqual(fewer, [{field: "category", operator: "isAny", value: [3, 5]}]);
  // Every old f.* key is cleared, the new ones set: the URL holds exactly the filters.
  assert.deepEqual(filterParams(filters, fewer), {"f.category": "3,5", "f.author": null});
  assert.deepEqual(filterParams(fewer, []), {"f.category": null});
  assert.equal(sameFilters(fewer, [{field: "category", operator: "isAny", value: [3, 5]}]), true);
});

test("one author at a time, and only wp/v2 taxonomies of the type are offered as filters", () => {
  const view = readPostsView(key => ({"f.author": "7,8"} as Record<string, string>)[key] ?? null, ["publish"], 25, ["f.author"]);
  assert.deepEqual(view.filters, [{field: "author", operator: "isAny", value: [7]}]);
  assert.deepEqual(addFilter(view.filters, "author", 8), [{field: "author", operator: "isAny", value: [8]}]);
  assert.deepEqual(addFilter([{field: "category", operator: "isAny", value: [3]}], "category", 4)[0].value, [3, 4]);
  const filterable = filterableTaxonomies({category: {rest_base: "categories", rest_namespace: "wp/v2"},
    plugin_tax: {rest_base: "plugin-tax", rest_namespace: "plugin/v1"}, odd: {rest_base: "a/b", rest_namespace: "wp/v2"}, bare: {}});
  assert.deepEqual([...filterable], ["category"]);
  assert.deepEqual([...filterableTaxonomies(null)], []);
});

test("hierarchical taxonomies get a dropdown; their terms become a depth-first tree that never loses a term", () => {
  const taxonomies = {category: {name: "카테고리", rest_base: "categories", rest_namespace: "wp/v2", hierarchical: true},
    post_tag: {name: "Tags", rest_base: "tags", rest_namespace: "wp/v2", hierarchical: false},
    plugin_tree: {name: "P", rest_base: "p", rest_namespace: "plugin/v1", hierarchical: true}};
  assert.deepEqual(treeTaxonomies(taxonomies), [{slug: "category", label: "카테고리"}]);
  const text = (html: string) => html.replace(/&amp;/g, "&");
  const nodes = termTree([
    {id: 1, name: "Art &amp; Design", parent: 0, count: 3}, {id: 2, name: "Photo", parent: 0, count: 0},
    {id: 3, name: "Sketch", parent: 1, count: 2}, {id: 4, name: "Ink", parent: 3},
    {id: 5, name: "Orphan", parent: 99, count: 1},           // parent not read: at the root
    {id: 6, name: "Loop A", parent: 7}, {id: 7, name: "Loop B", parent: 6},  // a cycle: still shown
  ], text);
  assert.deepEqual(nodes.map(node => [node.name, node.depth, node.count]), [
    ["Art & Design", 0, 3], ["Sketch", 1, 2], ["Ink", 2, null], ["Photo", 0, 0], ["Orphan", 0, 1], ["Loop A", 0, null], ["Loop B", 0, null]]);
});
