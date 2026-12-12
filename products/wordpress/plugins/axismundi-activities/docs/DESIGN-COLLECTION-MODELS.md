# Design — 컬렉션 모델 비교와 Axismundi 컬렉션의 축

2026-12-04. 분석 문서다. **결정이 아니다** — 아래 "정하자고 제안하는 것" 과 "미결" 을 소유자가
고른다. Mailbox 대응과 "role 은 필드가 아니라 위치" 는 [DESIGN-MAIL-ANALOGY.md](DESIGN-MAIL-ANALOGY.md)
에서 이미 정리했으므로 반복하지 않고 범위를 넓힌다.

출발점이 된 질문(2026-12-02~04):

- OrderedCollection 과 Collection 을 같은 `collections/{uuid}` 아래 둬도 되는가 — 순서를 기억하는 것과
  아닌 것을 한 모델에 묶어도 되는가(택소노미의 카테고리·태그처럼).
- 같은 컬렉션 URI 가 Actor A 의 `inbox` 와 Actor B 의 `streams` 에 동시에 나타나면 "역할" 은 무엇인가.
- C2S `Create(Collection)`·`Create(CollectionPage)` 에서 `partOf` 가 없으면 무엇을 발급하는가.
- inbox 에 대한 `Remove`·`Delete` 는 의미가 있는가. sharedInbox 는 누구의 것인가.
- 페이지의 `url` 이 루트를 가리키던 버그(9fe3580) — `url` 을 어디에 둬도 되는가.

## 1. 비교 — 같은 질문을 각 모델에 던진다

사실의 출처: JMAP Mail RFC 8621, JMAP Contacts RFC 9610, FileNode 는 Stalwart 실측
(`products/axismundi-client/docs/INTEROP-FILENODE.md`), Mastodon featured 는
[../../axismundi-actors/docs/CURATED-COLLECTION-PRECEDENTS.md](../../axismundi-actors/docs/CURATED-COLLECTION-PRECEDENTS.md),
우리 구현은 2026-12-04 코드.

```txt
                 정체              주인            역할(role)                멤버십 근거
JMAP Mailbox     서버 id           Account         필드 role(inbox·sent…)   저장: Email.mailboxIds
JMAP AddressBook 서버 id           Account         isDefault 정도            저장: ContactCard.addressBookIds
JMAP FileNode    서버 id           Account         필드 role(root·trash…)   포인터: 자식의 parentId(부모 하나)
WP taxonomy      term_id           사이트           taxonomy 종류             저장: term_relationships
WP nav menu      term_id           사이트           메뉴 위치(theme location) 저장: nav_menu_item 글 + menu_order
AS2 Collection   id URI            attributedTo?   **위치** — 가리키는 속성  표준 없음(items 로 보일 뿐)
Mastodon         id URI            Actor           위치(featured·followers) 저장(고정글·팔로우 테이블)
Axismundi        collections/{uuid} Actor 또는 없음 내부 kind+fixed_slot,      종류마다 다름(§2)
                                                   와이어에선 위치
```

```txt
                 멤버 카디널리티        순서                          컨테이너 계층
JMAP Mailbox     Email 은 ≥1 Mailbox    질의가 정함(sort);            parentId
                                        sortOrder 는 컨테이너 순서
JMAP AddressBook Card 는 ≥1 book        질의가 정함                   없음
JMAP FileNode    정확히 부모 하나        질의가 정함                   parentId(트리)
WP taxonomy      제한 없음(category 는   term_order 열은 있으나        category 의 parent
                 기본값 강제)            거의 안 씀
WP nav menu      제한 없음              menu_order(수동 위치)          menu_item_parent
AS2              제한 없음              OrderedCollection 이면 의미    표준 없음(컬렉션을 항목으로
                                        있음, 기준은 서버가 정함        담을 수는 있다)
Mastodon featured 제한 없음              핀 시각, 페이지 없음           없음
```

