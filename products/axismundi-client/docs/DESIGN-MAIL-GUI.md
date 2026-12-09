# Design — Mail GUI 조립안

2026-11-21. 상태: **설계안**. 구현 전. 아래 "소유자 결정"만 확정이고 나머지는 제안이다.

## 소유자 결정 (2026-11-21)

```txt
클라이언트 성격   axismundi 플러그인(React)은 컴포넌트를 스펙대로 재발명하고 디자인에 투자한다.
                 클라이언트(Angular)는 디자인 투자를 최소로 한다.  Material·CDK 부품을 그대로 쓰고,
                 정말 없는 부품만 만든다.  그때만 플러그인 쪽 M3 측정값을 참고한다.
토큰            mat.theme() 의 --mat-sys-* 그대로.  플러그인의 --md-ref/--md-sys 를 이식하거나
                 연결층을 두지 않는다
도메인 전환      왼쪽 레일: ActivityPub → Mail → Contacts → Calendar, 하단 Settings
Mail 레이아웃    iCloud Mail 처럼 메일함 트리 · 메일 목록 · 메일 상세의 list-detail
```

## 레퍼런스에서 본 것 (2026-11-21 스크린샷)

| | 도메인 전환 | 메일함 | 계정 | 목록 | 상세 |
|---|---|---|---|---|---|
| Outlook(새 데스크톱) | 맨 왼쪽 앱 레일 | 즐겨찾기 + 계정별 트리 섹션 | **여러 계정을 한 트리에 동시에** 펼침 | 날짜 그룹(어제·이번 달), 2줄 행 | 오른쪽 읽기 창 |
| iCloud Mail(현재 웹) | 없음 | 시스템 메일함 → Folders | 단일 | 제목 위 "Inbox / 44 Messages", 검색은 목록 위, 3줄 행(보낸이·제목·미리보기) | 오른쪽 |
| Gmail | 앱 전환은 별도 레일 | 시스템 라벨 → 라벨 | URL 단위(`/u/0`) 한 번에 하나 | 카테고리 탭, 1줄 밀도 행 | 목록을 대체 |

가져오는 것: Outlook 의 **레일**, iCloud 의 **세 칸과 목록 머리(메일함 이름 + 개수) · 3줄 행**.
가져오지 않는 것: Outlook 의 리본(명령은 상세 툴바와 행 메뉴로), Gmail 의 카테고리 탭.

## 화면 구조

```txt
┌ app bar ───────────────────────────────────────────────── (avatar ▾) ┐
├rail┬ mailboxes ─────┬ list ───────────┬ detail ─────────────────────┤
│ AP │ Inbox      12  │ Inbox · 44      │ toolbar  reply · move…      │
│ M  │ Drafts      1  │ [search]        │ subject                     │
│ Ct │ Sent           │ ┌ sender  time ┐│ thread: message 1           │
│ Ca │ …              │ │ subject      ││         message 2 …         │
│    │ Folders        │ │ preview      ││                             │
│ ⚙  │                │ └──────────────┘│                             │
└────┴────────────────┴─────────────────┴─────────────────────────────┘
avatar 팝오버:  ActivityPub Actors (선택 1)  |  JMAP Accounts (선택 1)  — 서로 독립
```

- **셸은 상단 앱 바와 왼쪽 레일로 구성한다.** 레일은 ActivityPub, Mail, Contacts, Calendar
  순서이고 Settings는 하단에 고정한다. Inbox와 Outbox는 ActivityPub 내부의 하위 경로다.
  앱 바 오른쪽의 아바타 버튼은 Account 전환 팝오버를 연다. 내용 배치는 각 화면이 맡는다.
- **항목 노출 제안:** JMAP은 Session의 서버 capability와 해당 capability를 제공하는 Account가
  모두 있고 앱에 해당 화면이 구현된 경우에만 항목을 연다. Mail에서 선택한 Account가 Calendar를
  지원하지 않아도 같은 인증 프로필의 다른 Account가 지원한다면 Calendar를 숨기지 않는다.
  ActivityPub Inbox와 Outbox는 JMAP과 독립적으로, AP Session의 Actor와 각 컬렉션의 접근 가능 여부를
  기준으로 판단한다. 로딩·오프라인·재인증을 미지원으로 간주하지 않는다. Settings와 연결 관리는
  세션이 없어도 열 수 있게 한다.
- **인증은 공유할 수 있지만 세션과 선택은 별개다.** 공통 팝오버에서 ActivityPub Actor와
  JMAP Account를 별도 그룹으로 보여 주고, 각 선택을 독립적으로 유지한다. Actor 선택은
  ActivityPub에만, JMAP Account 선택은 Mail·Contacts·Calendar에 적용한다.
  이름이나 이메일로 연결하거나 한쪽 선택으로 다른 쪽을 전환하지 않는다.
  JMAP Session의 커스텀 `actorUri`는 제거했다(2026-11-21). GUI는 Account와 Actor를 따로 보여 준다.
  Mail Account가 바뀌면 메일함·목록·상세가 함께 바뀐다.
