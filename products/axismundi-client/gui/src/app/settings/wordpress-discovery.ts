// What WordPress discovery found, as rows for the "Discovered services" list. One request to the REST
// index answers all of them, so they share one checkbox; the rows keep WordPress itself, the site,
// the Axismundi plugins and the sign-in method apart.

export interface WordPressFound {
  index_url: string;
  /** `link_header` (rel="https://api.w.org/") or `html_link` as the fallback. */
  found_by: string;
  name: string;
  namespaces: string[];
  ap_session_advertised: boolean;
  /**
   * The index's authentication.application-passwords authorization endpoint; null when the index does
   * not advertise it. Absent until discovery reports it.
   */
  application_passwords?: string | null;
}

export function wordpressRows(found: WordPressFound): {label: string; value: string}[] {
  const how = found.found_by === "link_header" ? "found by Link header" : found.found_by === "html_link" ? "found by HTML link" : "";
  const rest = found.namespaces.includes("wp/v2") ? "wp/v2" : "no wp/v2 — sign-in not possible";
  const rows = [{label: "WordPress REST", value: [found.index_url, rest, how].filter(Boolean).join(" · ")}];
  if (found.name.trim()) rows.push({label: "Site name", value: found.name.trim()});
  const axismundi = found.namespaces.filter(name => name === "axismundi" || name.startsWith("axismundi/") || name.startsWith("axismundi-"));
  rows.push({label: "Axismundi REST", value: axismundi.length ? axismundi.join(" · ") : "Not installed"});
  if (found.application_passwords !== undefined) {
    rows.push({label: "Application Passwords", value: found.application_passwords
      ? "Advertised · can be authorized in the browser"
      : "Not advertised · the site or host may have turned them off"});
  }
  return rows;
}