```txt
                 읽기                         쓰기                           변경 추적   권리
JMAP             Foo/query(filter·sort·       Foo/set — 기록 없는 상태 변경    state·      myRights·
                 position/anchor)+Foo/get     (mailboxIds 패치, parentId)     changes     shareWith
WP               목록 + 필터 + page/offset     글에 term 지정(REST) — 기록 없음  없음        capability
AS2/AP           first → next(서버가 정함)     Add/Remove 활동(§6.6·6.7) —      없음        없음
                                              **변경 자체가 원장에 남는다**
Mastodon API     max_id·min_id·since_id        자체 REST                        streaming  자체
```

```txt
                 삭제
JMAP Mailbox     onDestroyRemoveEmails 플래그(자식 Mailbox 가 있으면 거절).  role 있는 Mailbox 의
                 삭제 규칙은 확인 안 함
JMAP FileNode    자식 있으면 nodeHasChildren, onDestroyRemoveChildren.  **role 있는 Directory 는
                 삭제·이름변경·이동 금지**(실측)
WP taxonomy      term 을 지워도 글은 남는다
AS2              컬렉션 Delete 의 의미가 정해져 있지 않다
Axismundi        C2S Delete 는 로컬 Object 저장소의 대상만 → inbox URI 는 422 ax_c2s_delete_target
                 (코드상 확인, 전용 회귀 테스트는 없음)
```

## 2. Axismundi 지금 모습 (2026-12-04)

- **정체와 라우팅**: 레지스트리 `wp_ax_ap_collections(collection_uuid, actor_identity_id, kind,
  fixed_slot)` — 항목 목록이 없다. GET 이 오면 kind 의 provider 를 부른다(`collections.php`).
  sharedInbox 만 예외로 옵션 `ax_ap_shared_inbox_uuid`(주인 없음, 0.2.1).
- **계약 레지스트리**: `axismundi_op_register_collection_contract()` 가 컬렉션마다 `member_models`,
  `presentation`, `ordering`(예: `immutable-cursor(feed_sort_at,id)`, `source-defined`),
  `total_capability`·`total_reason`·`total_disclosure`, `reader` 를 선언한다. **순서·총계 공개·멤버
  모델이 이미 축으로 존재한다.**
- **멤버십 근거** — 같은 레지스트리 아래 세 가지가 섞여 있다.

```txt
저장된 명시적 멤버십   featured · moderators(Actors 전용 테이블, Add/Remove 의 결과 상태)
저장된 수신 멤버십     inbox(wp_ax_activity_inbox — Actor 별 수신 기록, received_via 는 값일 뿐)
파생(투영)            outbox(원장의 발신) · liked(유효한 Like) · followers·following(관계 테이블) ·
                     replies(thread edges) · likes·shares·emoji reactions · sharedInbox(공개 수신)
```

- **쓰기**: 컬렉션에 직접 POST 하지 않는다. `Add`/`Remove` 를 outbox 에 제출하고 provider 가
  권한을 판정한 뒤 상태를 바꾼다. outbox 는 변경 기록, 컬렉션은 현재 상태.

### `url` 전수 조사 결과 (Codex 2026-12-04, 핵심 두 건은 Opus 가 코드로 재확인)

```txt
고침       Actor inbox — 루트 id 를 url 에 복사, 페이지가 그 값을 유지(9fe3580 에서 제거)
결함       C2S 로컬 Object — 발급한 id 를 url 에 **저장 원문으로** 복사(c2s-local-object.php)
전파       replies·likes·shares·emoji reactions 의 url = 대상 Object 의 링크.  고르는 헬퍼
           axismundi_op_object_html_url() 는 url 이 문자열이면 HTML 인지 보지 않고 돌려준다(재확인)
           → C2S Note 의 url = id 가 컬렉션의 url 로 번진다
빌림       outbox · followers · following — 루트와 페이지 모두 url = Actor 프로필 HTML
폴백       원격 Actor 정규화 — 원문에 url 이 없으면 Actor URI 를 profile_url 로 저장(재확인).
           원문은 바꾸지 않고 로컬 값에 생기는 폴백
같은 문제 아님  레거시 Note(같은 주소에 실제 HTML 템플릿) · WP Article 퍼머링크 · 첨부 바이너리 url
```

