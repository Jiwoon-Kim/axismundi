import { afterNextRender, Component, computed, DestroyRef, Directive, effect, ElementRef, inject, signal, TemplateRef, untracked, viewChild } from "@angular/core";
import { NgTemplateOutlet } from "@angular/common";
import { BreakpointObserver } from "@angular/cdk/layout";
import { toSignal } from "@angular/core/rxjs-interop";
import { firstValueFrom, map } from "rxjs";
import { MatButton, MatIconButton } from "@angular/material/button";
import { MatCheckbox } from "@angular/material/checkbox";
import { MatDialog, MatDialogActions, MatDialogClose, MatDialogContent, MatDialogTitle } from "@angular/material/dialog";
import { MatFormField, MatLabel, MatPrefix } from "@angular/material/form-field";
import { MatIcon } from "@angular/material/icon";
import { MatInput } from "@angular/material/input";
import { MatMenu, MatMenuItem, MatMenuTrigger } from "@angular/material/menu";
import { MatOption, MatSelect } from "@angular/material/select";
import { MatSnackBar } from "@angular/material/snack-bar";
import { MatSidenav, MatSidenavContainer, MatSidenavContent } from "@angular/material/sidenav";
import { MatTooltip } from "@angular/material/tooltip";
import { invoke } from "@tauri-apps/api/core";
import { type Account, ConnectionService } from "../connection.service";
import { EXPANDED, Scaffold } from "../shell/scaffold";
import { access, accessLabel, applyChange, type Change, type Outcome, refusal, type Snapshot, TODO, type Todo, type TodoList, todoRows } from "./todo-model";
import { listKey, newListTarget, partition, storageKey } from "./todo-scope";

type Load = {kind: "loading"} | {kind: "loaded"; snapshot: Snapshot} | {kind: "failed"; error: string};
/** A list on the board, always carried with the Account that holds it. */
interface BoardList {key: string; accountId: string; list: TodoList; todos: Todo[]}

const read = (key: string) => { try { return localStorage.getItem(key); } catch { return null; } };
const write = (key: string, value: string) => { try { localStorage.setItem(key, value); } catch { /* this run only */ } };
type PendingChange = {accountId: string; change: Change; key: string};

/** Focuses an input that appears in place (add row, inline edit); the `autofocus` attribute only works on page load. */
@Directive({selector: "[focusOnShow]"})
class FocusOnShow {
  constructor() {
    const element = inject<ElementRef<HTMLInputElement>>(ElementRef).nativeElement;
    afterNextRender(() => element.focus());
  }
}

@Component({
  imports: [FocusOnShow, MatButton, MatCheckbox, MatDialogActions, MatDialogClose, MatDialogContent, MatDialogTitle, MatFormField, MatIcon, MatIconButton, MatInput, MatLabel, MatPrefix, MatMenu, MatMenuItem, MatMenuTrigger, MatOption, MatSelect, MatSidenav, MatSidenavContainer, MatSidenavContent, MatTooltip, NgTemplateOutlet],
  templateUrl: "./todo-page.html",
  styleUrl: "./todo-page.css",
})
export class TodoPage {
  private readonly connection = inject(ConnectionService);
  private readonly snackBar = inject(MatSnackBar);
  private readonly dialog = inject(MatDialog);
  private readonly deleteDialog = viewChild.required<TemplateRef<unknown>>("deleteDialog");
  private readonly createDialog = viewChild.required<TemplateRef<unknown>>("createDialog");
  private readonly listDialog = viewChild.required<TemplateRef<unknown>>("listDialog");
  private readonly scaffold = inject(Scaffold);
  private readonly appBarLeading = viewChild<TemplateRef<unknown>>("appBarLeading");
  protected readonly expanded = toSignal(inject(BreakpointObserver).observe(EXPANDED).pipe(map(state => state.matches)), {requireSync: true});
  protected readonly drawer = signal(false);

  /** Accounts whose accountCapabilities carry Todo; the Session decides, not the app. */
  protected readonly accounts = computed(() => this.connection.accounts().filter(account => account.capabilities.includes(TODO)));
  private readonly storage = computed(() => {
    const connected = this.connection.connected();
    return connected ? storageKey(connected) : null;
  });
  protected readonly loads = signal<Record<string, Load>>({});
  protected readonly hidden = signal<ReadonlySet<string>>(new Set());
  private readonly changes = signal<PendingChange[]>([]);
  private sequence = 0;
  private generation = 0;
  protected readonly editing = signal<string | null>(null);
  protected readonly listEdits = signal<string | null>(null);
  protected readonly listCreation = computed(() => this.changes().some(entry => entry.change.kind === "createList"));
  protected readonly active = (accountId: string, kind: "todo" | "list", id: string) =>
    this.changes().some(entry => entry.key === JSON.stringify([accountId, kind, id]));
  protected readonly todoKey = (item: BoardList, todo: Todo) => listKey(item.accountId, todo.id);
  protected readonly rows = todoRows;
  protected readonly completedCount = (rows: ReturnType<typeof todoRows>) => rows.filter(row => row.completed && row.todo.done).length;
  protected readonly childEditor = signal<string | null>(null);
  protected readonly target = signal<string | null>(null);
  protected readonly access = access;
  protected readonly accessLabel = accessLabel;