- **From 은 작성 화면에만 있다.** 현재 Account 의 `Identity/get` 그대로. 값은 `identityId`, 표시는
  이름 + 주소. 주소로 중복 제거하지 않는다(RFC 8621 은 email 중복을 막지 않고, fixture 에서
  `team@` 이 두 Account 에 다 있다). 다른 Account 의 Identity 와 합치지 않는다.
  메일함 트리 아래에 Account 의 주소(Identity)를 보여 주는 안은 작성·발송(EmailSubmission) GUI 때 본다
  (2026-11-22). Identity 는 메일을 담지 않으므로 트리에 두더라도 메일함이 아니라 "이 주소로 쓰기" 또는
  `to`/`from` 검색이다. 앱 바 메뉴의 JMAP 항목은 Account 다 — Stalwart 는 Account 이름에 주소를 넣어서
  Identity 처럼 보일 뿐이다.

## 창 폭별 접힘

M3 window size class 경계(compact <600 · medium <840 · expanded <1200 · large ≥1200)를 그대로 쓴다.
CDK `Breakpoints` 는 M2 구간(600/960/1280/1920)이라 쓰지 않고, 같은 수치를 `BreakpointObserver`
쿼리로 직접 준다. 수치 출처는 M3 원문(플러그인 `docs/SOURCE-M3-ADAPTIVE-LAYOUT-RAW.md`)이다.

```txt
large ≥1200      rail · mailboxes · list · detail 전부
expanded 840+    mailboxes 를 drawer(mat-sidenav mode="over")로 접는다 → rail · list · detail
medium 600+      list 와 detail 중 하나만.  detail 에서 뒤로 = list
compact <600     medium 과 같고 rail 도 drawer 안으로
```

**구현 (2026-11-21)**: 칸 개수는 위 window size class 그대로(`BreakpointObserver` 에 M3 쿼리 직접),
메일함은 `mat-sidenav` — large 에서 `side`, 그 아래 `over` + 목록 머리의 메뉴 버튼. 한 칸 모드의
상세에는 뒤로 버튼(목록 URL 로 이동). compact 에서 레일을 서랍에 넣는 것은 아직 안 했다(셸 몫).

**칸 안은 브레이크포인트 없이** — 목록 행 배치는 목록 칸 자신의 폭을 보는 container query 다(Gmail
의 "받은편지함 오른쪽" 배치가 목록이 좁아지면 1줄 행을 3줄로 바꾸는 것과 같은 축). 목록이 600px 이상이면
`보낸이 | 제목 — 미리보기 | 날짜` 한 줄, 그 미만이면 세 줄. 한 칸 모드에서 목록이 창 전체를 차지하면
저절로 한 줄이 된다. 창 폭이 아니라 칸 폭이 기준이라 칸 개수 규칙과 서로 묶이지 않는다.

각 칸의 최소 폭은 숫자를 먼저 박지 않는다. 목록 행에서 보낸이·시간·제목이 한 줄씩 읽히는 폭,
본문이 읽히는 폭을 실제 fixture 로 재서 정한다. 경계를 옮기는 근거도 그 측정이다.

## 부품 대응 (Angular Material / CDK 22.2.7, 설치본 확인)

| 자리 | 부품 | 직접 만드는 것 |
|---|---|---|
| 전체 배치 | CSS Grid + `BreakpointObserver` | 그리드 열 정의 하나. 범용 pane 라이브러리로 만들지 않는다 |
| 레일 | `mat-icon-button` + `routerLinkActive` + `matTooltip` | 세로 배치뿐. Material 에 nav rail 이 없다. 모자라면 그때 플러그인 `navigation_rail` 측정값 |
| 메일함 트리 | `mat-tree`(childrenAccessor) — `Mailbox.parentId` 로 구성, CDK tree 키보드 탐색. 미읽음 수는 `MatBadge`(large, 아이콘 위, 999+) | role 순서(inbox·drafts·sent·junk·trash·archive 먼저)와 미읽음 수. 구현 2026-11-24 — 아래 "메일함 트리" |
| 접힌 메일함 | `mat-sidenav` | — |
| 앱 바와 Account 전환 | `mat-toolbar` + 아바타 버튼 + `mat-menu` | 우측에 배치, 아바타 없으면 이니셜 또는 계정 아이콘 |
| 목록 | `cdk-virtual-scroll-viewport` + 행 선택은 `cdk/listbox` 또는 `mat-selection-list` (가상 스크롤과 같이 되는지 먼저 확인) | 3줄 행 템플릿, 미읽음 굵기 |
| 검색 | `mat-form-field` + `matInput` | — |
| 상세 | `mat-toolbar` + `mat-menu` + 스레드는 `mat-expansion-panel` 후보 | 텍스트 본문 렌더(HTML 정책 전까지 plain text) |
| 작성 | `mat-dialog` 또는 라우트, From 은 `mat-select` | — |
| 상태 | `mat-progress-bar`, `mat-snack-bar` | 빈·로딩·오류·미캐시·오프라인 구분 문구(`gui/AGENTS.md`) |

## 라우트와 키

