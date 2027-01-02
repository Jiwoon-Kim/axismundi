import type { FilterVerdict } from "./filter-model";
import type { MastodonStatus } from "./timeline-model";

/** What stands in the card instead of the quoted post. */
export type QuoteNotice = {
  text: string;
  /** "Show anyway" shows the post. */
  reveal: boolean;
  /** "Learn more" explains the wait. */
  pending: boolean;
};

/** Mastodon web's words behind "Learn more" on a pending quote. */
export const PENDING_HELP = "On Mastodon, you can control whether someone can quote you. This post is pending while we're getting the original author's approval.";

/**
 * Mastodon web's useQuoteError: why a quote is not shown, or null when it is. `state` is REST's `quote.state`, the
 * server's own finding: this app judges no approval itself. The post comes with the blocked and muted states, and
 * hiding it is the reader's to do. Any state without a post, a new one included, reads "Post unavailable", which
 * claims no deletion.
 */
export function quoteNotice(state: string, status: MastodonStatus | null, filter: Pick<FilterVerdict, "action"> & {names: string}, revealed: boolean): QuoteNotice | null {
  const notice = (text: string, more: Partial<QuoteNotice> = {}): QuoteNotice => ({text, reveal: false, pending: false, ...more});
  if (state === "pending") return notice("Post pending", {pending: true});
  const filtered = `Hidden due to your filter “${filter.names}”`;
  if (filter.action === "hide") return notice(filtered);
  if (state === "revoked") return notice("Post removed by author");
  if (!status || state === "deleted" || state === "rejected" || state === "unauthorized") return notice("Post unavailable");
  if (revealed) return null;
  if (filter.action === "warn") return notice(filtered, {reveal: true});
  const acct = status.account.acct;
  switch (state) {
    case "blocked_account": return notice(`This post is hidden because you've blocked @${acct}.`, {reveal: true});
    case "blocked_domain": return notice(`This post is hidden because you've blocked ${acct.split("@")[1] ?? acct}.`, {reveal: true});
    case "muted_account": return notice(`This post is hidden because you've muted @${acct}.`, {reveal: true});
    default: return null;
  }
}
