// The RFC example Todo capability: the shapes the Tauri commands return and how they read.
// Angular-free so `node --test` checks them against todo.fixture.json.

/** NON-STANDARD: the RFC 8620 / RFC 9670 example capability, served literally. Not JMAP Tasks. */
export const TODO = "urn:com.example:jmap:todo";

export interface Rights { mayRead: boolean; mayWrite: boolean; mayAdmin: boolean }
export interface TodoList { id: string; name: string; isSubscribed: boolean; myRights: Rights; sharedWith: number | null }
export interface Todo { id: string; todoListId: string; title: string; done: boolean }
export interface Snapshot { accountId: string; lists: TodoList[]; todos: Todo[]; listState: string; todoState: string }

export type Change =
  | {kind: "createList"; name: string}
  | {kind: "renameList"; id: string; name: string}
  | {kind: "destroyList"; id: string}
  | {kind: "createTodo"; listId: string; title: string}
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

/** A refusal in words: the server's type always, its description when it sent one. */
export function refusal(outcome: Outcome): string | null {
  if (outcome.kind === "applied") return null;
  return outcome.description ? `${outcome.errorType}: ${outcome.description}` : outcome.errorType;
}