```txt
/activitypub                               레일의 ActivityPub 진입
/activitypub/inbox                          ActivityPub Inbox
/activitypub/outbox                        ActivityPub Outbox 진입
/mail                                     Mail 진입
/contacts                                 Contacts 진입
/calendar                                 Calendar 진입
/settings                                 Settings 진입

/mail/:profile/:account/:mailbox            목록
/mail/:profile/:account/:mailbox/:email     상세 (thread 는 email 에서 Thread/get)
```

- `:profile` 은 인증 프로필. 캐시 경계가 (인증 프로필, 서비스, accountId)라서 URL 도 같은 키를 든다.
  `Account.name` 은 라벨이라 URL 에 쓰지 않는다.
- 현재 GUI 의 `/mail?mailbox=<id>&email=<id>` 는 선택된 연결과 JMAP Account 를 전제로 하는 내부 경로다.
  별도 창이나 앱 재시작 뒤에도 같은 메일을 열어야 한다면, 링크에 **저장된 인증 프로필 키 + JMAP accountId + Email id** 를
  명시한다. 실행 중에만 유효한 연결 번호, 로그인 문자열, 발신 Identity 는 이 키를 대신하지 않는다.
- `mailbox` 는 돌아갈 목록의 문맥이지 메일의 식별자가 아니다. 여러 메일함에 속한 메일은 어느 목록에서 열든 같은
  메일이고, 검색 결과에서 열면 메일함 문맥 자체가 없을 수 있다. 위 상세 경로의 모양은 별도 창을 구현할 때 확정한다.
- 한 칸 모드의 뒤로 가기는 라우터 history 로 detail → list. 선택 상태를 URL 밖에 두지 않는다.

## 먼저 필요한 것 — Tauri 명령

현재 `src-tauri` 명령은 discover/connect/actor/outbox 뿐이고 Mail 은 하나도 없다. GUI 는 JMAP 을
직접 만들지 않으므로(`gui/AGENTS.md`), 코어에 이미 있는 Mail 기능을 이름 있는 명령으로 노출하는 것이
첫 작업이다: Session 의 Account 목록, 메일함(+changes), 목록 페이지(+queryChanges), Thread·본문,
키워드 변경, Identity, 제출, 실시간 구독. 명령 이름과 반환 형태는 구현 때 코어 API 에서 정한다.

## 미결

- **JMAP 쿼리를 GUI 에 투영**(2026-11-27, Contacts 와 같은 원칙 — 서버 지원 여부가 아니라 RFC 8621 기준). 코어 지원과 GUI
  화면은 별개로 본다.
  - `Email/query`: 목록의 고급 검색·정렬. §4.4.1 필터(`before`/`after`·`minSize`/`maxSize`·`hasKeyword`/`notKeyword`·스레드
    키워드 3개·`hasAttachment`·`from`/`to`/`cc`/`bcc`/`subject`/`body`/`header` 등)와 §4.4.2 정렬(`receivedAt` MUST,
    `size`·`from`·`to`·`subject`·`sentAt`·키워드 정렬). 서버 순서를 유지하고 로컬로 다시 정렬하지 않는다. **캐시 창과
    `queryChanges` 는 필터+정렬 조합별로 구분**해야 한다(지금 목록 캐시는 `{inMailbox}` + `receivedAt` 내림차순 고정에
    묶여 있음). `collapseThreads` 는 스레드 보기 결정과 함께.
  - `Mailbox/query`: 기본 트리는 지금처럼 `Mailbox/get` 전체. 구독 여부·이름으로 메일함 찾기가 필요해질 때
    `isSubscribed`·`name` 등으로.
  - `EmailSubmission/query`: 메일 검색에 섞지 않는다. 예약·발송 대기(`undoStatus: pending`) 목록 화면이 생길 때 그 화면의 쿼리.
  - 공용화 범위: 코어의 `Filter`·`FilterOperator`(AND/OR/NOT)·`Comparator` 와 GUI 검색 뷰·칩 부품만 공유하고, 필드 목록·
    타입·칩 결합 규칙은 도메인별로 둔다(Contacts 의 주소록 다중 선택 OR 을 메일 다중 입력에 그대로 쓰지 않는다).
  - 순서: Contacts 지시 5 마무리 → 쿼리 타입·칩 공용화(`jmap/query.rs`, `shell/`) → 메일 `Email/query` 조건 검색·정렬.
- 계정 안 A(동시 트리)·통합 받은편지함 — 한 번에 하나(앱 바 팝오버)를 써 본 뒤.

## 쓰기 — 읽음·별표부터 (2026-11-22)

