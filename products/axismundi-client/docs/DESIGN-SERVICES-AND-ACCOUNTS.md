# 설계 — 서비스 내비게이션과 서비스별 Account 범위 (2026-12-12)

상태: 원칙(§0)은 확정, 첫 적용은 Todo(81d6d75, 보드 + Account 범위). Mail·Files·Contacts는 아직
앱 바 JMAP Account를 따르며, 각 화면을 손볼 때 §3대로 옮긴다. `gui/AGENTS.md` 규칙은 §0에 맞춰 바꿨다.

## 0. 원칙 — 범위와 정체성은 다른 선택이다 (소유자 2026-12-12)

앱 바 계정 메뉴에 섞여 있던 두 선택은 성격이 다르다.

| | JMAP Account | ActivityPub Actor |
|---|---|---|
| 무엇을 고르나 | **어디의 데이터를 보는가**(범위) | **누구로 행동하는가**(정체성) |
| 목록에 오는 것 | 내 Account + **공유받은** Account | **내가 행동할 수 있는** Actor(개인·관리) — 공유받아 읽기만 하는 Actor는 없다 |
| 쓰임 | 서비스 화면이 읽고 쓰는 Account | 어느 Actor의 outbox에 POST하는가, 어느 Actor의 `proxyUrl`로 탐색하는가 |
| primary의 뜻 | 공유 Account가 섞이므로 보통 **`isPersonal` Account** | 모든 Actor가 primary에 가깝다 — 하나를 골라 그 자격으로 행동 |
| 자리 | **서비스 안**(서비스마다 범위가 다르다, §3) | **앱 바**(모든 화면에서 같은 정체성) |

따라서 JMAP Account 선택은 앱 바에서 서비스 안으로 옮기고, Actor 선택은 앱 바에 둔다. 같은 인증을
공유해도 두 선택은 서로 독립이다.

권한도 같은 구분을 따른다(WordPress에 빗대면, §2):

- **사용자·Account 단위 권한** = WP의 역할 capability(`publish_posts`처럼 "이 사용자가 할 수 있는 동작").
  Stalwart의 역할 `enabledPermissions`·`disabledPermissions`, 우리 Account 역할([DESIGN-ACCOUNT-ENTITLEMENTS.md](../../wordpress/plugins/axismundi-jmap/docs/DESIGN-ACCOUNT-ENTITLEMENTS.md))이 이 층이다.
- **객체 단위 권한** = WP의 meta capability(`edit_post`를 글 하나에 대해 판정). JMAP의 `myRights`
  (`Mailbox`·`TodoList`·`FileNode`)가 이 층이다.
- 둘 다 있어야 동작한다. 클라이언트는 capability로 진입을, `myRights`로 버튼을 정하고, 최종 판정은 서버다.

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

## 3. Account는 서비스 안에서 보인다 — 전환 상자가 아니라 패널의 구역으로

RFC 8620 §2의 `primaryAccounts`는 capability마다 기본 Account를 따로 가리킨다. 기본 Account가 서비스마다
다를 수 있으므로, 앱 바에서 JMAP Account 하나를 골라 모든 서비스에 적용하는 구조는 맞지 않는다
(지금 앱 바 기본값이 Mail primary로 정해지는 것이 그 증상).

**Account를 선택 상자로 전환하지 않는다**(소유자 2026-12-12, Todo 첫 구현의 "Show: All Accounts / 각 Account"
선택 상자를 되돌림). 참고한 화면은 모두 같은 모양이다 — Bulwark Files "My files / Shared with me",
Google Calendar "내 캘린더 / 다른 캘린더", Google Drive "내 드라이브 / 공유 문서함".

- 서비스의 내비게이션 패널에 **내 것(`isPersonal`) 구역**을 먼저, **"Shared with me" 구역**을 다음에 둔다.
  공유 Account의 컨테이너는 그 구역에 놓고 "Shared by {Account 이름}"을 붙인다(툴팁·카드 부제).
- **`isPersonal:false`가 곧 "Shared with me"는 아니다**(Codex 2026-12-12). 객체만 공유받은 Account는 그 컨테이너만
  "Shared with me"에 놓고, Account 자체를 위임받은 경우(relation=delegate)는 **그 Account 이름의 별도 구역**
  (작업 공간)으로 보인다. 어느 쪽이든 원래 `accountId`와 권한은 유지한다. "Shared by …"는 **실제 공유자를 알 때만**
  쓴다(지금은 Account 이름을 쓰는데, 객체 공유에서는 그 Account의 소유자가 공유자다). 지금 Session에는 둘을 가를
  신호가 없다 — RFC 8620·9670 어디에도 없으므로 서버가 relation을 Account 속성(vendor capability 속성)으로
  내보낼지 entitlement 구현 때 정하고, 그 전까지 Todo는 비개인 Account를 모두 "Shared with me"에 둔다.
- 무엇을 보일지는 Account가 아니라 **컨테이너별 체크박스**(Calendar·Tasks)나 트리 위치(Files)로 정한다.
  체크 상태는 연결마다 기억한다.
- **`primaryAccounts`는 초기 위치·새 컨테이너의 기본 대상일 뿐 필수값이 아니다.** primary가 없어도 지원하는
  Account가 있으면 메뉴는 열린다.
- 서비스별:
  - Todo: 모든 목록이 한 보드에, 패널은 "My lists / Shared with me"(81d6d75 뒤 수정).
  - Calendar: 같은 구조로 겹쳐 보기.
  - Mail: 내 Account의 메일함 트리, 공유 메일함은 "Shared with me" 구역.
  - Files: primary(보통 `isPersonal`) Account의 FileNode 트리가 "My files", 공유받은 Account의 폴더는
    "Shared with me" 아래 공유 폴더로 들어간다.
- 쓰기 대상: 기존 객체는 그 객체가 있는 Account. 새 컨테이너는 대상 Account를 화면에 보이고 바꿀 수 있게
  한다 — 기본값은 쓰기 가능한 primary, 없으면 하나뿐인 내 Account, 그것도 아니면 미리 고르지 않는다.

ActivityPub Actor 선택은 §0대로 앱 바에 남는다.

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
서버 규칙은 [DESIGN-ACCOUNT-ENTITLEMENTS.md](../../wordpress/plugins/axismundi-jmap/docs/DESIGN-ACCOUNT-ENTITLEMENTS.md)
§4: 개인 Account가 하나면 그것, 둘 이상이면 원래 있던 것이 기본이고 User Session 프로필(edit)에서 바꾼다.
