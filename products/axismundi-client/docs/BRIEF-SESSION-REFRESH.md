# Brief — JMAP Session 새로고침 (2026-12-12, Codex용)

읽을 것: [DESIGN-SERVICES-AND-ACCOUNTS.md](DESIGN-SERVICES-AND-ACCOUNTS.md) §5, `gui/AGENTS.md`.

## 왜

연결할 때 받은 Session을 연결이 끝날 때까지 쓴다. 그래서 연결한 **뒤에** 생긴 공유가 보이지 않는다.
측정(2026-12-12, 로컬 Stalwart `https://localhost:18881`): alice가 "alice folder"를 admin에게 공유했다.
Bulwark는 admin 화면에 "Shared with me › alice folder"를 바로 보였다. 우리 개발 창의 admin 연결은 Session
`state: d5af8fb9`에 Account `b` 하나만 들고 있어서, Files의 "Shared with me"(2a46071)에 아무것도 나오지
않았다. 같은 공유를 공유 뒤에 연결한 alice 쪽에서는 보였다. 화면 코드는 맞고, Session이 오래된 것이다.

## 지금 구조 (읽고 시작할 곳)

- `core/src/jmap/session.rs` — `Client::session_document()`가 Session과 원문 JSON을 함께 준다.
- `core/src/jmap/request.rs:87` — 응답의 `sessionState`는 이미 파싱돼 `session_state: Option<String>`에 있다.
  아무도 읽지 않는다.
- `gui/src-tauri/src/connection.rs` `connect_server()`(1515행 근처) — Session을 한 번 받아 서비스별로 복사한다:
  `Active.mail`(Mail 캐시가 Session을 소유), `contacts`, `files_session`, `todo_session`, 그리고 GUI로 가는
  `Connected.jmap`·`jmap_primary_accounts`·`jmap_document`.
- GUI: `ConnectionService.connected()`·`accounts()`가 위 요약을 읽는다. Files·Todo·Contacts는 각자
  `accounts()`에서 capability로 거른다.

## 순서 — 단계마다 커밋

### 1. 수동 새로고침 (먼저)

- Tauri 명령 `jmap_session_refresh(connection_id)`: Session을 다시 받고(같은 origin 확인 유지), `Active`의 서비스별
  Session과 `Connected` 요약을 **연결을 끊지 않고** 바꾼 뒤 새 요약을 돌려준다.
  - Mail 캐시는 Session을 소유한다. Account가 사라졌거나 Mail Account가 바뀐 경우의 처리를 정하고 적는다
    (사라진 Account의 캐시는 표시에서 빼고, 지우지는 않는다 — 다시 공유되면 되살아나야 한다).
  - 서비스 Session이 새로 생기거나(`todo_session`이 None→Some) 사라지는 경우를 모두 처리한다.
- GUI: Settings의 연결 화면에 "Refresh session" 버튼. 결과를 `ConnectionService`에 반영하면 rail(서비스
  메뉴)과 각 화면의 Account 목록이 신호로 따라 바뀐다. 바뀐 것을 snackbar로 짧게(예: "1 Account added").
- 열린 화면이 보던 Account가 사라지면 그 화면은 홈으로 돌아간다(Files `?account=`가 무효 → My files, 이미
  그렇게 동작하는지 확인).

**합격(실제 창):** admin 연결을 유지한 채 Refresh → Files "Shared with me"에 alice folder가 나타남. alice가 공유를
회수 → Refresh → 사라지고, 그 폴더를 열고 있었다면 My files로 돌아감. 재로그인 없음.

구현: 승인한 Session 주소로 다시 읽고, 같은 출처의 API인지 확인한 뒤 연결 ID를 유지한 채
서비스별 Session을 교체한다. Mail과 Contacts의 API 주소가 같으면 열린 캐시를 재사용한다.
주소가 바뀌면 새 주소에 해당하는 캐시를 열되 기존 캐시를 삭제하지 않는다. 화면에서 제거된 Mail
Account는 캐시 읽기 명령으로도 열 수 없다. 새로고침에 실패하면 이전 Session을 유지한다.

검증(2026-12-13, 실제 창, Opus): admin 연결 유지 상태에서 alice가 Bulwark로 공유 → 새로고침 후 Account `b,c`,
Files "Shared with me › alice folder". alice가 회수 → 그 Account를 열어 둔 채(`?account=c`) 새로고침 → Account `b`,
화면은 My files로 돌아가고 Shared with me 구역이 사라짐. 회수 뒤 Session `state`는 공유 전과 같은 `d5af8fb9`로
돌아왔다 — Stalwart의 state도 내용 기준 값으로 보인다(2단계 측정의 첫 관측).

### 2. `sessionState` 비교로 자동 갱신 (측정 뒤)

- 먼저 **측정**: 공유 부여·회수 때 API 응답의 `sessionState`가 실제로 바뀌는가 — Stalwart와 WordPress JMAP
  (Todo 활성화, TodoList `shareWith`) 각각. 결과를 이 문서에 적는다. 안 바뀌는 서버가 있으면 그 서버는 수동만.
- 구현: 모든 JMAP 응답 경로에서 `session_state`를 들고 있는 Session의 `state`와 비교한다. 다르면 1의 새로고침을
  **한 번만** 돌린다(같은 값으로 겹친 요청은 합친다, 새로고침 중 다시 다른 값이 오면 끝난 뒤 한 번 더).
  GUI에는 이벤트(`jmap-session-changed`)로 알리고 `ConnectionService`가 다시 읽는다.
- 요청을 보내지 않는 동안의 변경은 비교로 못 잡는다 — 수동 버튼을 남긴다. EventSource(§7.3)는 그다음 별도 작업.

## 하지 말 것

- 앱 바의 JMAP accounts 메뉴는 건드리지 않는다. Mail이 아직 쓴다(Mail을 서비스 안 구조로 옮길 때 같이 뺀다).
- Account 위임과 객체 공유를 최상위 항목 개수 같은 데이터 모양으로 추측하지 않는다. 서버가 관계를 내보내기
  전까지는 접근 가능한 항목만 보인다.
- `src-tauri` 수정은 소유자의 개발 창을 재빌드·재시작시킨다. 시작 전에 소유자에게 말할 것.

## 참고 — Bulwark에서 본 것 (2026-12-12)

Bulwark의 앱 바(왼쪽 아래 아바타)는 **사용자 Session 전환**이다(Alice / System administrator, Add account,
Sign out). JMAP Account 전환이 아니다. 공유받은 Account는 각 서비스 안에서 보인다 — Mail은 "Shared › alice@example.org"
아래 그 Account의 메일함 트리, Files는 "Shared with me" 아래 공유 폴더. 우리 앱 바도 결국 연결(=로그인 Session)
전환과 AP Actor만 남고, JMAP Account는 서비스 안으로 간다(DESIGN-SERVICES-AND-ACCOUNTS §0).
