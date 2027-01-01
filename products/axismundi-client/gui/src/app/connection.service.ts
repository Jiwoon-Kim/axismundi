import { Service, computed, linkedSignal, signal } from "@angular/core";
import { invoke, isTauri } from "@tauri-apps/api/core";
import { defaultAccount } from "./default-account";
import type { MastodonInstance, MastodonSummary } from "./mastodon/mastodon-model";
import type { MisskeyInstance, MisskeySummary } from "./misskey/misskey-model";
import type { WordPressFound } from "./settings/wordpress-discovery";
import { SHOWN_KEY, findShown, readShown, shownFor } from "./shown-connection";

/** localStorage can be blocked (private window, cleared data): the app then forgets, and works. */
function readStorage(key: string): string | null {
  try { return localStorage.getItem(key); } catch { return null; }
}
function writeStorage(key: string, value: string): void {
  try { localStorage.setItem(key, value); } catch { /* this run only */ }
}

export type Probe<T> = {status: "found" | "login_required"; detail: T}
  | {status: "not_found" | "unconfirmed"; detail: string} | {status: "skipped"};

export interface Discovery {
  discovery: {
    base: string;
    wordpress: Probe<WordPressFound>;
    jmap: Probe<{session_url: string; origin_changed: boolean; srv: string | null}>;
    activitypub: Probe<{software: string | null}>;
    /** Pre-FEP `/.well-known/activitypub`: the Session URL, same origin as the document. */
    activitypub_session: Probe<{session_url: string}>;
    /** `/api/v2/instance` and its OAuth metadata; signed in to through the browser, not a password. */
    mastodon: Probe<MastodonInstance>;
    /** `POST /api/meta`; signed in to with MiAuth in the browser. */
    misskey: Probe<MisskeyInstance>;
  };
  login: {wordpress: string | null; jmap: string | null; activitypub: string | null; mastodon?: string; misskey?: string};
  notices: string[];
}

export interface Account {
  id: string;
  name: string;
  isPersonal: boolean;
  isReadOnly: boolean;
  capabilities: string[];
}

export interface Actor {id: string}

export interface Connected {
  id: number;
  /** Set when the sign-in is kept in the OS credential store for next time. */
  saved_key: string | null;
  /** Who signed in and where: how the connection is named in the GUI. */
  username: string;
  server: string;
  wordpress: string | null;
  wordpress_document: object | null;
  /** What WordPress discovery found when this connection was made; null for a sign-in saved before it was kept. */
  wordpress_rest: import("./settings/wordpress-connection").WordPressRest | null;
  jmap: Account[] | null;
  /** Capability URI → the Account the server suggests for it. */
  jmap_primary_accounts: Record<string, string> | null;
  jmap_document: object | null;
  /** The Account Stalwart management goes through, chosen in core; null when there is none. */
  stalwart_account: string | null;
  activitypub: Actor[] | null;
  activitypub_document: object | null;
  /** A Mastodon API sign-in: instance, account, role and the scopes the token carries. */
  mastodon: MastodonSummary | null;
  mastodon_document: object | null;
  /** A Misskey API sign-in: instance, account flags, roles, policies and the token's permissions. */
  misskey: MisskeySummary | null;
  misskey_document: object | null;
  errors: string[];
}

/** A sign-in kept from an earlier run that is not connected now, and why. */
export interface SavedEntry {
  key: string;
  username: string;
  server: string;
  /** "password", or a browser sign-in ("mastodon-oauth", "misskey-miauth"), which is signed in again in the browser. */
  auth: string;
  state: "restoring" | "signInRequired" | "failed";
  message: string;
}

/** An entry of `saved_connections`. */
interface SavedItem {key: string; username: string; server: string; auth: string; forgetFailed?: boolean}

function entryFor(item: SavedItem): SavedEntry {
  const {key, username, server, auth} = item;
  return item.forgetFailed
    ? {key, username, server, auth, state: "failed", message: "Removing the saved sign-in failed. Remove it again."}
    : {key, username, server, auth, state: "restoring", message: ""};
}

export type DiscoveryOptions = {wordpress: boolean; jmap: boolean; activitypub: boolean; mastodon: boolean; misskey: boolean};

/** The saved sign-ins that are signed in again through the browser, and the command each uses. */
export const BROWSER_AUTH: Record<string, "mastodon_sign_in" | "misskey_sign_in"> =
  {"mastodon-oauth": "mastodon_sign_in", "misskey-miauth": "misskey_sign_in"};

export const MAIL = "urn:ietf:params:jmap:mail";

/**
 * The signed-in connections and the one the app shows, shared by the shell and every route.
 * Within a connection, JMAP Account and ActivityPub Actor selections are independent: the two
 * sessions share authentication only, and neither selection ever changes the other. Switching
 * connection resets both, and every request names its connection, so nothing crosses over.
 */
