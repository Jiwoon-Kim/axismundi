import { Component, computed, effect, inject, signal, untracked } from "@angular/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatCheckbox } from "@angular/material/checkbox";
import { MatFormField, MatLabel } from "@angular/material/form-field";
import { MatIcon } from "@angular/material/icon";
import { MatInput } from "@angular/material/input";
import { MatOption, MatSelect } from "@angular/material/select";
import { MatSnackBar } from "@angular/material/snack-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { invoke } from "@tauri-apps/api/core";
import { type Account, ConnectionService } from "../connection.service";
import { access, accessLabel, type Change, type Outcome, refusal, type Snapshot, TODO, type Todo, type TodoList } from "./todo-model";
import { accountsIn, initialScope, listKey, newListTarget, type Scope, scopeValue, storageKey } from "./todo-scope";

type Load = {kind: "loading"} | {kind: "loaded"; snapshot: Snapshot} | {kind: "failed"; error: string};
/** A list on the board, always carried with the Account that holds it. */
interface BoardList {key: string; accountId: string; list: TodoList; todos: Todo[]}

const read = (key: string) => { try { return localStorage.getItem(key); } catch { return null; } };
const write = (key: string, value: string) => { try { localStorage.setItem(key, value); } catch { /* this run only */ } };

@Component({
  imports: [MatButton, MatCheckbox, MatFormField, MatIcon, MatIconButton, MatInput, MatLabel, MatOption, MatSelect, MatTooltip],
  templateUrl: "./todo-page.html",
  styleUrl: "./todo-page.css",
})
export class TodoPage {
  private readonly connection = inject(ConnectionService);
  private readonly snackBar = inject(MatSnackBar);

  /** Accounts whose accountCapabilities carry Todo; the Session decides, not the app. */
  protected readonly accounts = computed(() => this.connection.accounts().filter(account => account.capabilities.includes(TODO)));
  private readonly storage = computed(() => {
    const connected = this.connection.connected();
    return connected ? storageKey(connected) : null;
  });
  protected readonly scope = signal<Scope>("all");
  protected readonly loads = signal<Record<string, Load>>({});
  protected readonly hidden = signal<ReadonlySet<string>>(new Set());
  protected readonly busy = signal(false);
  protected readonly composing = signal(false);
  protected readonly target = signal<string | null>(null);
  protected readonly access = access;
  protected readonly accessLabel = accessLabel;
  protected readonly scopeValue = scopeValue;

  protected readonly inView = computed(() => accountsIn(this.scope(), this.accounts()));
  /** Every readable list in range, keyed by Account and list id. */
  protected readonly lists = computed<BoardList[]>(() => this.inView().flatMap(account => {
    const load = this.loads()[account.id];
    if (load?.kind !== "loaded") return [];
    return load.snapshot.lists.map(list => ({key: listKey(account.id, list.id), accountId: account.id, list,
      todos: load.snapshot.todos.filter(todo => todo.todoListId === list.id)}));
  }));
  protected readonly shown = computed(() => this.lists().filter(item => !this.hidden().has(item.key)));
  protected readonly pending = computed(() => this.inView().filter(account => this.loads()[account.id]?.kind === "loading"));
  protected readonly failures = computed(() => this.inView().flatMap(account => {
    const load = this.loads()[account.id];
    return load?.kind === "failed" ? [{account, error: load.error}] : [];
  }));

  constructor() {
    // The connection or its Accounts changed: choose the range again and reload what it covers.
    effect(() => {
      const accounts = this.accounts();
      const key = this.storage();
      const primary = this.connection.connected()?.jmap_primary_accounts?.[TODO];
      untracked(() => {
        this.scope.set(initialScope(key ? read(key) : null, accounts, primary));
        this.hidden.set(new Set(JSON.parse((key && read(key + ":hidden")) || "[]") as string[]));
        this.loads.set({});
        this.composing.set(false);
        for (const account of accounts) void this.refresh(account.id);
      });
    });
  }

  protected chooseScope(value: string): void {
    const scope: Scope = value === "all" ? "all" : {accountId: value.slice(2)};
    this.scope.set(scope);
    const key = this.storage();
    if (key) write(key, scopeValue(scope));
    this.target.set(newListTarget(scope, this.accounts()));
  }

  protected toggle(key: string, visible: boolean): void {
    const next = new Set(this.hidden());
    if (visible) next.delete(key); else next.add(key);
    this.hidden.set(next);
    const storage = this.storage();
    if (storage) write(storage + ":hidden", JSON.stringify([...next]));
  }

  protected async refresh(accountId: string): Promise<void> {
    const connectionId = this.connection.connected()?.id;
    if (connectionId === undefined) return;
    if (this.loads()[accountId]?.kind !== "loaded") this.loads.update(all => ({...all, [accountId]: {kind: "loading"}}));
    let next: Load;
    try {
      next = {kind: "loaded", snapshot: await invoke<Snapshot>("todo_snapshot", {connectionId, accountId})};
    } catch (error) {
      next = {kind: "failed", error: String(error)};
    }
    if (this.connection.connected()?.id === connectionId) this.loads.update(all => ({...all, [accountId]: next}));
  }

  protected refreshAll(): void {
    for (const account of this.inView()) void this.refresh(account.id);
  }

  /** One intent to the Account that holds the object; a per-item refusal is the server's answer, shown as is. */
  protected async change(accountId: string, change: Change, done?: string): Promise<boolean> {
    const connectionId = this.connection.connected()?.id;
    if (connectionId === undefined || this.busy()) return false;
    this.busy.set(true);
    try {
      const outcome = await invoke<Outcome>("todo_change", {connectionId, accountId, change});
      const refused = refusal(outcome);
      this.snackBar.open(refused ? `The server refused this change (${refused})` : (done ?? "Saved"), undefined, {duration: refused ? 6000 : 2000});
      return !refused;
    } catch (error) {
      this.snackBar.open(`Could not reach the server: ${error}. The change may or may not have been applied.`, undefined, {duration: 8000});
      return false;
    } finally {
      this.busy.set(false);
      await this.refresh(accountId);
    }
  }

  protected async addTodo(item: BoardList, input: HTMLInputElement): Promise<void> {
    const title = input.value.trim();
    if (!title) return;
    if (await this.change(item.accountId, {kind: "createTodo", listId: item.list.id, title}, "Added")) input.value = "";
  }

  protected compose(): void {
    this.target.set(newListTarget(this.scope(), this.accounts()));
    this.composing.set(true);
  }

  protected async addList(input: HTMLInputElement): Promise<void> {
    const name = input.value.trim();
    const target = this.target();
    if (!name || !target) return;
    if (await this.change(target, {kind: "createList", name}, "List created")) { input.value = ""; this.composing.set(false); }
  }

  protected readonly countIn = (accountId: string) => this.lists().filter(item => item.accountId === accountId).length;

  protected readonly accountName = (id: string) => {
    const account: Account | undefined = this.accounts().find(item => item.id === id);
    return account?.name || id;
  };
}
