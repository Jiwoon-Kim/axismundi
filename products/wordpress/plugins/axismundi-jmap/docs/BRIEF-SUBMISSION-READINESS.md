# BRIEF: JMAP core wp.org 제출 준비 — 공개 계약 점검 · 푸시 · 감사 회귀 (Codex용)

2026-12-15. 결정 소유자, 작성 Opus. 선행: Plugin Check 정리 `8eb1d7e`(코드 ERROR 39→7).

## 0. 결정 (다시 묻지 말 것)

- 제출 순서: ① 공개 계약 확정 → ② 푸시 → ③ readme.txt·제출(별도 브리프). wp.org 심사는 스펙 완성도를 보지 않는다 — 기준은
  **첫 공개로 무엇이 굳어지나**. 기능은 업데이트로 늘리고, 계약은 제출 전에 고정한다.
- FileNode(`axismundi-jmap-filenode`)는 별도 플러그인, core 뒤에 제출.
- Todo는 `urn:com.example:jmap:todo` 그대로 출시(RFC 예제 범위만, 메모리 `jmap-todo-example-capability`).
- 이 브리프의 1절은 **조사·보고만**. 계약을 바꾸는 수정은 소유자 결정 뒤.

## 1. 공개 계약 인벤토리 (조사만)

첫 공개 뒤 바꾸면 기존 설치·클라이언트가 깨지는 것을 전부 표로: 이름, 현재 값, 어디서 정의, 바꿀 이유가 있는지.

- 플러그인 슬러그 `axismundi-jmap`, 텍스트 도메인.
- REST namespace `axismundi/jmap/v1`와 라우트(Session, API, upload, download, `eventsource`, `/todo*` 관리 경로), `/.well-known/jmap`.
- Session 객체: capability URI(`urn:ietf:params:jmap:core`·`blob`·`blob2`·`principals`·`principals:owner`·Todo), `apiUrl`·
  `downloadUrl`·`uploadUrl`·`eventSourceUrl` 템플릿 모양, `username`, Account `name` 규칙.
- **id 형식.** 특히 `accountId = 'a' . <Actor identity_id>`(`accounts.php:34`). DB 자동 증가 정수라 사이트 이전·재설치·DB 병합 때
  보존이 안 되고 Account 수를 노출한다. Actor UUID 기반 등 대안과 영향(클라이언트 캐시 키, blob 참조, Todo 데이터)을 비교해 보고.
  blobId `b` + SHA-256, Todo/TodoList id, Principal id, state 문자열 형식도 같은 표에.
- PHP 확장점: `axismundi_jmap_*` 필터·액션(`register`, `account_projection`, `blob_*`, `core_configuration`, `todo_poc_committed` …)과
  FileNode가 쓰는 provider 등록 API. FileNode가 실제로 쓰는 것만 공개 API로 남기고 나머지는 내부로 표시할 후보를 표시.
- 옵션·테이블 이름(내부지만 업그레이드 경로가 생김): `ax_jmap_*`.
- 각 항목: `유지` / `제출 전 변경 권고(이유)` / `불확실`.

## 2. 푸시 (RFC 8620 §7) — 구현

현재 Session이 `eventSourceUrl`을 광고하지만 호출하면 501(`http.php:68`). 광고한 기능이 안 되는 상태는 미구현보다 나쁘다.

- 먼저 **state 변경 원천**을 확인: Account·타입별 state가 바뀌는 지점(Todo, Blob, Principal …)에서 `StateChange`
  (`{"@type":"StateChange","changed":{accountId:{TypeName:state}}}`)를 만들 수 있는지. 없으면 그 기록부터.
- **EventSource**: `types`·`closeafter`(`state`|`no`)·`ping` 파라미터, `state`·`ping` 이벤트. PHP/WordPress 호스팅(WP.com 포함)은 긴
  연결이 워커를 붙잡고 중간에 끊길 수 있다 — 연결 최대 시간·`retry:`·`Last-Event-ID` 처리 등 **호스팅에서 안전한 형태**를 조사해
  제안하고, WP.com 스테이징에서 실제로 얼마나 버티는지 측정 계획을 함께 보고(측정 자체는 소유자 승인 뒤).
- **PushSubscription/get·set**: `deviceClientId`, `url`, `keys`, `verificationCode`, `expires`, `types`, PushVerification. 푸시 URL로
  나가는 POST는 **외부 요청**이다 — readme 고지 대상, `wp_safe_remote_post`, 실패·만료 처리. Notifications 플러그인의 push transport와
  겹치는지 확인(도메인 분리 원칙: 메모리 `axismundi-protocol-domain-isolation`).
- 범위 판단이 크면 EventSource 먼저 끝내고 PushSubscription은 보고 후 결정. 어느 쪽도 못 하면 **광고를 빼는 안**을 비교로 제시.
- 감사: StateChange 생성, EventSource 스트림(헤더·이벤트 형식·closeafter), 권한 없는 Account 타입 누설 없음.

## 3. 감사 회귀 수정 (오늘 원인 확인됨)

`audit-session`(78행 "Account 3개"), `audit-runtime`·`audit-todo-poc`("정리 뒤 기준선 보존") 실패는 **`4df7551`의 `user_register`
자동 Person 생성** 때문이다 — 감사가 `wp_insert_user()`로 만든 사용자에게 Person이 하나 더 생기고, 정리 단계가 그걸 모른다.
"변경 전 ZIP에서도 재현"은 비교 기준이 이미 그 커밋 이후였기 때문.

- 감사가 자동 생성 Person을 **픽스처로 인정**(개수 기대값 조정 또는 그 Person을 첫 Account로 사용)하고, 정리 때 지운다.
- 정리는 감사가 만든 것만(메모리 `axismundi-actors-smoke-cleanup`: user-scope 액터 일괄 삭제 금지).
- 다른 플러그인 감사 중 사용자를 만드는 것도 같은 문제가 있는지 grep(`wp_insert_user`·`wp_create_user`·`user_register`)으로 목록만 보고.
- S3 감사 실패도 원인을 같은 방식으로 분류(자격 증명 없음 등 환경 문제인지).

## 4. 남은 Plugin Check 항목

- `seems_utf8()`는 WordPress에서 폐기됨(`blob-http.php:27`) → 대체 함수로 교체(코어 최소 버전 확인).
- 남긴 7건(JSON 프로토콜 값 4, `mkdir`/`rename`/`readfile` 3)은 유지. 심사 질문이 오면 답할 **근거 문장**을 각 위치별로 한 줄씩
  보고서에 적어 둔다(코드 주석은 영어로, 이유가 이미 없으면 추가).

## 보고

1절 표, 2절 설계·구현·감사 결과(또는 범위 판단), 3절 수정 감사 결과와 다른 플러그인 목록, 4절 교체 결과. 로컬 커밋만.