## 3. 비교에서 나오는 것

1. **역할은 두 층이다.** 와이어에서는 위치다(DESIGN-MAIL-ANALOGY 와 같다). 서버 안에서는
   JMAP·FileNode 처럼 **필드**(우리 `kind`·`fixed_slot`)다. 둘은 충돌하지 않는다 — 내부 필드는
   주소 발급과 보호에 쓰고, 클라이언트에 역할을 말하는 것은 그 컬렉션을 가리킨 속성뿐이다.
   그래서 클라이언트는 탐색 맥락 `(출처 Actor, 속성 IRI, 대상 URI)` 를 들고 다녀야 하고,
   직접 연 URI 에서는 역할을 추측하지 않는다.
2. **보호 규칙은 FileNode 가 이미 답했다.** role 이 있는 컨테이너는 삭제·이름변경·이동이 금지다.
   우리 고정 슬롯(inbox·outbox·followers…)도 같은 대우: 거절하되, `collections/` 전체를 막지는
   않는다(사용자 컬렉션이 생기면 삭제 가능해야 한다).
3. **순서 있는 것과 없는 것은 한 레지스트리에 두는 게 맞다.** 비교 대상 모두 컨테이너 인프라는
   하나이고, 순서는 (a) 질의가 정하거나(JMAP) (b) 멤버십 행의 위치 열(WP menu_order)로 둔다.
   우리 계약의 `ordering` 이 이미 그 자리다. `Collection` 은 "의미 없는 순서" 이지 "무작위" 가
   아니다 — 페이지 사이 중복·누락이 없게 내부적으로는 안정된 순서를 쓴다.
4. **멤버십 근거는 "저장 vs 파생" 으로 갈리고, 항목별 로컬 상태는 저장 쪽에만 붙는다.**
   inbox 는 JMAP Mailbox 와 같은 저장된 수신 멤버십이라 `Remove`(내 inbox 에서 빼기)를
   "그 Actor 의 멤버십 상태" 로 기록할 수 있다 — 원장·수신 사실은 지우지 않는다.
   파생 컬렉션(outbox·followers)에 대한 `Remove` 는 그 원천을 바꾸는 다른 동사(Undo, Block…)의
   일이지 멤버십 편집이 아니다.
5. **sharedInbox 는 주인 없는 자동 투영이다.** 개인 inbox 의 `Remove` 는 반영하지 않는다
   (내 정리가 사이트 공개 목록을 바꾸면 안 된다). `Add(target=sharedInbox)` 는 받지 않는다.
6. **AS2 에만 없는 것**: 컨테이너 계층, 권리, 변경 추적. 셋 다 지금 제품 요구가 아니다 —
   DESIGN-MAIL-ANALOGY ②의 "타입이 값을 하는 지점" 목록과 같은 결론이다.
7. **`url` 은 그 리소스 자체의 다른 표현이 있을 때만.** 비교한 모델 중 컨테이너의 "다른 표현" 을
   주인의 프로필로 빌리는 곳은 없다. 페이지는 부모를 `partOf` 로만 말한다.

## 4. 정하자고 제안하는 것

