/** Mirrors core `activitypub::likes::LikeState`: this client's own record of one Actor's Like of one Object. */
export type LikeState =
  | {state: "unknown"}
  | {state: "liking"}
  | {state: "liked"; like: string | null}
  | {state: "unliking"; like: string}
  | {state: "unliked"};

/**
 * Whether pressing the button now sends an Undo. A Like or Unlike whose result is not known is pressed again to repeat
 * the same request (the server recognises its Idempotency-Key), so "liking" still likes and "unliking" still undoes.
 */
export function likePressed(state: LikeState | null): boolean {
  return state?.state === "liked" || state?.state === "unliking";
}

/** The button's text and the note beside it. "unknown" is not "not liked": a Like made elsewhere is not recorded here. */
export function likeLabel(state: LikeState | null): {label: string; note: string | null; canUndo: boolean} {
  switch (state?.state) {
    case "liking": return {label: "Like", note: "Sent; the result is not known yet. Press again to resend.", canUndo: false};
    case "liked": return state.like
      ? {label: "Liked", note: null, canUndo: true}
      : {label: "Liked", note: "The server did not say which Activity this Like is, so it cannot be undone here.", canUndo: false};
    case "unliking": return {label: "Liked", note: "Unlike sent; the result is not known yet. Press again to resend.", canUndo: true};
    default: return {label: "Like", note: null, canUndo: false};
  }
}
