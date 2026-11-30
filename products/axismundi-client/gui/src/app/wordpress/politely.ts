// WordPress.com answers a burst of REST requests with 429 (seen 2026-11-30 on designbusan: a parallel burst lost a
// taxonomy's names, and a media list right after a run of lookups failed). Angular-free so `node --test` checks it.

/** How long to wait before each retry; two retries at most. */
export const RETRY_DELAYS_MS: readonly number[] = [1500, 3000];

/**
 * Runs a request again after a pause when WordPress said too many (HTTP 429); any other failure, or a third 429,
 * is thrown at once. `wait` is injectable for tests.
 */
export async function politely<T>(request: () => Promise<T>,
    wait: (ms: number) => Promise<void> = ms => new Promise(resolve => setTimeout(resolve, ms))): Promise<T> {
  for (let attempt = 0; ; attempt++) {
    try { return await request(); } catch (error) {
      if ((error as {status?: number} | null)?.status !== 429 || attempt >= RETRY_DELAYS_MS.length) throw error;
      await wait(RETRY_DELAYS_MS[attempt]);
    }
  }
}