```txt
P1 정체        모든 컬렉션 루트 = collections/{uuid}.  고정 슬롯은 Actor 당 kind 하나.  사이트 컬렉션
              (주인 없음)은 옵션 고정 UUID — 지금 sharedInbox 하나
P2 역할        내부 kind 는 필드, 와이어 역할은 위치.  응답에 역할 필드를 새로 넣지 않는다
P3 보호        고정 슬롯은 Delete·이동·이름변경을 거절한다.  거절 사유는 "역할 컬렉션" 으로 구분하고,
              그 밖의 collections/ 는 일반 규칙을 따른다.  회귀 테스트로 경계를 고정:
              내 inbox 루트·페이지·sharedInbox 는 거절(새 Activity·Tombstone 0) / 내 C2S Note 는 정상
              삭제 / 남의 Note 는 "지원 안 함" 이 아니라 "권한 없음" 으로 거절
P4 순서        같은 레지스트리.  계약의 ordering 이 순서 계약을 말한다.  수동 위치가 필요한 컬렉션은
              멤버십 행에 position 을 둔다(WP menu_order 와 같은 자리)
P5 멤버십      계약에 basis = stored | receipt | derived 를 명시한다.  항목별 로컬 상태(숨김·제거)는
              receipt 에만 붙인다
P6 페이지      page id 에 질의 문자열 허용, 부모는 partOf, url 은 실제 HTML 표현이 있을 때만
P7 url 결함    (a) C2S Note 의 url = id 저장 중단, (b) object_html_url() 은 HTML 로 확인된 링크만,
              (c) outbox·followers·following·reactions 는 url 을 빼거나 실제 HTML 이 있을 때만
              — (c) 는 기존 동작 변경이라 소유자 결정
```

### 소유자 메모 (2026-12-04)

- C2S 명세가 어떤 연산을 허용한다고 해서 서버가 따라야 할 이유는 없다 — `Create(CollectionPage)`,
  inbox URI 에 대한 `Delete` 같은 것은 서버가 거절할 수 있다. 필요한 것은 **클라이언트가 그걸
  미리 알 수 있게** 표현하는 확장이다(JMAP `myRights` 같은 것). 그 전에도 서버는 막는다.
- 질의 필터는 페이지 id 에 반영된다(AS2 Collections 예제의 `?page=1` 처럼). 필터가 다르면
  다른 페이지 리소스다.
- P7 진행: (a) C2S Note 의 `url = id` 저장 제거 — OP 렌더러가 로컬 소스에도 `url` 을 필수로
  요구하던 것이 그 복사의 원인이라 함께 풀었다(원격 payload 조건은 그대로). (c) 컬렉션 `url` 정리 완료 —
  자기 HTML 표현이 있는 followers·following 루트만 `/@handle/followers` 류를 `url` 로 두고(프로필
  주소가 있을 때), 모든 페이지·outbox·replies·likes·shares·emoji reactions 에서는 뺐다.
  (b) `object_html_url()` 완료 — 남은 호출처는 router 의 `Link: rel="alternate"; type="text/html"`
  하나뿐이었다. text/html Link → 타입 없는 값 순으로 고르고, HTML 이 아닌 mediaType 의 Link 와
  그 객체의 `id` 는 돌려주지 않는다(첫 href 폴백 제거).
- Activity 실측(2026-12-04): 로컬 발신은 id = wp-json activities/{uuid}, Activity 자체 `url` 없음
  (wp-env 67 · 스테이징 3).  원격 수신 794 중 4 건은 Activity `url == id`, 6 건은 object `url == id` —
  받은 원문은 보존하고, 이런 `url` 을 HTML 주소로 믿지 않는다.

## 4a. Actor 컬렉션 role 부착은 시스템이 정한다 (소유자 2026-12-13)

**관측.** 모든 로컬 Actor에 모든 컬렉션 kind가 발급돼 있다. `Axismundi_Act_Collections::seed_fixed()`가
`axismundi_act_collection_read_providers` 필터의 키 전부(기본 inbox·outbox·followers·following·liked·sent에 Actors가
`featured`·`moderators`를 더함)를 Actor type·동작 프로필과 상관없이 `ax_ap_collections`에 `fixed_slot`으로 넣는다.
그래서 Person에도 `moderators` UUID가 있고, 광고(`attributedTo`)만 커뮤니티 Group에 제한돼 있다. 광고하지 않는 것과
컬렉션이 존재·조회되는 것은 다르다.

**결정.**

