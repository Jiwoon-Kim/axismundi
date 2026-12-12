# Brief — Todo 보드 손질과 RFC 예제 전체 지원 (2026-12-12, Codex용)

> **상태 (2026-12-12): 동결.** A(조작감)·B(`subTodoIds`·`Todo/queryChanges`) 완료, 레이아웃은 보드형 작업 앱의
> 측정값으로 다시 짰다(패널 256px·32px 알약 줄·366px 카드·원형 체크·행 ⋮ 메뉴, Create·Create new list 대화상자).
> Todo는 Files·Contacts·Calendar로 가져갈 구조(서비스 안 Account 범위, My/Shared with me, 항목 단위 쓰기)를
> 증명하는 자리였고 그 목적은 끝났다. **C(공유 편집 UI)는 보류.** 백로그: 다른 목록으로 옮기기(같은 Account는
> `todoListId`, 다른 Account는 `Todo/copy` — 둘 다 서버 지원, 클라이언트 Rust 명령 추가 필요), 제목의 `#태그`를
> `keywords`로 저장·칩 표시(`hasKeyword` 필터는 서버에 있음), 패널 긴 이름 말줄임표. 메모·본문은 예제에 없어
> 넣지 않는다 — 제대로 된 할 일은 JMAP Tasks(Calendar)에서. `sessionState` 자동 갱신은 별도 작업.

읽을 것: [DESIGN-SERVICES-AND-ACCOUNTS.md](DESIGN-SERVICES-AND-ACCOUNTS.md)(범위·보드),
[BRIEF-TODO-SET-SHARING.md](BRIEF-TODO-SET-SHARING.md)(공유 모델·소유자 함정),
서버 `products/wordpress/plugins/axismundi-jmap/docs/TODO-POC.md`.

현재 코드: `core/src/jmap/todo.rs`, `gui/src-tauri/src/todo.rs`, `gui/src/app/todo/`
(커밋 56dac2f, 81d6d75). 보드·Account 범위·`accountId + listId` 키는 이미 있다.

## 0. 원칙 (소유자 결정 2026-12-12)

- `urn:com.example:jmap:todo`는 **RFC 예제를 문자 그대로** 지원한다. 예제에 있는 속성·메서드는
  **가능한 한 전부** 지원하고, 예제에 없는 것은 이 URI 아래에 더하지 않는다(마감일·메모·별표·순서 없음).
  품질은 기능 수가 아니라 **조작감**으로 맞춘다.
- 예외 하나: `neuralNetworkTimeEstimation`은 **지원하지 않는다**(소유자 결정 2026-12-12). 예제가 server-set 속성의
  모양을 보이려고 든 가상 속성이고, 표준 키워드도 실제 추정 API도 아니다. 구현하면 지어낸 값이나 빈 자리만 남는다.
  클라이언트가 `properties`에 이 이름을 명시하면 서버는 모르는 속성이므로 `invalidArguments`(RFC 8620 §5.1).
- 전체 보기는 표시 범위일 뿐이다. 쓰기는 항상 그 객체가 있는 Account로.
- 클라이언트 규칙은 `gui/AGENTS.md`대로: JMAP 요청은 Rust core가 만들고, GUI는 의도만 넘긴다.

## 1. 예제가 정의한 것 — 지금 지원 여부

RFC 8620 §5.7 부분은 원문을 한 번 더 대조할 것(이 표는 요약에서 옮겼다). RFC 9670 §4.1은 원문 확인.

| 항목 | 정의 | 서버 PoC | 클라이언트 |
|---|---|---|---|
| Todo `id` `title` `keywords` | — | 있음 | 있음(`keywords.done`만 씀) |
| Todo `neuralNetworkTimeEstimation` | Number(초), server-set, 예제의 가상 속성 | **지원 안 함(결정)** | 지원 안 함 |
| Todo `subTodoIds` | Id[]\|null. 같은 요청의 생성 id 참조(`#k15`) 허용 | **없음** | 없음 |
| Todo `todoListId` | 예제에 이름 없음("각 Todo는 TodoList 하나에 속한다"). PoC의 필수 연결 속성 | 있음 | 있음 |
| `Todo/query` (hasKeyword, AND/OR, sort title, position/limit) | §5.5 예제 | 있음 | 없음 |
| `Todo/queryChanges` | §5.6 예제 | **없음** | 없음 |
| `Todo/changes` `Todo/copy`(onSuccessDestroyOriginal) | §5.2·§5.4 예제 | 있음 | 없음 |
| TodoList `id` `name` `isSubscribed` `myRights` `shareWith` | RFC 9670 §4.1 | 있음 | name·myRights·shareWith 개수만 |
| TodoListRights `mayRead` `mayWrite` `mayAdmin` | mayWrite = Todo 쓰기 + **이름 변경**, mayAdmin = 공유 편집 + 목록 삭제 | 있음 | 배지·버튼 |
| Principal capability `accountId` `mayShareWith` | 이 Principal에게 목록을 공유할 수 있는가 | 있음 | 없음 |

## 2. 작업 — 세 단계, 각각 커밋

### A. 조작감 (클라이언트만) — 먼저

