# Brief — 컬렉션 항목 속성 선택 (`itemProperties`)

> 상태: 초안 (2026-12-05). 구현 = Codex. 클라이언트 짝: `axismundi-client/docs/BRIEF-AP-READER.md`.
> **부분 대체 (2026-12-06)**: [BRIEF-COLLECTION-DEFAULT-MEMBERS.md](BRIEF-COLLECTION-DEFAULT-MEMBERS.md)가 아래
> 수용 기준의 "itemProperties 없음 → 응답 바이트가 지금과 같다"와 "원격 Actor: 캐시 있음 → 투영"을 대체한다
> (우리 서버 컬렉션은 기본값부터 로컬 멤버를 임베드하고, 원격 멤버는 캐시가 있어도 URI).
> 소유자 결정(2026-12-05): 리더의 답은 컬렉션에 있다 — WP DataView, JMAP Mail/Contacts/FileNode, M3 canonical
> layout(feed · list-detail · supporting pane) 모두 **항목에 필요한 속성을 골라 요청**할 수 있어야 했다.

## 왜

지금 컬렉션 항목은 둘 중 하나다.

```txt
following · followers · liked   Actor/Object IRI 문자열만   relations.php:549-550
inbox                           Activity payload 통째       inbox.php:123
```

IRI 만 오면 클라이언트가 항목마다 다시 GET 한다(목록 20 행 = 요청 21 번). payload 통째면 목록에 필요 없는 것까지 오고,
Update 처럼 원장 사본이 객체의 현재 상태처럼 보인다. 둘 다 "표시가 필요한 속성"을 서버에 말할 길이 없어서 생긴다.

## 계약

```txt
요청     GET <컬렉션 또는 페이지>?itemProperties=icon,name,preferredUsername
광고     Session capabilities 에 속성 선택 capability 를 하나 추가(이름은 AXISMUNDI_AP_SESSION_CAPABILITY 명명을 따른다).
         값에 maxProperties 정도.  광고하지 않으면 클라이언트는 쓰지 않는다
없으면   itemProperties 가 없으면 **지금 응답 그대로**(IRI 또는 기존 모양).  표준 클라이언트는 아무것도 달라지지 않는다
```

- 이름(소유자, 2026-12-05): `properties` 가 아니라 **`itemProperties`**. 멤버에만 적용된다는 경계가 이름에 드러나고,
  객체 조회 쪽 파라미터로 오해할 여지가 없다. 값의 단위는 AS2 용어라 `fields`(WP REST `_fields`)보다 `properties`.
- **NON-STANDARD**: ActivityPub·AS2 에 없는 우리 확장이다. 코드 주석에 `NON-STANDARD` 와 이유를 쓴다.
- 이름은 AS2 컴팩트 용어(우리 컨텍스트 기준). 어휘 레지스트리가 모르는 용어 → 400 `ax_item_properties_unknown`(목록 포함).
  `id`·`type` 은 요청 안 해도 항상 들어간다.

## 객체 조회는 원문이다 (소유자, 2026-12-05)

`itemProperties` 는 **컬렉션 항목에만** 있다. 객체를 id 로 조회하는 길 — 단건 GET, proxyUrl, 기존 배치 조회
`objects?ids=&actor=`(application-object-read.php:319) — 은 항상 원문(그 요청자에게 허용된 전체 표현)을 낸다.
그래서 경계가 단순해진다: **객체 조회로 받은 것 = 원문, 캐시 가능 / 컬렉션 항목으로 받은 것 = 목록용 투영.**
DataView 가 목록에 필드를 고르고 상세에서 레코드를 통째로 여는 것과 같다.

- **원문 = 이 요청자에게 허용된 전체 응답.** 저장 바이트나 비공개 필드까지 준다는 뜻이 아니다. 원문 응답도 지금의
  `Cache-Control`(`no-store`·`private`) 정책을 그대로 지킨다.

## 세 경계 (Codex 리뷰 반영, 다시 열지 않는다)

0. **멤버 표현에만 적용한다.** 컬렉션·페이지 자체의 `id`·`type`·`partOf`·`first`·`next`·`prev`·`totalItems` 같은
   탐색 정보는 자르지 않는다.