@Service()
export class ConnectionService {
  readonly native = isTauri();
  readonly busy = signal<"discover" | "connect" | "browser" | "disconnect" | null>(null);
  readonly error = signal("");
  /** A finished action that needs attention (not saved, not forgotten). The shell shows it once. */
  readonly notice = signal("");
  readonly discovered = signal<Discovery | null>(null);
  readonly connections = signal<Connected[]>([]);
  readonly activeId = signal<number | null>(null);
  /** The connection the app shows. */
  readonly connected = computed(() => this.connections().find(item => item.id === this.activeId()) ?? null);
  /** Its id: changes only when another connection is shown, not when the same one's data is replaced. */
  readonly connectedId = computed(() => this.connected()?.id ?? null);
  /**
   * Why the shown connection last changed: chosen (a switch, a new sign-in, a removal) or restored
   * (saved sign-ins arriving one by one after a start). The shell moves to a domain only for a choice.
   */
  readonly shownBy = signal<"chosen" | "restored">("restored");
  /** Every saved sign-in has been tried once since start (signed in or not). */
  private readonly restoreDone = signal(false);
  /**
   * The start's connection is settled: the one shown before is shown again, or it cannot be (none was
   * remembered, every restore was tried), or one was chosen meanwhile. The shell reopens the start
   * page only then: before, the route's guard would judge it against whichever connection came first.
   */
  readonly startSettled = computed(() => this.restoreDone() || this.shownBy() === "chosen" || this.remembered === null
    || (this.activeId() !== null && findShown(this.connections(), this.remembered)?.id === this.activeId()));
  /** Saved sign-ins that are not connected: restoring, waiting for a password, or failed. */
  readonly saved = signal<SavedEntry[]>([]);
  /** False where no OS credential store is available yet; sign-ins then last only this run. */
  readonly canStoreSecrets = signal(true);
  /**
   * The connection shown before a reload or restart (shown-connection.ts), shown again once it is signed in — unless
   * one was chosen in this run first. Written only when one is chosen, so a restore order never overwrites it.
   */
  private readonly remembered = readShown(readStorage(SHOWN_KEY));
  private chosenThisRun = false;

  constructor() {
    if (this.native) void this.restoreSaved().finally(() => this.restoreDone.set(true));
    else this.restoreDone.set(true);
  }

  async refreshJmapSession(id: number): Promise<Connected> {
    const refreshed = await invoke<Connected>("jmap_session_refresh", {connectionId: id});
    this.connections.update(list => list.map(item => item.id === id ? {...item,
      jmap: refreshed.jmap, jmap_primary_accounts: refreshed.jmap_primary_accounts,
      jmap_document: refreshed.jmap_document} : item));
    return refreshed;
  }

  /** Signs saved connections back in, one at a time, keeping any that cannot as entries. */
  private async restoreSaved(): Promise<void> {
    try {
      const list = await invoke<{canStoreSecrets: boolean; items: SavedItem[]; active: Connected[]}>("saved_connections");
      this.canStoreSecrets.set(list.canStoreSecrets);
      this.connections.set(list.active);
      // A reload: the connections are still signed in, so the one shown before is among them.
      const shown = findShown(list.active, this.remembered);
      if (shown) this.activeId.set(shown.id);
      else if (this.activeId() === null) this.activeId.set(list.active[0]?.id ?? null);
      const pending = list.items.filter(item => !list.active.some(active => active.saved_key === item.key));
      this.saved.set(pending.map(entryFor));
      // An entry whose secret could not be removed at sign-out is shown, never signed in.
      for (const item of pending) if (!item.forgetFailed) await this.signInSaved(item.key);
    } catch (error) {
      this.error.set(String(error));
    }
  }

  /** Signs a saved connection in, with its stored secret or with `password` typed again. */
  async signInSaved(key: string, password?: string): Promise<void> {
    this.updateSaved(key, {state: "restoring", message: ""});
    try {
      const added = await invoke<Connected>("restore_connection", {key, password: password ?? null});
      const unsaved = added.errors.find(message => message.startsWith("Not saved on this device"));
      if (unsaved) this.notice.set(unsaved);
      // An overlapping restore answers with the connection already live; keep one row per id.
      this.connections.update(list => [...list.filter(item => item.id !== added.id), added]);
      // A restart signs saved connections in one by one: the one shown before takes over when it arrives.
      if (this.activeId() === null || (!this.chosenThisRun && findShown([added], this.remembered))) this.activeId.set(added.id);
      this.saved.update(list => list.filter(item => item.key !== key));
    } catch (error) {
      const message = String(error);
      this.updateSaved(key, message === "Sign-in required" ? {state: "signInRequired", message} : {state: "failed", message});
    }
  }