```txt
반영 시점    서버가 확인한 뒤.  낙관적 갱신 없음, 오프라인 큐 없음
패치         keywords/$seen · keywords/$flagged 한 키만 (RFC 8621 §4.6) — 다른 클라이언트가 붙인 키워드 보존
실패 판정    HTTP 200 안의 notUpdated 도 실패.  화면은 그대로, 이유는 스낵바로 한 번
응답 유실    전송 오류·5xx 면 다시 보내지 않는다.  Email/get 이 메일을 돌려주고 keywords 가 원하는 상태일 때만 성공.
             notFound 나 조회 실패는 "결과 모름" 오류 (해제였어도 성공으로 치지 않는다)
확인 후 조회 실패  Email/set 이 확인했으면 쓰기는 성공.  조회만 실패한 것이라 캐시는 그대로 두고 동기화로 다시 읽는다
처리 중      그 메일의 그 버튼만 잠근다.  목록·읽기 창은 계속 쓴다
성공 뒤      목록(mail_sync — 변경분과 메일함 미읽음 수)과 읽기 창을 다시 읽는다
메일 열기     열면 읽음 (2026-11-24 변경, 소유자 결정 — 이전엔 "누를 때만").  한 번 열 때 한 번, 그 메일의 본문이
              도착한 뒤, 서버 키워드로 안 읽음이 확인된 경우만(null 은 그대로), 읽음 쓰기가 결과 모름이면 안 함.
              재조회·changed 로 다시 읽혀도, 열어 둔 채 Mark as unread 를 눌러도 다시 덮지 않는다.
              선택 모드의 선택·포커스 이동은 열기가 아니다.  지연 읽음(N초 뒤)·끄기 설정은 나중
```

코어 `mail::set_keywords` · `cache::set_keywords`, Tauri `mail_set_keywords`, GUI `MailActions` · `mail-updates.ts` (2026-11-23 이동과 함께 `mail::update`·`MailWriter`·`mail_check` 로 일반화).
단건도 id 하나짜리 일괄이다 — 경로가 하나라 규칙도 하나다. 목록 행에는 별표, 읽기 창에는 읽음/안 읽음·별표.
목록 행은 Gmail 배치: 별표는 앞쪽 고정 열(꺼짐은 외곽선), 읽음 토글은 마우스를 올리거나 포커스가 들어오면 날짜
자리에 뜬다(hover 없는 기기는 항상 보임). 응답의 `unread`·`flagged` 는 키워드를 받지 않았거나 낡았으면 `null` 이다.

### 일괄 (2026-11-23)

```txt
분할       건수(Email/set 은 maxObjectsInSet, Email/get 은 maxObjectsInGet)와 바이트(maxSizeRequest) 둘 다로 채워
           나눈다.  혼자서도 바이트를 넘는 id 는 보내지 않고 TooLarge(적용 안 됨).  중복 id 는 한 번.
           조회 전용 mail_check 도 같은 분할, 넘치는 id 가 있으면 조회 전체 실패(잠금 유지)
id 별 판정  updated → 확인.  notUpdated · 메서드 오류 → 거부(아무것도 적용 안 됨, RFC 8620 §3.6.2·§5.3)
           요청 수준 문제·4xx → 실패(서버가 처리 안 함).  전송 오류·5xx·읽을 수 없는 응답·updated 와
           notUpdated 둘 다에 없는 id → 응답 유실 → 되읽어 판정 (확인 / 그대로 / 모름)
결과 세 갈래 (GUI)  confirmed · notApplied(다시 보내도 안전) · unknown(읽기 전엔 다시 보내지 않음)
캐시       되읽은 것만 들어간다.  캐시 저장이 실패해도 결과는 서버 기준이라 그대로, 확인된 id 는 "되읽기 안 됨"
Err        Account·Core 한도 같은 전제 조건뿐.  보낸 뒤의 일은 전부 id 별 결과로
결과 모름 잠금 (GUI, MailWriter)
           unknown 인 (연결, Account, 메일, 키워드) 는 쓰기 금지.  누르면 mail_check(조회 전용)가 돈다.
           조회가 그 키워드를 보여 주거나 메일이 없어졌을 때만 해제.  조회 실패 = 잠금 유지.
           쓰기 IPC 자체가 실패해도 결과 모름.  목록 재조회(changed)는 확인이 아니다 — 진행 중이거나 실패했을 수 있다
화면 값    서버가 확인한 값(확인된 쓰기, 조회 결과)은 MailWriter 가 도장과 함께 보관하고, 그 도장 이후에 로드를
           시작한 뷰가 도착하기 전까지 뷰 값 앞에 선다(shown).  잠금 해제와 값 보관은 같은 동기 단계 — 쓰기가
           허용되는 순간 화면은 이미 확인된 값을 보인다.  잠긴 버튼은 "Check status"(조회)로 보이고 누르기 전에 말한다
```

회귀: 코어 스크립트 서버 테스트 열하나(단건 여덟 + 분할·중복·부분 거부, 메서드 오류, 보고 누락 id) — 모두
`Email/set` 이 id 마다 한 번만 갔는지 본다. 가드 다섯(보고 누락 신뢰, 메서드 오류를 유실로, 중복 제거,
notFound 를 해제로, 되읽기 실패를 쓰기 실패로)은 각각 되돌리면 테스트가 깨지는 것을 확인했다. Tauri 는 다섯
결과 → 세 갈래 접기와 원격 응답 본문 비노출을 fixture 로 고정, `settle()` spec 이 그 fixture 를 읽는다.
`MailWriter` spec 여섯이 "모름 → 조회 실패 → 다시 눌러도 쓰기 IPC 없음" 을 포함해 잠금을 고정하고, 가드
다섯(잠긴 id 쓰기, 조회 실패 시 해제, null 키워드를 확인으로, 쓰기 요청 실패를 잠그지 않음, 키워드 무시)은
각각 되돌리면 spec 이 깨진다. 화면 값 spec 둘("조회는 됐는데 목록이 아직 안 바뀜 → 확인된 값이 토글 방향을
정함", "확인된 쓰기는 즉시 보이고 이후 로드가 다시 이김")과 가드 셋(값 없이 잠금 해제, 이후 로드 무시, 확인된
쓰기 미보관)도 같다.

