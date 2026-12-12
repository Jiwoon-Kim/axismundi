// The RFC example Todo capability: the shapes the Tauri commands return and how they read.
// Angular-free so `node --test` checks them against todo.fixture.json.

/** NON-STANDARD: the RFC 8620 / RFC 9670 example capability, served literally. Not JMAP Tasks. */
export const TODO = "urn:com.example:jmap:todo";

export interface Rights { mayRead: boolean; mayWrite: boolean; mayAdmin: boolean }
export interface TodoList { id: string; name: string; isSubscribed: boolean; myRights: Rights; sharedWith: number | null }
export interface Todo { id: string; todoListId: string; title: string; done: boolean; subTodoIds: string[] }
export interface Snapshot { accountId: string; lists: TodoList[]; todos: Todo[]; listState: string; todoState: string }

export type Change =
  | {kind: "createList"; name: string}
  | {kind: "renameList"; id: string; name: string}
  | {kind: "destroyList"; id: string}
  | {kind: "createTodo"; listId: string; title: string}
  | {kind: "createSubTodo"; listId: string; parentId: string; title: string}
  | {kind: "renameTodo"; id: string; title: string}
  | {kind: "setDone"; id: string; done: boolean}
  | {kind: "destroyTodo"; id: string};

export type Outcome =
  | {kind: "applied"; id: string}
  | {kind: "rejected"; id: string; errorType: string; description: string | null};

/** What the rights say this user may do; the server still decides every write. */
export function access(list: TodoList): "owner" | "edit" | "read" {
  if (list.myRights.mayAdmin) return "owner";
  return list.myRights.mayWrite ? "edit" : "read";
}

export const accessLabel = {owner: "Full access", edit: "Can edit", read: "Read only"} as const;

export function todosIn(snapshot: Snapshot, listId: string): Todo[] {
  return snapshot.todos.filter(todo => todo.todoListId === listId);
}

/** Apply one intent without replacing unrelated objects from the same Account. */
export function applyChange(snapshot: Snapshot, change: Change, createdId: string): Snapshot {
  const {lists, todos} = snapshot;
  switch (change.kind) {
    case "createList": return lists.some(list => list.id === createdId) ? snapshot : {...snapshot, lists: [...lists, {id: createdId, name: change.name, isSubscribed: true,
      myRights: {mayRead: true, mayWrite: true, mayAdmin: true}, sharedWith: null}]};
    case "renameList": return {...snapshot, lists: lists.map(list => list.id === change.id ? {...list, name: change.name} : list)};
    case "destroyList": return {...snapshot, lists: lists.filter(list => list.id !== change.id), todos: todos.filter(todo => todo.todoListId !== change.id)};
    case "createTodo":
    case "createSubTodo": {
      const next = todos.some(todo => todo.id === createdId) ? todos
        : [...todos, {id: createdId, todoListId: change.listId, title: change.title, done: false, subTodoIds: []}];
      if (change.kind === "createTodo") return next === todos ? snapshot : {...snapshot, todos: next};
      return {...snapshot, todos: next.map(todo => todo.id === change.parentId && !todo.subTodoIds.includes(createdId)
        ? {...todo, subTodoIds: [...todo.subTodoIds, createdId]} : todo)};
    }
    case "renameTodo": return {...snapshot, todos: todos.map(todo => todo.id === change.id ? {...todo, title: change.title} : todo)};
    case "setDone": return {...snapshot, todos: todos.map(todo => todo.id === change.id ? {...todo, done: change.done} : todo)};
    case "destroyTodo": return {...snapshot, todos: todos.filter(todo => todo.id !== change.id).map(todo =>
      todo.subTodoIds.includes(change.id) ? {...todo, subTodoIds: todo.subTodoIds.filter(id => id !== change.id)} : todo)};
  }
}

export function todoRows(todos: Todo[]): {todo: Todo; depth: number; completed: boolean}[] {
  const items = new Map(todos.map(todo => [todo.id, todo]));
  const children = new Set(todos.flatMap(todo => todo.subTodoIds));
  const visited = new Set<string>();
  const rows: {todo: Todo; depth: number; completed: boolean}[] = [];
  const visit = (root: Todo) => {
    const stack = [{todo: root, depth: 0}];
    while (stack.length) {
      const {todo, depth} = stack.pop()!;
      if (visited.has(todo.id)) continue;
      visited.add(todo.id);
      rows.push({todo, depth, completed: root.done});
      for (const id of [...todo.subTodoIds].reverse()) {
        const child = items.get(id);
        if (child) stack.push({todo: child, depth: depth + 1});
      }
    }
  };
  todos.filter(todo => !children.has(todo.id)).forEach(visit);
  todos.forEach(visit);
  return rows;
}

/** A refusal in words: the server's type always, its description when it sent one. */
export function refusal(outcome: Outcome): string | null {
  if (outcome.kind === "applied") return null;
  return outcome.description ? `${outcome.errorType}: ${outcome.description}` : outcome.errorType;
}
