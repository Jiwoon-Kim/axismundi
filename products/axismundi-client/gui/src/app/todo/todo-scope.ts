// How Todo Accounts appear in the list panel, per DESIGN-SERVICES-AND-ACCOUNTS.md §3. Angular-free for `node --test`.
// Accounts are not a range to switch between: every readable list is on the panel, the user's own first and
// lists from other Accounts under "Shared with me" (Bulwark Files, Google Calendar "Other calendars").
// Writes always go to the Account that holds the list.

interface PanelAccount {id: string; isPersonal: boolean; isReadOnly: boolean}

/** The user's own Accounts first, then Accounts that only reach the user through sharing. */
export function partition<T extends PanelAccount>(accounts: readonly T[]): {mine: T[]; shared: T[]} {
  return {mine: accounts.filter(account => account.isPersonal), shared: accounts.filter(account => !account.isPersonal)};
}

/** List ids are only unique within an Account. */
export const listKey = (accountId: string, listId: string) => JSON.stringify([accountId, listId]);

/** Remembered per connection; a saved sign-in keeps its key across restarts. */
export function storageKey(connection: {saved_key: string | null; server: string; username: string}): string {
  return "axismundi.todo.scope:" + (connection.saved_key ?? `${connection.server}|${connection.username}`);
}

/**
 * The Account preselected in the new-list form, shown and changeable there. The server's Todo primary when it can
 * be written, else the user's own writable Account when there is exactly one; otherwise nothing, so the user picks.
 */
export function newListTarget(accounts: readonly PanelAccount[], primary: string | undefined): string | null {
  const writable = accounts.filter(account => !account.isReadOnly);
  if (primary && writable.some(account => account.id === primary)) return primary;
  const own = writable.filter(account => account.isPersonal);
  return own.length === 1 ? own[0].id : null;
}
