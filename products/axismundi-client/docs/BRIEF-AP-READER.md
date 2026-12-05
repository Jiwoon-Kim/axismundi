# Brief — ActivityPub 리더 첫 슬라이스 (컬렉션 중심)

> 상태: 초안 (2026-12-05, 같은 날 컬렉션 중심으로 다시 씀). 소유자 결정: 다음 작업은 리더, 에디터는 그 뒤.
> 분담: **Rust core(R) = Codex, GUI(G) = Opus.** 서버 짝: OP `docs/BRIEF-COLLECTION-PROPERTIES.md`.
> 선행: [BRIEF-AP-CLIENT-READ.md](BRIEF-AP-CLIENT-READ.md)(요청 1~5·실패 구분·4a~4g), 설계 대화 정독 노트
> `dev/notes/chatgpt-ap-uiux-design.notes.md`(제안이지 결정 아님).

## 출발점

지금 `/activitypub` 는 프로토콜 브라우저(4a)다. 측정(2026-12-05):

```txt
서버  following·followers 항목 = Actor IRI 만(relations.php:549-550) → 목록 한 장에 항목 수만큼 GET
      inbox 항목 = Activity payload 통째(inbox.php:123)
클라  ResourceView.items: Vec<String>(view.rs:25) — 임베드 항목도 id 로 납작하게 만든다
```

답은 컬렉션에 있다(소유자): **표시 프로필이 필요한 속성을 선언하고, 컬렉션 요청이 그 속성만 받는다.**
레이아웃은 그 뷰를 배치할 뿐이다 — 같은 Actor 목록을 한 열에서 그리드로 바꿔도 멤버십·페이지 커서는 그대로이고,
그리드가 배너를 쓰면 `image` 만 더 요청한다.

## 원칙 (다시 열지 않는다)

- **정체성 = id 하나.** 같은 `preferredUsername`·type 이라도 id 가 다르면 다른 Actor. 라벨이 겹치면 호스트·id 로 구분.
- 컬렉션의 역할은 Actor 문서가 가리킨 속성에서 온다(AP §5): inbox·outbox = Activity, liked = Object,
  following·followers = Actor. 컬렉션이 멤버면 폴더처럼 열 수 있지만 부모가 하나라고 가정하지 않는다.
- **속성 선택 ≠ 멤버 필터.** 서버 순서·페이지·커서는 그대로. `CollectionPage` 는 페이지 리소스이고, `next` 를
  버튼으로 열지 무한 스크롤로 열지는 GUI 가 정한다.
- **객체 조회는 원문, 컬렉션 항목은 목록용 투영**(소유자). `itemProperties` 는 컬렉션 항목에만 붙인다. 객체를 id 로 여는 길
  (상세 GET · proxyUrl · `objects?ids=`)은 항상 원문을 받고 그것만 원문 캐시에 들어간다. 항목 투영은 승격하지 않는다.
- 서버가 속성 선택을 광고했을 때만 쓴다. 원격 서버는 받은 임베드를 보존하고, 부족한 것만 기존 proxyUrl 로 읽는다.
- 활동 Actor 는 앱에 하나. 보기와 쓰기 주체를 섞지 않는다.

## 범위 — 첫 슬라이스

```txt
흐름      내 Actor → following / followers 한 페이지 → Actor 목록 → 상세(원문 GET) → 뒤로
          다음 페이지: 무한 스크롤과 버튼 둘 다 같은 next 로 확인
레이아웃  M3 list-detail(목록 + 상세).  목록 표현 list ⇄ grid 전환으로 "속성만 바뀌고 커서는 그대로" 를 검증
다음      inbox: Activity 요약과 Object 카드가 한 행에 공존하는 방식 → feed 레이아웃 — BRIEF-AP-ACTIVITY-FEED.md
하지 않음  Like/Announce/Reply · 홈 타임라인 Query · 알림 · 팔로우 상태(맞팔·대기) · 핸들 검색 · 탭·분할 · 사용자 레이아웃 편집
          클라이언트 객체 생명주기 재구현(Update/Delete 판정) — 서버가 이미 갖고 있다(서버 브리프 "다음 슬라이스")
```

## Actor 목록 프로필 (Codex 리뷰와 합의)

```txt
list (기본)   id · type · icon · name · nameMap · preferredUsername
+ 보조 줄     summary · summaryMap
+ 배너 카드   image                   (grid)
+ 브라우저    url                     ("Open in browser" 가 있을 때만)
요청 안 함    inbox · outbox · publicKey · endpoints — 전달·검증용, 목록에 쓸 일 없음.  필요하면 상세에서
Actor 속성 아님  맞팔·승인 대기 = 보는 Actor 기준 관계 정보.  대기 중 Follow 는 following 의 멤버도 아니다(Follow+Accept)
```

호스트는 id 에서 뽑는다(표시용, 정체성 판정 아님). `type` 으로 Person / Group / Service 를 구분해 보인다
(Lemmy 커뮤니티, PeerTube 채널 대비).

## R — Rust core (Codex)

### R1 컬렉션 페이지 읽기: 멤버를 버리지 않는다

