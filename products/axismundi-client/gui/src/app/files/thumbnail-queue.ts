/**
 * Thumbnail requests for the grid. Only tiles in view are wanted; a tile that leaves the view before its
 * request is sent is dropped from the queue, so scrolling past a long folder does not leave hundreds of
 * requests behind it. At most `limit` requests are in flight; one already sent runs to the end (there is
 * no cancel), and its answer is kept by the caller under the same key, so it is not asked for again.
 *
 * The caller decides what a key means (node id and blobId) and whether an answer still applies when it
 * arrives; this class only orders the sending.
 */
export class ThumbnailQueue<T> {
  /** Wanted and not sent yet, oldest first. */
  private readonly waiting = new Map<string, T>();
  private readonly running = new Set<string>();

  private readonly limit: number;
  private readonly send: (key: string, item: T) => Promise<unknown>;

  // Plain fields, not parameter properties: the specs run under Node's type stripping.
  constructor(limit: number, send: (key: string, item: T) => Promise<unknown>) {
    this.limit = limit;
    this.send = send;
  }

  /** The tile came into view. Asking again for a key that is waiting or in flight does nothing. */
  want(key: string, item: T): void {
    if (this.running.has(key) || this.waiting.has(key)) return;
    this.waiting.set(key, item);
    this.pump();
  }
  /** The tile left the view or went away: if its request has not been sent, it is not sent. */
  drop(key: string): void { this.waiting.delete(key); }
  /** Forget everything not sent yet (a new folder, Account or connection). */
  clear(): void { this.waiting.clear(); }

  get waitingCount(): number { return this.waiting.size; }
  get runningCount(): number { return this.running.size; }

  private pump(): void {
    while (this.running.size < this.limit) {
      const next = this.waiting.entries().next();
      if (next.done) return;
      const [key, item] = next.value;
      this.waiting.delete(key);
      this.running.add(key);
      void Promise.resolve().then(() => this.send(key, item)).catch(() => undefined).finally(() => {
        this.running.delete(key);
        this.pump();
      });
    }
  }
}