1. **빠른 추가와 제목 수정.** 카드 맨 위 "할 일 추가" 한 줄 → 누르면 입력. Enter로 추가 후 **포커스 유지**
   (연속 입력). 할 일 제목은 클릭해 그 자리에서 수정(Enter 저장, Esc 취소). 목록 이름도 `mayWrite`면 같은 방식.
2. **항목 단위 응답.** 체크·추가·수정은 **즉시 화면에 반영**하고 그 항목만 처리 중 표시. 서버가 거절하면
   **그 항목만 되돌리고** 사유를 보인다. 보드 전체를 잠그지 않고(지금 `busy`가 전부 끔), 쓰기마다 Account
   전체를 다시 읽지 않는다 — /set 응답(created id, `updated`의 서버 변경분)으로 반영한다.
   전송 실패(응답 모름)는 "적용됐는지 모름"으로 표시하고 그 Account만 다시 읽는다.
3. **기존 앱과 같은 조작.** 목록 패널은 Contacts의 `mat-sidenav`(넓으면 side, 좁으면 over + 앱 바 서랍 버튼,
   `contacts-page.html`/`.ts`), 새 목록은 extended FAB(Contacts "Add contact"와 같은 자리), 오류·거절은
   기존 snackbar 문구 형식. 상단 RFC 설명문은 Settings Capabilities 쪽으로 옮기고 화면에선 뺀다.
   완료 항목은 카드 아래 **"완료됨(n)"으로 접는다**. 목록 ⋮ 메뉴: 이름 바꾸기(`mayWrite`), 삭제(`mayAdmin`, 확인 대화상자).
   할 일 삭제도 확인 후 삭제. **Undo는 넣지 않는다**(서버 삭제 후 재생성은 복구가 아니다). 로딩 스켈레톤은 나중.

### B. 예제 속성 (서버 + 클라이언트)

- 서버 `modules/todo-poc`:
  - `subTodoIds`: Id[]\|null. 같은 Account의 Todo id만, 자기 자신·순환 금지(`invalidProperties`), 같은 요청의
    `#creationId` 참조 해석. 하위 Todo가 지워지면 부모의 배열에서 빠지는지(또는 그대로 두는지)를 정하고 감사로 고정.
  - `Todo/queryChanges` 등록. `/query`의 queryState와 맞물리게.
  - TODO-POC.md ③ 항목 갱신, 기존 감사(`tests/audit-todo-*`)에 단언 추가.
- 클라이언트: 하위 할 일은 부모 아래 들여 써서 보이고, 카드에서 하위 할 일 추가.

### C. 공유 편집 (서버는 이미 있음, 클라이언트)

- 목록 ⋮ → "공유"(`mayAdmin`일 때). 대상은 `Principal/get`으로 고르고, 그 Principal의 Todo capability
  `mayShareWith`가 true인 경우만. 권한은 읽기 / 편집(mayWrite) / 관리(mayAdmin) 셋.
- **소유자 Principal을 `shareWith`에 넣지 않는다**(RFC 9670 MUST NOT, 서버가 거부하는 게 정상).
- `isSubscribed`: RFC 9670에서 "이 목록을 보고 싶은가"라는 사용자 의사다. 보드의 목록 체크박스(지금 localStorage)를
  이것으로 바꿀지는 **열린 문제** — 지금 서버는 구독한 목록이 없으면 공유 Account를 Session에서 빼서, 체크를
  모두 풀면 다시 켤 길이 사라진다. 서버가 "읽을 수 있는 목록이 있으면 Session에 둔다"로 바뀌기 전까지는
  체크박스는 로컬 표시로 두고, `isSubscribed`는 별도 토글(예: ⋮ 메뉴 "내 목록에서 숨기기")로 둔다.

## 3. 합격 기준 — 실제 창에서 (디버그 포트로 붙어 확인, 창은 소유자 것)

- A: 같은 카드에 **할 일 세 개를 연속으로 추가**(Enter, 포커스 유지) → **하나 완료**(즉시 반영, 그 항목만 처리 중)
  → 완료됨(1)으로 접힘 → 제목 하나를 제자리에서 수정 → **읽기 전용 공유 목록은 편집 컨트롤이 없음**.
  읽기 전용 목록에 쓰기를 IPC로 직접 보내면 그 항목만 되돌아가고 `forbidden`이 보인다. 다른 카드는 그동안 계속 조작 가능.
- B: `subTodoIds`를 `#creationId`로 만든 요청이 한 번에 성공, 순환은 거부.
  `properties: ["neuralNetworkTimeEstimation"]`은 `invalidArguments`. `Todo/queryChanges`가 `/query`와 같은 queryState로 동작.
- C: 다른 사용자에게 읽기로 공유 → 그 사용자 화면에서 Read only. 소유자 Principal 추가 시 서버 거부가 화면에 보임.
- 테스트: `cargo test`(core·src-tauri, fixture 갱신), `node --test "gui/src/**/*.spec.ts"`, `npm --prefix gui run build`,
  서버 `python tools/wp-env/run_audits.py run --audit audit-todo-*.php`.

wp-env에 확인용 데이터가 있다: 사용자 `todo-share-demo`(Account a628)가 admin(a2)에게 읽기 전용·편집 가능 목록을
하나씩 공유. admin Session에 a2·a4·a628이 Todo로 나온다.