```txt
명령     ap_collection_page(connection, viewer, url, item_properties: Option<Vec<String>>)
         itemProperties 는 세션이 속성 선택 capability 를 광고하고, url 이 그 서버 오리진일 때만 붙인다.  아니면 무시
반환     members: Vec<MemberView>  (기존 items 는 4a 화면용으로 유지)
         first · next · prev · partOf (받은 URL 그대로, 조립 금지) · totalItems(없으면 None — "모름")
MemberView = Reference { id }                       IRI, 또는 id 만 있는 객체
           | Link { href, name?, mediaType? }       Link 자신의 id 는 대상이 아니다(AS2 Core 4.2)
           | Embedded { partial: bool, view }       partial = itemProperties 로 받은 것 → 원문 캐시 금지
view       id · types(전부) · name/nameMap · preferredUsername · summary/summaryMap · icon/image(4e mediaRefs) · url(Link 배열)
           Activity 멤버면 추가로 actor · object · published (다음 슬라이스에서 넓힌다)
```

- 4d 규칙(컨텍스트 해석, `by_iri`, 언어맵) 재사용. `ResourceView` 는 고치지 않는다.
- 원격 컬렉션(Mastodon 등)이 준 임베드는 `partial: false` 로 그대로 싣는다(우리가 자른 게 아니라 그 서버가 준 사본).
  그래도 원문 캐시로 승격하지 않는 건 같다 — 임베드도 완전하다고 가정하지 않고, 상세는 항상 id 로 GET.

### R2 부족한 Actor 정보 채우기 (원격 대체 경로)

속성 선택이 없는 서버, 또는 서버가 캐시에 없어 IRI 로 남긴 항목만.

```txt
명령     ap_resolve_identities(connection, viewer, ids) → Vec<IdentityView | Unavailable{id, status}>
경로     기존 proxy 읽기(받은 id 만).  동시 4, 호출당 최대 40, 같은 호출 안 중복 id 1 회
캐시     키 = (연결, 읽는 Actor 또는 anonymous, 접근 방식 direct|proxy, 대상 id).  메모리만, 연결 끝나면 폐기
         첫 구현 = 같은 키 진행 중 요청 공유 + 성공 결과만.  실패는 기억하지 않는다
```

핸들로 찾거나 합치지 않는다.

### R 완료 조건

- fixture: itemProperties 응답(부분 Actor) · IRI 만 · Link 멤버 · Mastodon 류 임베드 · 컬렉션 멤버(폴더) · totalItems 없음
- 세션이 광고하지 않으면 itemProperties 를 붙이지 않는다. 다른 오리진 url 에도 붙이지 않는다
- partial 항목이 원문 캐시에 들어가지 않는다(상세 GET 은 네트워크로 간다)
- 같은 preferredUsername 다른 id → 멤버 둘, 병합 없음
- `cargo test`, 기존 4a~4g 테스트 그대로

## G — GUI (Opus)

- 층: **Layout**(어디에: list-detail 이번, feed·deck·grid·thread 다음) ⊥ **Profile**(무엇을: 위 Actor 목록 프로필) ⊥
  **Renderer**(어떻게). Profile 이 선언한 속성 집합이 곧 R1 의 `itemProperties` 다. 규칙표는 TS 데이터로 — 나중에 사용자
  레이아웃 데이터가 된다.
- M3 canonical: [list-detail](https://m3.material.io/foundations/layout/canonical-examples/list-detail) 이번,
  [feed](https://m3.material.io/foundations/layout/canonical-examples/feed) 는 inbox 슬라이스,
  [supporting pane](https://m3.material.io/foundations/layout/canonical-examples/supporting-pane) 은 상세 옆 정보(Inspector).
- list ⇄ grid 전환: 멤버·커서 유지, 요청 속성만 `image` 추가. 좁은 화면은 상세가 별도 화면.
- 탐색 상태(히스토리·현재 리소스·보기 방식)는 한 객체로 묶는다 — 나중에 탭·분할이 여럿이 돼도 다시 짜지 않게.

### 참조 제품 (장르의 배치 문법만, 복제 아님)

```txt
Mastodon 한 열 feed(inbox 슬라이스 기준) · Misskey 여러 열 deck · Lemmy 제목 목록+댓글 트리 ·
Pixelfed 미디어 그리드 · PeerTube 영상 그리드·채널(Group)/계정(Person) 구분
```

### 탭·분할 (이번 아님)

브라우저 비유는 탐색 상태, VS Code 비유는 창 배치. 탭 = 현재 리소스 + 히스토리 + 보기 방식, 분할 그룹 = 탭을 담는 그릇,
레이아웃 = 그룹·탭 트리(데이터), Misskey deck = 그룹 N 개 프리셋. 이번 상세는 목록 선택을 따라가는 보조 패널이고
"옆에서 열기" 를 고를 때만 독립 탭으로 승격한다. 좁은 화면은 스택.

### G 완료 조건

- 스테이징에서 내 following·followers 를 list·grid 로 보고, 상세로 갔다 돌아온다. 스크린샷(list, grid, 상세)
- 네트워크: 서버 광고 시 목록 한 페이지 = 요청 1 번(+ IRI 로 남은 항목만 R2)
- 다음 페이지: 무한 스크롤과 버튼이 같은 next 를 연다. totalItems 없으면 "모름"
- 개발 창 규칙: 떠 있는 창에 CDP 로 붙는다. 재빌드·재시작은 먼저 묻는다