- **부착은 하드코딩이 아니라 조작 가능한 시스템이다.** "Person에는 moderators를 붙이지 않는다" 같은 type 분기로 고치지
  않는다. 동작 프로필(페르소나 — Lemmy 커뮤니티, PeerTube 채널, 개인 …)은 **기본값을 제안**하고, **Actor별 설정이**
  어떤 role을 붙일지와 각 role을 Actor 문서의 어느 필드에 광고할지(`moderators` → `attributedTo`, `featured` →
  `featured`, …)를 **정한다**. AS2 type이 JMAP 역할을 *제안*만 하는 것과 같은 규칙.
- **세 상태는 다르다.** ① 부착 안 됨 — 슬롯이 없다. 조회 라우트·CMS 목록·Add/Remove 모두 404. ② 부착됐지만 광고 안 함 —
  슬롯이 있고 id로 조회되지만 Actor 문서 어느 필드에도 나오지 않는다. ③ 부착·광고. `seed_fixed()`는 부착된 role만
  슬롯을 만든다(발급 = 부착).
- **확인된 오발급 행만 완전히 삭제한다.** 부착 정책에 없는 role로 `seed_fixed()`가 일괄 발급한 슬롯(지금 Person의
  `moderators` 등)은 행을 지운다. 삭제된 주소는 404이고 tombstone·410·별칭·UUID 예약을 남기지 않는다. 이 정리는 그 오발급
  행에만 적용한다 — 현재 투영·멤버·로그에 흔적이 없다는 것만으로 과거에 한 번도 광고되지 않았다고 증명할 수는 없으므로,
  정상적으로 쓰인 컬렉션을 끄는 정책(tombstone 규칙, 410 vs 404)과 섞지 않는다.
- **UUID 재발급.** 다시 부착할 때 자동 발급은 새 UUID를 쓴다. 관리자가 예전 UUID를 명시했고 지금 다른 컬렉션이 그 UUID를
  쓰고 있지 않으면 그 UUID로 다시 발급할 수 있다.
- **멤버 데이터.** `moderators`의 멤버는 Actor이고(`ax_actor_moderators`·`_state`·`_log`), 부착이 꺼진 Actor에 남은 멤버 행이 있으면
  지우기 전에 목록으로 보고한다 — 조용히 버리지 않는다.

## 5. 미결 — 지금 정하지 않는다

```txt
사용자 컬렉션      C2S Create(Collection) → collections/{uuid}, kind=user, stored 멤버십.  Create 가 루트를
                  만들고 페이지는 서버가 투영한다.  독립 Create(CollectionPage) 와 partOf 없는 Page 는
                  받지 않는 쪽을 권한다(부모를 몰래 만들지 않는다).  지금 C2S 허용 목록에 둘 다 없다
컨테이너 계층      Media Library 폴더(공유폴더 = OrderedCollection attributedTo Group) 와의 관계.
                  계약 감사는 "folders are not modeled as collections" 를 단정한다 — 두 기록이 같은
                  말을 하는지 먼저 확인할 것
inbox Remove      receipt 멤버십 상태 열, 재배달 시 되살리지 않는 규칙
변경 추적         JMAP 식 state·changes(Activity 단위).  2026-12-03 ChatGPT 사고실험(Account 별
                  Activity 레코드·keywords·Activity/changes)은 후보로만 남긴다 — 소유자: "새벽에
                  떠오른 아이디어를 바로 아키텍처로 결정하지 않는다"
로컬 Object 조회   CMS(WordPress 라우트) 쪽에 둘지 — uploadMedia 로 만든 Video 처럼 Create 없는 객체도
                  보여야 한다는 요구.  같은 후보 목록
```

## 쓰지 말 것

- "OrderedCollection 이므로 역할은 inbox 다" — 타입·이름·attributedTo 로 역할을 만들지 않는다.
- "AS2 에 계층이 없으니 폴더를 못 만든다" — 타입의 부재 ≠ 기능의 부재(DESIGN-MAIL-ANALOGY 판정 규칙 ①).
- "페이지의 url 은 루트" — 부모는 partOf 다.
