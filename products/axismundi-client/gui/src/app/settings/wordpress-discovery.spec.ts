import assert from "node:assert/strict";
import test from "node:test";
import { wordpressRows } from "./wordpress-discovery.ts";

const found = {index_url: "https://designbusan.ai.kr/wp-json/", found_by: "link_header", name: "Axismundi",
  namespaces: ["oembed/1.0", "axismundi/v1", "axismundi/jmap/v1", "axismundi-media/v1", "wp/v2", "jetpack/v4"], ap_session_advertised: true};

test("WordPress, the site, the Axismundi plugins and the sign-in method are separate rows", () => {
  assert.deepEqual(wordpressRows({...found, application_passwords: "https://designbusan.ai.kr/wp-admin/authorize-application.php"}), [
    {label: "WordPress REST", value: "https://designbusan.ai.kr/wp-json/ · wp/v2 · found by Link header"},
    {label: "Site name", value: "Axismundi"},
    {label: "Axismundi REST", value: "axismundi/v1 · axismundi/jmap/v1 · axismundi-media/v1"},
    {label: "Application Passwords", value: "Advertised · can be authorized in the browser"},
  ]);
});

test("missing pieces say so instead of disappearing", () => {
  const rows = wordpressRows({...found, name: " ", namespaces: ["oembed/1.0"], found_by: "html_link", application_passwords: null});
  assert.deepEqual(rows, [
    {label: "WordPress REST", value: "https://designbusan.ai.kr/wp-json/ · no wp/v2 — sign-in not possible · found by HTML link"},
    {label: "Axismundi REST", value: "Not installed"},
    {label: "Application Passwords", value: "Not advertised · the site or host may have turned them off"},
  ]);
  // Until discovery reports the endpoint, there is no row rather than a guess.
  assert.equal(wordpressRows(found).some(row => row.label === "Application Passwords"), false);
});