  /**
   * Changes what a live Mastodon API connection may do: approve `scopes` in the browser as the same
   * account, and its token is replaced. Cancelled or failed, the old token stays. Returns the error
   * to show, or null.
   */
  async changeAccess(connectionId: number, scopes: string[]): Promise<string | null> {
    const key = this.connections().find(item => item.id === connectionId)?.saved_key;
    if (!key) return "This connection is not saved on this device. Sign in again with “Remember this sign-in”.";
    if (this.busy()) return null;
    this.busy.set("browser");
    try {
      const added = await invoke<Connected>("mastodon_sign_in", {rememberSignIn: true, savedKey: key, scopes});
      this.connections.update(list => list.map(item => item.id === added.id ? added : item));
      return null;
    } catch (error) {
      const message = String(error);
      return message === "Sign-in cancelled" ? null : message;
    } finally {
      this.busy.set(null);
    }
  }

  /**
   * Signs a saved Mastodon API connection in again through the browser. The account approved there
   * must be the saved one; its new token replaces the stored one.
   */
  async reauthorizeSaved(key: string): Promise<void> {
    if (this.busy()) return;
    const command = BROWSER_AUTH[this.saved().find(item => item.key === key)?.auth ?? ""];
    if (!command) return;
    // The entry keeps its buttons while the browser is open, so Cancel stays reachable.
    this.busy.set("browser");
    try {
      const added = await invoke<Connected>(command, {rememberSignIn: true, savedKey: key, scopes: null});
      this.connections.update(list => [...list.filter(item => item.id !== added.id), added]);
      if (this.activeId() === null) this.activeId.set(added.id);
      this.saved.update(list => list.filter(item => item.key !== key));
    } catch (error) {
      const message = String(error);
      this.updateSaved(key, message === "Sign-in cancelled" ? {state: "signInRequired", message: "Sign-in required"} : {state: "failed", message});
    } finally {
      this.busy.set(null);
    }
  }

  /**
   * Updates a live Misskey API connection's permissions: MiAuth in the browser with what it has and the app's defaults
   * it lacks, in one approval, as the same account; the new token replaces the old one. Stopped or failed, nothing
   * changes: the old token, the connection and what it shows stay. Returns the error to show, "cancelled", or null
   * once approved.
   */
  async updateMisskeyPermissions(connectionId: number): Promise<string | null> {
    const key = this.connections().find(item => item.id === connectionId)?.saved_key;
    if (!key) return "This connection is not saved on this device. Sign in again with “Remember this sign-in”.";
    if (this.busy()) return "Another sign-in is open in the browser.";
    this.busy.set("browser");
    try {
      const updated = await invoke<Connected>("misskey_sign_in", {rememberSignIn: true, savedKey: key, updatePermissions: true});
      this.connections.update(list => list.map(item => item.id === updated.id ? updated : item));
      return null;
    } catch (error) {
      const message = String(error);
      return message === "Sign-in cancelled" ? "cancelled" : message;
    } finally {
      this.busy.set(null);
    }
  }

  /** Removes a saved sign-in and its secret; a Mastodon API token is also revoked on the server. */
  async forgetSaved(key: string): Promise<void> {
    try {
      await invoke("forget_connection", {key});
      this.saved.update(list => list.filter(item => item.key !== key));
    } catch (error) {
      this.error.set(String(error));
    }
  }

  private updateSaved(key: string, change: Partial<SavedEntry>): void {
    this.saved.update(list => list.map(item => item.key === key ? {...item, ...change} : item));
  }

  readonly accounts = computed(() => this.connected()?.jmap ?? []);
  readonly actors = computed(() => this.connected()?.activitypub ?? []);

  /**
   * Resets when the connection changes. The server's primary Mail Account comes first, then a
   * personal one. Choosing another changes only this app's selection, never the server's Session.
   */
  readonly accountId = linkedSignal<{connectionId: number | null; accounts: Account[]; primary: string | undefined}, string | null>({
    source: () => ({connectionId: this.activeId(), accounts: this.accounts(), primary: this.connected()?.jmap_primary_accounts?.[MAIL]}),
    computation: ({connectionId, accounts, primary}, previous) => {
      if (previous?.source.connectionId === connectionId && accounts.some(account =>
        account.id === previous.value && account.capabilities.includes(MAIL))) return previous.value;
      return defaultAccount(accounts, primary);
    },
  });
  readonly actorId = linkedSignal(() => this.actors()[0]?.id ?? null);

  readonly account = computed(() => this.accounts().find(account => account.id === this.accountId()) ?? null);

  /** Whether any Account on the connection offers the capability, not only the selected one. */
  supports(capability: string): boolean {
    return this.accounts().some(account => account.capabilities.includes(capability));
  }