  /** Panel sections: the user's own Accounts, then the rest under "Shared with me". */
  protected readonly sections = computed(() => partition(this.accounts()));
  /** Every readable list, keyed by Account and list id; own lists first. */
  protected readonly lists = computed<BoardList[]>(() => [...this.sections().mine, ...this.sections().shared].flatMap(account => {
    const load = this.loads()[account.id];
    if (load?.kind !== "loaded") return [];
    const snapshot = this.changes().reduce((state, entry) =>
      entry.accountId === account.id && !["createList", "destroyList", "destroyTodo"].includes(entry.change.kind)
        ? applyChange(state, entry.change, entry.key) : state, load.snapshot);
    return snapshot.lists.map(list => ({key: listKey(account.id, list.id), accountId: account.id, list,
      todos: snapshot.todos.filter(todo => todo.todoListId === list.id)}));
  }));
  protected readonly shown = computed(() => this.lists().filter(item => !this.hidden().has(item.key)));
  protected readonly pending = computed(() => this.accounts().filter(account => this.loads()[account.id]?.kind === "loading"));
  protected readonly failures = computed(() => this.accounts().flatMap(account => {
    const load = this.loads()[account.id];
    return load?.kind === "failed" ? [{account, error: load.error}] : [];
  }));

  constructor() {
    effect(() => this.scaffold.appBar.set({leading: this.appBarLeading() ?? null, search: null}));
    inject(DestroyRef).onDestroy(() => this.scaffold.appBar.set(null));
    // The connection or its Accounts changed: reload every Todo Account.
    effect(() => {
      const accounts = this.accounts();
      const key = this.storage();
      untracked(() => {
        this.generation++;
        this.changes.set([]);
        this.editing.set(null);
        this.listEdits.set(null);
        this.childEditor.set(null);
        this.hidden.set(new Set(JSON.parse((key && read(key + ":hidden")) || "[]") as string[]));
        this.loads.set({});
        for (const account of accounts) void this.refresh(account.id);
      });
    });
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
    const generation = this.generation;
    const baseline = this.loads()[accountId];
    if (this.loads()[accountId]?.kind !== "loaded") this.loads.update(all => ({...all, [accountId]: {kind: "loading"}}));
    const started = this.loads()[accountId];
    let next: Load;
    try {
      next = {kind: "loaded", snapshot: await invoke<Snapshot>("todo_snapshot", {connectionId, accountId})};
    } catch (error) {
      next = {kind: "failed", error: String(error)};
    }
    if (this.generation === generation && this.connection.connected()?.id === connectionId
      && this.loads()[accountId] === (baseline?.kind === "loaded" ? baseline : started)) {
      this.loads.update(all => ({...all, [accountId]: next}));
    }
  }

  protected refreshAll(): void {
    for (const account of this.accounts()) void this.refresh(account.id);
  }

  /** One intent to the Account that holds the object; a per-item refusal is the server's answer, shown as is. */
  protected async change(accountId: string, change: Change, done?: string): Promise<boolean> {
    const connectionId = this.connection.connected()?.id;
    if (connectionId === undefined || this.loads()[accountId]?.kind !== "loaded") return false;
    const generation = this.generation;
    const key = "id" in change ? JSON.stringify([accountId, change.kind.endsWith("List") ? "list" : "todo", change.id])
      : change.kind === "createSubTodo" ? JSON.stringify([accountId, "todo", change.parentId])
      : JSON.stringify([accountId, "new", ++this.sequence]);
    if (this.changes().some(entry => entry.key === key)) return false;
    const entry = {accountId, change, key};
    this.changes.update(all => [...all, entry]);
    try {
      const outcome = await invoke<Outcome>("todo_change", {connectionId, accountId, change});
      if (generation !== this.generation) return false;
      const refused = refusal(outcome);
      if (outcome.kind === "applied") this.loads.update(all => {
        const load = all[accountId];
        return load?.kind === "loaded"
          ? {...all, [accountId]: {kind: "loaded", snapshot: applyChange(load.snapshot, change, outcome.id)}} : all;
      });
      this.snackBar.open(refused ? `The server refused this change (${refused})` : (done ?? "Saved"), undefined, {duration: refused ? 6000 : 2000});
      return !refused;
    } catch (error) {
      if (generation === this.generation) {
        this.snackBar.open(`Could not reach the server: ${error}. The change may or may not have been applied.`, undefined, {duration: 8000});
        void this.refresh(accountId);
      }
      return false;
    } finally {
      this.changes.update(all => all.filter(pending => pending !== entry));
    }
  }