1. **속성 선택 ≠ 멤버 필터.** `itemProperties` 는 각 항목에서 돌려줄 필드만 줄인다. 멤버를 거르지 않고, 서버 순서를 바꾸지
   않고, 페이지 크기·커서도 같다. `first`·`next`·`prev` 링크는 같은 `itemProperties` 를 유지한다.
2. **부분 응답은 원문이 아니다.** 투영은 그 요청자의 기존 인가를 먼저 통과한 표현에서 자른다(단건 GET 과 같은 판정,
   bto·bcc 제거 그대로). 요청자가 단건으로 읽을 수 없는 항목은 **IRI 로 남긴다**(빼지 않는다 — 멤버십은 그대로).
3. **컬렉션의 역할은 Actor 문서가 가리킨 속성에서 온다**(AP §5): inbox·outbox = Activity, liked = 좋아요한 Object,
   following·followers = Actor. `OrderedCollection` 타입으로 판정하지 않는다.

## 첫 슬라이스: Actor 컬렉션

- following · followers 페이지에 `itemProperties` 적용. 항목 = 그 Actor 의 **현재 표현**에서 자른 객체.
  - 로컬 Actor: Actors 가 이미 조립하는 Actor 문서(공개/비공개 판정 그대로).
  - 원격 Actor: 서버가 이미 가진 원격 Actor 레지스트리·캐시에서만. **GET 처리 중에 원격으로 나가지 않는다.**
    캐시에 없거나 만료면 IRI 로 남긴다(클라이언트가 proxyUrl 로 읽는다).
- 붙일 자리: 멤버 조립은 `axismundi_op_assemble_collection()`(collection-registry.php:166) 한 곳. 리더가 준 `items` 를
  바꾸지 말고, 조립 뒤 단계에서 투영 함수를 통과시킨다(리더 = 멤버십, 투영 = 표현 — 권위 분리 유지).
- 캐시 헤더: 인증 요청은 지금처럼 `private`. `itemProperties` 는 URL 이 달라지므로 공개 캐시 키도 자연히 갈린다.

## 다음 슬라이스 (기록만): Activity 컬렉션

inbox·outbox 항목은 Activity 다. 목록은 **Activity 요약**(type · actor · published)만 받아도 되고, 카드 본문은 **대상 Object 의
현재 투영**이어야 한다 — 서버는 이미 객체 생명주기(`axismundi_act_get_object_lifecycle`)와 inbound Delete → Tombstone
(OP `inbox-observations.php:51-72`)을 갖고 있다. 그래서 Update 를 빼자는 게 아니라, Update 의 원장 사본을 카드 본문으로
쓰지 않는다는 것. C2S 부분 수정 · S2S 전체 교체는 서버 쓰기 계약이고, 원본 Activity 는 그 id 로 따로 연다.
`object` 안쪽 속성을 어떻게 고르는지(중첩 선택)는 첫 슬라이스를 본 뒤 정한다.

작업 지시는 클라이언트 쪽 `axismundi-client/docs/BRIEF-AP-ACTIVITY-FEED.md` "S — 서버"(2026-12-05). 요점: itemProperties
없을 때 세 Activity 컬렉션의 `object` 를 같은 규칙으로(id 있는 임베드 → URI, **id 없는 임베드는 일괄 제거 금지** — 지금
sharedInbox 의 빈 문자열·목록 탈락을 고친다), 단건 GET·bto/bcc 그대로.

## 수용 기준

- itemProperties 없음 → 응답 바이트가 지금과 같다(감사로 고정)
- following·followers: 로컬 Actor 항목에 요청한 속성만 + id·type. 비공개 Actor 는 권한 없는 요청자에게 IRI 로 남는다
- 원격 Actor: 캐시 있음 → 투영, 없음 → IRI. 요청 중 외부 HTTP 0 건
- 모르는 용어 → 400. 페이지 링크가 itemProperties 를 유지. 멤버 수·순서가 itemProperties 유무와 같다
- 단건 GET·`objects?ids=` 는 itemProperties 를 받아도 무시하고 원문을 낸다(감사로 고정)
- 같은 preferredUsername 다른 id 두 Actor 가 각각 따로 투영(병합 없음)