  readonly addresses = computed(() => {
    const login = this.discovered()?.login;
    return login ? [login.wordpress, login.jmap, login.activitypub].filter((url): url is string => url !== null) : [];
  });

  /** Discovery adds a connection; the ones already signed in stay. */
  async discover(address: string, options: DiscoveryOptions): Promise<void> {
    if (this.busy()) return;
    this.discovered.set(null);
    this.error.set("");
    this.busy.set("discover");
    try {
      this.discovered.set(await invoke<Discovery>("discover_server", {input: address, options}));
    } catch (error) {
      this.error.set(String(error));
    } finally {
      this.busy.set(null);
    }
  }

  async connect(username: string, password: string, rememberSignIn = true): Promise<void> {
    if (this.busy()) return;
    this.error.set("");
    this.busy.set("connect");
    try {
      const added = await invoke<Connected>("connect_server", {approved: this.addresses(), username, password, rememberSignIn});
      const unsaved = added.errors.find(message => message.startsWith("Not saved on this device"));
      if (unsaved) this.notice.set(unsaved);
      this.connections.update(list => [...list, added]);
      this.show(added);
      this.discovered.set(null);
    } catch (error) {
      this.error.set(String(error));
    } finally {
      this.busy.set(null);
    }
  }

  /** Signs in to the discovered Mastodon or Misskey API in the system browser; resolves when it returns. */
  /** `readOnly`: a Misskey API connection that asks to read the account only, not the app's default writes. */
  async signInWithBrowser(rememberSignIn = true, service: "mastodon" | "misskey" = "mastodon", readOnly = false): Promise<void> {
    if (this.busy()) return;
    this.error.set("");
    this.busy.set("browser");
    try {
      const added = await invoke<Connected>(service === "misskey" ? "misskey_sign_in" : "mastodon_sign_in", {rememberSignIn, savedKey: null, scopes: null, readOnly});
      const unsaved = added.errors.find(message => message.startsWith("Not saved on this device"));
      if (unsaved) this.notice.set(unsaved);
      this.connections.update(list => [...list.filter(item => item.id !== added.id), added]);
      this.show(added);
      this.discovered.set(null);
    } catch (error) {
      if (String(error) !== "Sign-in cancelled") this.error.set(String(error));
    } finally {
      this.busy.set(null);
    }
  }

  /** Stops waiting for the browser; the tab the person opened is theirs to close. Either service's
   *  sign-in: there is one browser sign-in at a time. */
  cancelBrowserSignIn(): void {
    void invoke("mastodon_sign_in_cancel");
  }

  switchTo(connectionId: number): void {
    const connection = this.connections().find(item => item.id === connectionId);
    if (connection) this.show(connection);
  }

  /** Shows a connection the user chose, and remembers it for the next reload or restart. */
  private show(connection: Connected): void {
    this.chosenThisRun = true;
    this.shownBy.set("chosen");
    this.activeId.set(connection.id);
    writeStorage(SHOWN_KEY, JSON.stringify(shownFor(connection)));
  }

  /**
   * Ends one connection and forgets its saved sign-in; the app moves to another if one is left.
   * The connection is gone even when forgetting fails: that comes back as a warning.
   */
  async disconnect(connectionId = this.activeId()): Promise<void> {
    if (connectionId === null || this.busy()) return;
    this.busy.set("disconnect");
    this.error.set("");
    try {
      const result = await invoke<{warnings: string[]}>("disconnect_server", {connectionId});
      this.notice.set(result.warnings.join(" "));
    } catch (error) {
      this.error.set(String(error));
    } finally {
      const left = this.connections().filter(item => item.id !== connectionId);
      this.connections.set(left);
      if (this.activeId() === connectionId) {
        if (left[0]) this.show(left[0]); else { this.shownBy.set("chosen"); this.activeId.set(null); }
      }
      this.busy.set(null);
    }
  }

  /**
   * Ends every connection, cancels sign-ins in flight and forgets every saved sign-in it can.
   * Caches stay on disk, and no password or token is revoked on a server. A saved sign-in that
   * could not be forgotten stays listed, so it can be removed again.
   */
  async disconnectAll(): Promise<void> {
    if (this.busy()) return;
    this.busy.set("disconnect");
    this.error.set("");
    try {
      const result = await invoke<{warnings: string[]}>("disconnect_all");
      this.notice.set(result.warnings.join(" "));
    } catch (error) {
      this.error.set(String(error));
    } finally {
      this.connections.set([]);
      this.activeId.set(null);
      this.discovered.set(null);
      this.busy.set(null);
    }
    try {
      const left = await invoke<{items: SavedItem[]}>("saved_connections");
      this.saved.set(left.items.map(entryFor));
    } catch {
      this.saved.set([]);
    }
  }
}
