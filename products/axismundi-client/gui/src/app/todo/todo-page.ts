import { Component, computed, effect, inject, linkedSignal, signal, untracked } from "@angular/core";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatCheckbox } from "@angular/material/checkbox";
import { MatFormField, MatLabel } from "@angular/material/form-field";
import { MatIcon } from "@angular/material/icon";
import { MatInput } from "@angular/material/input";
import { MatOption, MatSelect } from "@angular/material/select";
import { MatSnackBar } from "@angular/material/snack-bar";
import { MatTooltip } from "@angular/material/tooltip";
import { invoke } from "@tauri-apps/api/core";
import { ConnectionService } from "../connection.service";
import { access, accessLabel, type Change, type Outcome, refusal, type Snapshot, TODO, type TodoList, todosIn } from "./todo-model";

type Load = {kind: "idle"} | {kind: "loading"} | {kind: "loaded"; snapshot: Snapshot} | {kind: "failed"; error: string};

@Component({
  imports: [MatButton, MatCheckbox, MatFormField, MatIcon, MatIconButton, MatInput, MatLabel, MatOption, MatSelect, MatTooltip],
  templateUrl: "./todo-page.html",
  styleUrl: "./todo-page.css",
})
export class TodoPage {
  private readonly connection = inject(ConnectionService);
  private readonly snackBar = inject(MatSnackBar);

  /** Only Accounts whose accountCapabilities carry Todo; whether to show the screen is the Session's call. */
  protected readonly accounts = computed(() => this.connection.accounts().filter(account => account.capabilities.includes(TODO)));
  protected readonly accountId = linkedSignal(() => {
    const accounts = this.accounts();
    const primary = this.connection.connected()?.jmap_primary_accounts?.[TODO];
    return (accounts.find(account => account.id === primary) ?? accounts.find(account => account.isPersonal) ?? accounts[0])?.id ?? null;
  });
  protected readonly load = signal<Load>({kind: "idle"});
  protected readonly busy = signal(false);
  protected readonly access = access;
  protected readonly accessLabel = accessLabel;
  protected readonly todosIn = todosIn;

  constructor() {
    effect(() => {
      const accountId = this.accountId();
      const connectionId = this.connection.connected()?.id;
      untracked(() => void this.refresh(connectionId, accountId));
    });
  }

  protected async refresh(connectionId = this.connection.connected()?.id, accountId = this.accountId()): Promise<void> {
    if (connectionId === undefined || !accountId) { this.load.set({kind: "idle"}); return; }
    if (this.load().kind !== "loaded") this.load.set({kind: "loading"});
    try {
      const snapshot = await invoke<Snapshot>("todo_snapshot", {connectionId, accountId});
      if (accountId === this.accountId()) this.load.set({kind: "loaded", snapshot});
    } catch (error) {
      if (accountId === this.accountId()) this.load.set({kind: "failed", error: String(error)});
    }
  }

  /** Sends one intent; a per-item refusal is the server's answer and is shown, never hidden. */
  protected async change(change: Change, done?: string): Promise<boolean> {
    const connectionId = this.connection.connected()?.id;
    const accountId = this.accountId();
    if (connectionId === undefined || !accountId || this.busy()) return false;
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
      await this.refresh();
    }
  }

  protected async addTodo(list: TodoList, input: HTMLInputElement): Promise<void> {
    const title = input.value.trim();
    if (!title) return;
    if (await this.change({kind: "createTodo", listId: list.id, title}, "Added")) input.value = "";
  }

  protected async addList(input: HTMLInputElement): Promise<void> {
    const name = input.value.trim();
    if (!name) return;
    if (await this.change({kind: "createList", name}, "List created")) input.value = "";
  }

  protected readonly accountName = (id: string) => this.accounts().find(account => account.id === id)?.name || id;
  protected readonly writable = computed(() => {
    const account = this.accounts().find(item => item.id === this.accountId());
    return !!account && !account.isReadOnly;
  });
}
