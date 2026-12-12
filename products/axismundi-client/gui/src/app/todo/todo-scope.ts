// Which Accounts the Todo board shows, per DESIGN-SERVICES-AND-ACCOUNTS.md §3. Angular-free for `node --test`.
// "all" is a display range only: every write still goes to the Account that holds the list.

export type Scope = "all" | {accountId: string};

interface ScopeAccount {id: string}

/** Previous valid choice, then the server's Todo primary, then the service default (all Accounts). */
export function initialScope(stored: string | null, accounts: readonly ScopeAccount[], primary: string | undefined): Scope {
  const has = (id: string | undefined) => !!id && accounts.some(account => account.id === id);
  if (stored === "all" && accounts.length) return "all";
  if (stored?.startsWith("a:") && has(stored.slice(2))) return {accountId: stored.slice(2)};
  if (has(primary)) return {accountId: primary!};
  return "all";
}

export const scopeValue = (scope: Scope) => scope === "all" ? "all" : `a:${scope.accountId}`;

export const accountsIn = <T extends ScopeAccount>(scope: Scope, accounts: readonly T[]): T[] =>
  scope === "all" ? [...accounts] : accounts.filter(account => account.id === scope.accountId);

/** List ids are only unique within an Account. */
export const listKey = (accountId: string, listId: string) => JSON.stringify([accountId, listId]);

/** Remembered per connection; a saved sign-in keeps its key across restarts. */
export function storageKey(connection: {saved_key: string | null; server: string; username: string}): string {
  return "axismundi.todo.scope:" + (connection.saved_key ?? `${connection.server}|${connection.username}`);
}

/**
 * The Account a new list goes to. One Account in view names it; in the all view nothing is preselected
 * unless only one Account could take it, so the target is always a visible choice.
 */
export function newListTarget(scope: Scope, accounts: readonly (ScopeAccount & {isReadOnly: boolean})[]): string | null {
  if (scope !== "all") return scope.accountId;
  const writable = accounts.filter(account => !account.isReadOnly);
  return writable.length === 1 ? writable[0].id : null;
}