선택 UI (2026-11-23, 브리프에서 바뀐 것): 체크박스는 선택 모드에서만(iCloud Mail 의 Select) — 평소 목록에
체크박스 열이 없다. 머리줄의 Select 로 들어가고 ← 나 Esc 로 나온다. 선택 모드에서 행 클릭은 열기가 아니라 선택.
머리줄 1행 = ← · 개수 · 네 동작(목록 폭 440px 미만이면 ⋮ 메뉴로 접힘, M3 toolbar), 2행 = Select all(행 체크박스와
같은 열). 체크박스 밀도 32px(행 버튼과 같음). 앱 셸(앱 바·레일)은 선택 모드에서도 그대로.

### 메일함 트리 (2026-11-24)

`mat-sidenav` 안에 `mat-tree`. M3 문서 사이트(m3.material.io, Angular 13.4)도 메뉴를 `role="tree"` 로 직접 만든다 —
CDK tree 가 같은 ARIA 패턴을 구현하므로 그대로 쓴다. 다른 점: M3 의 부모는 펼침 전용이지만 우리 메일함은 부모도 열 수 있는 메일함.

```txt
행          아이콘(+MatBadge 미읽음) · 이름 · 끝에 ▾/▴ (arrow_drop_down/up, 소유자 결정: 앞이 아니라 뒤).
            들여쓰기 16px + 20px×level (matTreeNodePadding 은 루트를 0 으로 덮어써서 쓰지 않음)
동작        클릭·Enter = 그 메일함 열기 (CDK activation 은 Enter/Space 만, 클릭은 포커스만이라 둘 다 묶음).
            ▾/▴ 클릭·→/← = 펼치기만.  화살표 버튼은 tabindex=-1·aria-hidden — 포커스는 treeitem 하나
배지        M3 badge 는 아이콘 위.  badge 는 aria-hidden 이라 이름에 ", N unread" 를 숨은 글자로
정렬        role 순서 → sortOrder → 이름.  모르는 role 은 나열된 role 뒤, role 없음 앞
보이지 않는 부모  바로 위 부모가 안 보일 때만 그 메일함을 최상단으로 — 그 아래 보이는 계층은 유지.  순환은
            자기에게 돌아오는 메일함만 최상단 (무한 루프·누락 없음)
펼침        expansionKey·trackBy = [연결, Account, 메일함 id] — 재로드에도 유지, 다른 Account 의 같은 id 로 안 샘.
            열린 메일함의 조상은 자동 펼침
포커스 함정  메일함을 바꾸면 목록 resource 의 params 가 바뀌어 로드 중엔 값이 없다 → 메일함 목록이 비며 트리 행이
            전부 재생성 → 포커스가 BODY 로.  같은 연결·Account 안에서는 이전 메일함 목록을 linkedSignal 로 유지.
            WebView2 원격 디버깅(WEBVIEW2_ADDITIONAL_BROWSER_ARGUMENTS=--remote-debugging-port=9222)으로
            CDP Input 이벤트를 보내 재현·확인했다 (창의 devtools 를 볼 수 없을 때의 측정 경로)
```

### 이동 · 휴지통 (2026-11-23)

본질은 `mailboxIds` 변경이고 "휴지통으로" 는 그 위의 UX 다. Email 이 바뀔 수 있는 건 keywords 와 mailboxIds
뿐이라(RFC 8621 §4) 쓰기 경로는 하나 — 코어 `mail::update(Change)`, 결과 판정·분할·응답 유실 규칙은 위 "일괄" 그대로.