  protected async addTodo(item: BoardList, input: HTMLInputElement): Promise<void> {
    const title = input.value.trim();
    if (!title) return;
    input.value = "";
    if (!(await this.change(item.accountId, {kind: "createTodo", listId: item.list.id, title}, "Added")) && !input.value) input.value = title;
  }

  protected pendingTodo(item: BoardList, todo: Todo): boolean {
    return this.active(item.accountId, "todo", todo.id) || this.changes().some(entry => entry.key === todo.id);
  }

  protected async addChild(item: BoardList, parent: Todo, input: HTMLInputElement): Promise<void> {
    const title = input.value.trim();
    if (!title) return;
    if (await this.change(item.accountId, {kind: "createSubTodo", listId: item.list.id, parentId: parent.id, title}, "Added")) {
      input.value = "";
      this.childEditor.set(null);
    }
  }

  protected rename(item: BoardList, value: string, todo?: Todo): void {
    const title = value.trim();
    if (todo) this.editing.set(null); else this.listEdits.set(null);
    if (!title || title === (todo ? todo.title : item.list.name)) return;
    void this.change(item.accountId, todo ? {kind: "renameTodo", id: todo.id, title}
      : {kind: "renameList", id: item.list.id, name: title});
  }

  protected async remove(item: BoardList, todo?: Todo): Promise<void> {
    const generation = this.generation;
    const name = todo?.title ?? item.list.name;
    const confirmed = await firstValueFrom(this.dialog.open(this.deleteDialog(), {data: {name, list: !todo}, autoFocus: "first-tabbable"}).afterClosed());
    if (!confirmed || generation !== this.generation) return;
    void this.change(item.accountId, todo ? {kind: "destroyTodo", id: todo.id}
      : {kind: "destroyList", id: item.list.id}, "Deleted");
  }

  /** Lists a new todo can go to: writable ones, own first. */
  protected readonly writableLists = computed(() => this.lists().filter(item => item.list.myRights.mayWrite));
  /** Accounts a new list can go to. */
  protected readonly writableAccounts = computed(() => this.accounts().filter(account => !account.isReadOnly));

  /** Create: a todo in a list the user picks in the dialog (the first shown writable list to start). */
  protected openCreate(): void {
    this.drawer.set(false);
    const first = this.writableLists().find(item => !this.hidden().has(item.key)) ?? this.writableLists()[0];
    this.target.set(first?.key ?? null);
    this.dialog.open(this.createDialog(), {autoFocus: "first-tabbable", width: "min(560px, 92vw)"});
  }

  protected async createTodo(input: HTMLInputElement): Promise<void> {
    const title = input.value.trim();
    const item = this.lists().find(list => list.key === this.target());
    if (!title || !item) return;
    this.dialog.closeAll();
    await this.change(item.accountId, {kind: "createTodo", listId: item.list.id, title}, "Added");
  }

  /** New list: the target Account is shown and changeable; preselected only by newListTarget's rule. */
  protected openCreateList(): void {
    this.drawer.set(false);
    this.target.set(newListTarget(this.accounts(), this.connection.connected()?.jmap_primary_accounts?.[TODO]));
    this.dialog.open(this.listDialog(), {autoFocus: "first-tabbable", width: "min(480px, 92vw)"});
  }

  protected async addList(input: HTMLInputElement): Promise<void> {
    const name = input.value.trim();
    const target = this.target();
    if (!name || !target) return;
    this.dialog.closeAll();
    await this.change(target, {kind: "createList", name}, "List created");
  }

  /** The card whose "Add a todo" row is open. */
  protected readonly adding = signal<string | null>(null);
  protected readonly folded = signal<ReadonlySet<string>>(new Set());
  protected fold(section: string): void {
    const next = new Set(this.folded());
    if (next.has(section)) next.delete(section); else next.add(section);
    this.folded.set(next);
  }

  protected readonly listsIn = (accountId: string) => this.lists().filter(item => item.accountId === accountId);

  protected readonly isPersonal = (id: string) => this.accounts().find(item => item.id === id)?.isPersonal ?? false;

  protected readonly accountName = (id: string) => {
    const account: Account | undefined = this.accounts().find(item => item.id === id);
    return account?.name || id;
  };
}
