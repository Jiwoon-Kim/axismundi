# 설계 — 서비스 내비게이션과 서비스별 Account 범위 (2026-12-12)

상태: 설계. 첫 적용은 Todo(보드 + Account 범위)이며 아직 구현 전이다.
`gui/AGENTS.md`의 "앱 바 Account 메뉴가 JMAP Account 선택을 맡는다" 규칙은 **Todo에서 이 설계를
먼저 적용해 본 뒤** 바꾼다. 그 전까지 다른 화면은 지금 규칙대로 둔다.

## 1. 내비게이션은 서비스 목록이다

rail은 URN 목록이 아니라 **앱이 화면을 제공하는 서비스** 목록이다. URN은 그 서비스를 열 수
있는지 판단하는 데만 쓴다.

- 서비스마다 **대표 URN** 하나를 선언한다. Session의 어느 Account든 그 URN을 `accountCapabilities`에
  가지고, 앱에 그 화면이 있으면 메뉴가 나온다(지금 `ConnectionService.supports()`와 같은 판정).
- `core`·`blob`·`quota`·`websocket`·`principals` 같은 기반 URN은 메뉴가 되지 않는다.
- 앱에 화면이 없는 URN(벤더 확장 포함)은 메뉴에 넣지 않고 Settings의 Capabilities 표에
  "Not in app"으로만 보인다.

| 서비스 | 대표 URN | 서비스 안에서 쓰는 다른 URN |
|---|---|---|
| Mail | `urn:ietf:params:jmap:mail` | `submission`(보내기), `vacationresponse`, `mdn`, `sieve` |
| Contacts | `urn:ietf:params:jmap:contacts` | — |
| Calendar | `urn:ietf:params:jmap:calendars` | — |
| Files | `urn:ietf:params:jmap:filenode` | — |
| Todo | `urn:com.example:jmap:todo` | `principals`(공유 대상) |

JMAP Tasks(`urn:ietf:params:jmap:tasks`)를 별도 서비스로 둘지 Calendar 안에 둘지는 Calendar를 만들 때 정한다.
Todo(RFC 예제)는 데이터 모델이 달라 별도 서비스다.

## 2. capability는 진입, 권한은 동작

- 대표 URN = 화면에 들어갈 수 있는가.
- 다른 URN = 그 기능 하나가 있는가. **`submission`이 없으면 메일을 보낼 수 없을 뿐, Mail 전체가 읽기
  전용이 되는 것이 아니다.** 읽음 표시·이동·삭제는 각각의 권한(`Mailbox.myRights` 등)을 따른다.
- 객체·컨테이너별 동작은 그 객체의 `myRights`가 정한다. Todo도 capability는 진입, `TodoList.myRights`는
  목록별 편집·삭제를 정한다. 실제 허용은 서버가 최종 판정하고, 클라이언트는 항목별 결과를 그대로 보인다.
- Account 수준 생성(예: 남의 Account에 목록 만들기)은 지금 Session에 판단 근거가 없다. 서버 권한
  슬라이스가 그 권한을 capability 속성으로 내보내면 버튼을 맞춘다(그 전엔 서버 거절을 보인다).

## 3. Account 범위는 서비스 안에서 고른다

RFC 8620 §2의 `primaryAccounts`는 capability마다 기본 Account를 따로 가리킨다. 기본 Account가 서비스마다
다를 수 있으므로, 앱 바에서 JMAP Account 하나를 골라 모든 서비스에 적용하는 구조는 맞지 않는다
(지금 앱 바 기본값이 Mail primary로 정해지는 것이 그 증상).

- 범위 선택은 **서비스마다 따로 기억**한다.
- **`primaryAccounts`는 초기 선택일 뿐 필수값이 아니다.** primary가 없어도 지원하는 Account가 있으면
  메뉴는 열린다. 초기 범위를 고르는 순서:
  1. 이 서비스에서 이전에 고른 범위가 지금도 유효하면 유지
  2. 아니면 `primaryAccounts[대표 URN]`
  3. 둘 다 없으면 **서비스가 정한 기본 보기**
- 서비스별 기본 보기:
  - Todo: **전체 보기**(내 목록과 공유받은 목록을 한 보드에 — Google Tasks "모든 할 일")
  - Calendar: 전체를 겹쳐 보기
  - Mail: primary 하나(통합 받은편지함은 선택)
  - Files: **Account 하나**(합치기보다 하나씩 보는 쪽이 자연스럽다)
- 합쳐 보기에서의 쓰기 대상: 기존 객체는 그 객체가 있는 Account. 새로 만들 때는 대상 Account를 정하는데,
  기본은 primary, 없으면 개인 Account, 그것도 없으면 사용자에게 고르게 한다.

ActivityPub Actor 선택은 성격이 다르다. JMAP Account는 **어디의 데이터를 보는가**(범위)이고,
AP Actor는 **누구로 행동하는가**(정체성)다. Actor 선택은 앱 바에 남는다.

## 4. Todo 레이아웃 — 컬렉션 보드

Material 3 표준 레이아웃(list-detail · supporting pane · feed) 밖의 형태다. 이름은 **컬렉션 보드**로 쓴다.

- 컨테이너(목록) 카드들을 열로 놓는다.
- 어떤 카드를 보일지는 내비게이션 쪽 체크박스로 정한다(Google Tasks의 목록 체크박스, WordPress
  대시보드의 Screen Options와 같은 역할).
- 항목 세부는 대화상자나 시트로 연다.
- Microsoft To Do식 한 목록 보기는 체크된 목록이 하나인 경우로 접힌다(별도 레이아웃이 아니다).

Calendar의 Task를 만들게 되면 이 레이아웃을 따른다.

## 5. Session이 바뀌었을 때

- 서버의 Session `state`는 Session 전체 내용의 해시다(WordPress JMAP `modules/rfc8620/session.php`). Todo
  활성화·공유 부여·회수로 Account나 capability가 바뀌면 값이 바뀌어야 한다. **구현 전에 실제로 바뀌는지
  측정한다.**
- 모든 API 응답의 `sessionState`(RFC 8620 §3.4)를 들고 있는 Session의 `state`와 비교해, 다르면 Session을
  다시 읽는다. 연결은 유지하고 Account 목록과 메뉴만 갱신한다.
- 다른 JMAP 요청을 보내지 않는 동안에는 비교할 값이 없다(예: 아직 Todo 메뉴가 없는 사용자가 권한을
  받는 경우). 그래서 Settings에 **Session 새로고침**도 둔다.
- EventSource(§7.3)는 이 흐름을 검증한 뒤 별도로 본다. WordPress에서는 열린 스트림마다 PHP 워커를
  잡으므로 `closeafter=state` + ping의 짧은 연결을 스테이징에서 실측한 뒤 정한다.

## 6. 서버에 바라는 것

서버(axismundi-jmap)가 capability마다 `primaryAccounts`를 채우면 초기 선택이 좋아진다. 다만 위 §3대로
클라이언트는 그것 없이도 동작해야 한다. 2026-12-12 측정: wp-env admin Session의 `primaryAccounts`는 `{}`.