```txt
Change      Keyword{keyword,on}   keywords/<k> 패치
            Move{from,to}         mailboxIds/<from>: null + mailboxIds/<to>: true.  다른 소속은 유지
            OnlyIn{to,out_of}     out_of 의 각 메일함 null + to: true, 패치 하나.  나열 안 한 소속은 건드리지 않는다
                                  (메일에 없는 소속의 null 도 Stalwart 1.1.0 이 받는다 — 실측).  mailboxIds 통째 교체는
                                  쓰지 않는다: 공유 Account 에서 이 로그인이 못 보는 소속까지 지우라는 요청이 되므로
층          코어·캐시는 role 을 모른다.  cache::move_emails(from, to, exclusive) — exclusive 면 캐시에 있는 그 Account
            메일함 중 mayRemoveItems ≠ false 전부가 out_of.  어느 목적지가 exclusive 인지는 GUI 정책
            (mail-moves.ts exclusiveMove).  AS2 Move{origin,target} 처럼 이동은 두 컬렉션 사이의 소속 변경이고,
            "휴지통으로" 는 그 위의 UX
정책 (GUI)  목적지 role 이 trash · junk → exclusive: 이 로그인이 보는 소속을 전부 빼고 넣는다.  Stalwart 는
            Trash/Junk 에 하나라도 속한 메일에 DeletedAt 을 찍고 보관기간(기본 30일, DataRetention
            expungeTrashAfter) 뒤 메일 째 destroy 한다 — 다른 메일함 소속까지 (1.1.0 소스
            crates/email/src/message/{index/mod.rs,delete.rs}).  Project 에 남겨 두면 거기서도 나중에 몰래 사라진다.
            Move to… 에서 Trash·Junk 를 골라도 같은 동작.  공유 Account 의 숨은 소속은 서버 소유자의 보관 정책 몫
            그 밖 → 일반 Move.  휴지통에서 복원도 이것 — 목적지는 사용자가 고른다(원래 위치는 서버에 남지 않는다)
키워드      이동은 mailboxIds 만.  Sent 로 옮겨도 재발송 아님, Drafts 로 옮겨도 $draft 아님
목적지      그 Account 의 다른 메일함 중 mayAddItems ≠ false — role 로 거르지 않음 (Sent·Drafts·Junk·role 없음·
            모르는 role).  출발 메일함 mayRemoveItems = false 면 이동 전체 비활성.  권한 null 은 "없음" 아님
공유 Account JMAP 에 Account 간 이동은 없다.  Trash 가 공유되지 않았으면 Move to Trash 비활성 + 이유.
            mayRemoveItems 에 영구삭제(IMAP te)가 들어 있어도 destroy 로 대신하지 않는다
잠금        결과 모름이면 그 메일의 모든 이동이 잠긴다(aspect "mailboxes", 키워드 잠금과 별개).  조회(mail_check)가
            mailboxIds 를 보여 주거나 메일이 없어졌을 때만 해제
화면 값     확인된 이동은 MailWriter 가 {in: to, out: from} 으로 보관(exclusive 도 같음 — 권한 없거나 캐시에 없던
            소속이 서버에 남을 수 있어 "전체 소속" 이라 단정하지 않는다) → 목록에서 즉시 빠지고
            다음 로드가 다시 이긴다.  조회 결과는 전체 소속(complete).  열려 있던 메일이 나가면 목록으로 돌아간다
            (Gmail).  이동에만 — 일괄 읽음·별표는 읽기 창을 닫지 않는다.  응답이 오기 전에 연결·Account·메일함이
            바뀌었으면 그 응답으로 화면을 닫거나 선택을 건드리지 않는다
UI          툴바 Move to Trash(휴지통 안에선 없음) + Move to…(메일함 메뉴, 좁으면 ⋮ 안의 하위 메뉴).
            행 hover 동작에 휴지통.  읽기 창에 Move to Trash · Move to…
안 함       Undo(보내기 전 취소 ≠ 서버 되돌리기, 실패 조건이 다름), 영구삭제(서버가 보관기간 뒤 비움),
            Report spam($junk 키워드 + Junk 로 이동을 묶는 별도 동작), 전체보관함 보기(메일함 없는 Email/query),
            Add to…(소속 추가) · Remove from…(이 소속만 빼기, 마지막 소속은 불가) — 같은 Change 위에 나중에.
            Account 간 복사는 Email/copy(독립 사본)라 별개
```

실측 (로컬 Stalwart 1.1.0, alice): Inbox+Probe 메일 → `{trash}` 교체 → Trash 만 → `trash→sent` 패치 → Sent 만,
마지막 소속 제거와 빈 `mailboxIds` 는 둘 다 `invalidProperties` ("Message has to belong to at least one
mailbox"), 키워드 불변. OnlyIn 패치(소속 아닌 메일함의 null 포함)도 `updated` → Trash 만. 같은 흐름을
`core/tests/mail_cache_stalwart.rs` `mail_cache_move_to_trash_and_back` (ignored, 자기 메일함 둘과 메일 하나를
만들고 지움)가 `cache::move_emails` 로 고정한다. 코어 단위 테스트 여덟, 가드 다섯(Move 출발지 잔존 무시, OnlyIn 나열
소속 잔존 무시, OnlyIn 이 안 나열한 소속까지 따짐, 목적지를 null 로 덮음, 같은 메일함 이동 허용)은 각각 되돌리면
깨진다. GUI spec: `mail-updates.spec.ts` 이동 여섯, `mail-moves.spec.ts` 목적지·권한·공유 Account·exclusive 여섯,
`mail-detail.spec.ts` 열면 읽음 조건 하나.

다음: 실시간 목록 갱신(코어 `websocket.rs` push 를 GUI 에 연결) → 작성·전송과 OS 수신 알림.

## 원격 바이트 — 언제 가져오고, 남기는가 (2026-11-21)

가져오는 시점과 기기에 남기는 것은 별개 설정이다(Gmail 도 외부 이미지 표시와 오프라인 저장을 따로 둔다).

```txt
JMAP 첨부 blob        동기화는 이름·크기·blobId 만.  바이트는 열기·저장 때 Rust 가 연결된 메일
                      서버에서 받는다.  디스크 캐시는 옵션 — 용량 한도와 비우기.
                      "다른 이름으로 저장" 한 파일은 캐시가 아니다
                      바이트를 통째로 IPC 로 넘기지 않는다.  큰 파일은 Rust 가 파일로 직접 쓴다
                      저장 구조 (2026-11-23, 미구현) 는 아래 "바이트 원장"
```

**바이트 원장 — 레코드는 계정별, 바이트는 서버별 하나 (2026-11-23 결정, 미구현).** ActivityPub 이 객체를
원장에 한 번 두고 Actor 의 inbox·outbox·sharedInbox 컬렉션이 그것을 가리키는 것과 같은 층 구조다. SMTP 도
`DATA` 한 번에 `RCPT TO` 여럿이고, Stalwart 는 그 원문을 blob 하나로 두고 Account 마다 Email 레코드를 만든다
(1.1.0 소스와 로컬 데이터로 확인). 클라이언트 캐시도 같은 모양으로 짓는다:

```txt
바이트      첨부·원문 바이트는 내용 해시(sha-256, 받은 바이트로 직접 계산)로 한 번만 저장
            묶는 키로 Message-ID 를 쓰지 않는다(누구나 같은 값을 붙일 수 있다).  서버 blobId 를 해석하지
            않는다(RFC 8620 에서 불투명 — Stalwart blobId 앞부분이 해시인 건 그 서버 사정)
범위        서버(apiUrl 오리진)마다 원장 하나.  클라이언트는 여러 서버에 붙으므로 서버를 넘어 섞지 않는다.
            같은 서버 안에서는 로그인·Account 가 달라도 공유 — 같은 해시면 같은 바이트이고, 그 바이트를
            받을 권한은 각 참조가 이미 증명했다
참조        (로그인, Account, Email, blobId) → 해시.  레코드와 읽음·별표·mailboxIds 는 지금처럼 계정별
            (DESIGN-JMAP-CLIENT.md §2 "다른 프로필의 같은 Account 캐시를 합치지 않는다" 는 레코드 규칙으로 유지)
수명        공유 철회·로그아웃·연결 삭제는 그 참조만 지운다.  참조가 0 인 바이트만 지운다
받기 전     서버가 RFC 9404 Blob/get 의 digest:sha-256 을 주면 먼저 묻고, 이미 있으면 받지 않는다.
            받은 뒤에는 직접 해시해 대조한다.  Stalwart 가 실제로 digest 를 주는지는 아직 측정 전
권한        재사용은 **지금 로그인이 그 blob 의 해시를 서버에서 받은 뒤에만**.  같은 서버의 다른 로그인이 같은
            바이트를 받아 두었다는 사실은 접근 권한이 아니다 — 원장에 바이트가 있어도, 이 로그인으로 그 blobId 를
            묻고 같은 digest 를 받기 전에는 보여 주지 않는다.  digest 를 못 받으면(확장 없음·실패) 이 로그인으로
            바이트를 받아 직접 해시한 뒤에야 같은 바이트로 묶는다
지금        텍스트 bodyValues 는 작고 Email 레코드에 붙어 있어 이 원장 밖.  첨부 디스크 캐시를 만들 때 이 구조로
```

```txt
메일 외부 이미지      ┐ 같은 성격, 같은 설정 하나 ("항상 표시 / 표시 전에 확인").
AP Note attachment   ┘ 그 글을 열 때만 보는 내용물이라 서버가 대신 받아 둘 이유가 없다
                      (플러그인 Media Library FEDERATED-MEDIA.md "타입별 캐시 정책": Note 의
                      attachment 는 바이너리 캐시 안 함)
AP Actor icon/image   정체성 자산이라 다르다.  사용자의 Axismundi 서버가 축소본을 캐시해 두면
                      그것을 쓴다(Actors REMOTE-ASSET-CACHE.md).  없을 때만 원격에서 받는다
```

- WebView 에 원격 URL 을 그대로 넣지 않는다 — 화면을 그리기만 해도 제3자에게 요청이 간다. 받는 것은
  Rust 이고, 원본 AS2 문서의 URL 은 그대로 보존한다.
- Rust 가 받아도 원격 호스트는 사용자 IP 를 본다. 빠지는 것은 쿠키·referrer·자동 로드뿐이다.
  원격에 사용자를 드러내지 않는 경로는 자기 서버의 사본(Actor icon)뿐이다.
- 캐시는 추적 문제의 해결책이 아니다 — 첫 요청은 캐시를 켜도 발생한다.
- AP 미디어 요청에 JMAP·WordPress 자격증명을 붙이지 않는다. 제한 공개 첨부의 사본을 연결·권한
  경계를 넘어 재사용하지 않는다.

## 검증 서버

클라이언트 JMAP(Mail·Contacts·Calendar)은 **Stalwart 로 검증한다**. WordPress `axismundi-jmap` 은 이
GUI 의 검증 대상이 아니다 — ActivityPub 클라이언트를 붙일 때 같이 본다(소유자, 2026-11-21).
- 목록 선택 부품 — `cdk/listbox` 와 가상 스크롤의 조합을 실측해서 고른다.
- 세션 확인 전·오프라인 상태에서 레일 항목을 유지할지와, 설명이 필요한 미지원 상태의 표시 방식.
## 실시간 갱신 (RFC 8887)

현재 연결의 Session이 WebSocket 푸시를 지원할 때만 사용한다. 최초 연결과 재연결 모두
구독한 뒤 따라잡기 갱신을 요청한다. Tauri는 연결 ID, 변경된 Mail Account ID, 이유만 알리고
GUI는 현재 범위와 일치하는 이벤트를 기존 변경분 동기화 경로로 처리한다. 로딩 중에
들어온 알림은 후속 갱신 한 번으로 합친다. 연결 전환, 로그아웃, 앱 종료 시 작업을
취소한다. OS 알림과 EventSource 대체 경로는 이번 범위 밖이다.

창 검증 (2026-11-24, Opus, WebView2 원격 디버깅 + CDP 네이티브 입력): 메일 하나를 열고 두 통을 선택한 채 외부
생성·삭제 → 목록 5→6→5, 읽기 창·선택·포커스 그대로. 트리 항목에 포커스를 둔 채 같은 시험 → 포커스 유지, ↓ 동작.
Caddy 를 멈춘 동안 Stalwart 에 직접(18880) 생성 → 목록 그대로 → Caddy 재시작 후 5초 안에 반영(따라잡기).
연결 전환(admin → alice) 뒤 이전 연결 ID 의 이벤트 없음. **Stalwart 1.1.0 은 공유받은 Account 의 변경을 그 사용자
소켓에 보내지 않는다** — alice 소켓은 자기 Account c 의 변경은 받았지만 공유받은 admin Account b 의 변경은 받지 않았다
(우리 루프는 b 도 감시 목록에 둔다). 공유 Account 화면은 재연결·쓰기 뒤 갱신에만 의존한다.

## 작성기 — 리치 텍스트 방향 (2026-11-26, 결정 메모 — 엔진 미선정)

참고한 화면: 네이버 메일(WorksEditor — iframe 안 contenteditable, 툴바·`Editor / HTML / TEXT` 는 iframe 밖, TEXT 전환 시
"서식·이미지가 사라진다" 확인창), WordPress.com Write(본문 + 작은 툴바, 페이지 안 contenteditable, 복잡한 서식은 블록
편집기로 넘김), Gmail(`Aa` 로 서식 툴바 토글), Bulwark(Tiptap, 이미지 붙여넣기만).

```txt
역할        엔진은 본문 편집만.  첨부·인라인 이미지의 저장·업로드·상태·재시도는 앱(작성 창)이 소유
첨부        일반 첨부 = 본문 밖 카드(이름·크기·썸네일·업로드 상태·제거), 평문 모드에서도 유지
인라인 이미지  편집 중: 이미지 노드에 앱 내부 ID + 로컬 미리보기(브라우저에 cid: 를 렌더시키지 않음).
            저장·발송: 업로드해 blobId → 본문 src="cid:…" + 대응 JMAP 파트(blobId·cid·disposition inline).
            초안 재열기: cid: 를 파트와 이어 편집용 미리보기로 복원.  업로드 실패면 재시도 표시,
            깨진 cid: 가 든 채 발송하지 않는다.  cid 는 편집 기능이 아니라 저장·전송 참조라 엔진이 지원할 필요 없음
첫 범위     굵게·기울임·밑줄·목록·링크·인라인 이미지 붙여넣기.  표·마크다운 원문 저장은 뺀다
            (개인 간 메일에서 거의 안 씀).  `## `·`- ` 같은 마크다운 입력 규칙은 있으면 좋지만 엔진 선택 기준 아님
모드        Editor(기본, WYSIWYG) / HTML(고급 소스 — textarea 로 시작, 필요하면 CodeMirror 6, Monaco 는 모바일 미지원) /
            TEXT(평문 — 지금 구현).  서식이 사라지는 전환은 네이버처럼 확인을 받는다.  소스에서 손댄 초안은 소스+미리보기
            로 계속(시각 편집으로 돌아갈 때 왕복 손실 경고)
저장 형식   리치 초안 = text/html 본문 + text/plain 대안(발송은 multipart/alternative).  엔진 내부 JSON·블록 문법을 서버
            초안에 넣지 않는다
답장 인용   받은 HTML 은 에디터에 넣지 않고 정제된 별도 인용 영역(safe-html-frame 재사용) — 사용자가 쓰는 부분만 편집
툴바        Material 로 직접 조립, 엔진 명령 호출(엔진 UI 끔).  `Aa` = 서식 툴바만 토글, 클립 = 일반 첨부
엔진 후보   Tiptap(MIT, UI 없는 조립) 1순위, TinyMCE 8(GPL-2.0-or-later — 클라이언트가 GPL-3.0-or-later 라 번들 가능, 최소 플러그인)
            비교.  Lexical·Toast UI·Isolated Block Editor 제외(UX 만 참고).  엔진을 직접 만들지는 않는다
비교 시나리오 한글 본문 중간에 스크린샷 붙여넣기 → 이미지 삭제·실행 취소 → 자동 저장 → 창 닫고 초안 다시 열기 →
            발송 → 수신 화면 확인.  + 모바일 선택 영역, 오프라인 실행(Tauri 번들), 번들 증가량.  기능표보다 이 흐름
ActivityPub 같은 엔진을 쓰더라도 AP 첨부는 객체의 attachment 로 내보낸다(본문 <img> 로 대체하지 않음) — 저장·전송 방식은 별개
```
