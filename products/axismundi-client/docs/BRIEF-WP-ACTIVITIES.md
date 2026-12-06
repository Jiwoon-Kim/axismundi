# Brief — Activities 원장, WordPress 라우트 (첫 슬라이스, 읽기)

> **범위**: 서버(PHP) → 코어(Rust) + Tauri 명령은 Codex, GUI는 Opus.
> 같은 경로 원칙과 명령 틀은 [BRIEF-WP-ACTORS-DIRECTORY.md](BRIEF-WP-ACTORS-DIRECTORY.md)를 그대로 잇는다.

2026-12-06 작성. "소유자 결정"은 확정이다. 측정 결과가 지시와 어긋나면 멈추고 보고한다.
순서: Actors(진행 중) → **Activities** → Local Objects · Remote Objects. Posts는 WordPress 라우트에서 이미 본다.

## 소유자 결정

```txt
경로        Actors 와 같다.  AP 라우트는 스펙 동작만, WordPress 라우트는 같은 경로를 ?context= 로 CMS 관점에서
원장 id     받은 Activity 에도 로컬 식별자를 준다.  JMAP Mail 이 Email id(서버 로컬)와 Message-ID(헤더)를 나누듯
            Activity id(AP IRI, 상대 서버 것일 수 있음)와 원장 uuid(이 서버의 행)를 나눈다.  inbox·outbox 같은
            로컬 관계를 만들 때 쓰는 손잡이다.  Actors 원장(identities.uuid, 리모트 행에도 있음)과 같은 모양
범위        이 화면은 CMS 관점에서 ActivityPub 컬렉션(각 Actor 의 inbox·outbox)을 보는 것이다.
            그래서 보이는 행은 사용자 role 과 세션 capability(어느 Actor 로 행동할 수 있는가)에 따라 달라진다
```

## 식별자와 오리진 — 세 원장 공통

지금 원장마다 같은 것을 다른 이름으로 부른다: Actors는 `origin local|remote`, Activities는 `direction inbound|outbound`
(그런데 repository.php가 `'local'`을 `outbound`의 별칭으로 받고, direction이 Actor origin과 다르면 거절한다 — 실은 오리진이다),
그리고 `local_uuid`가 "NULL 아님"으로 오리진을 한 번 더 말한다. 세 축으로 나눈다:

```txt
uuid      원장 손잡이.  모든 행.  이 서버 안의 관계(inbox·outbox 소속, 화면 링크, CMS 경로)는 이것으로 맺는다
id        AP IRI.  연합에서 쓰는 이름.  origin=local 이면 uuid 에서 나온다(/{kind}/{uuid}), remote 면 상대 것
origin    local|remote — id 의 권한이 누구에게 있나(그 id 를 발급·갱신·삭제할 수 있는 쪽).  저장한다, 추론하지 않는다
```

- **도착 경로는 오리진이 아니다.** inbox로 배달됨(`received_via actor|shared`), 가져옴(fetch), C2S로 만듦 — 이것은
  컬렉션 소속과 출처 기록이 말한다. 받은 것이라고 remote, 보낸 것이라고 local이 아니다(로컬 Actor끼리의 배달,
  남의 컬렉션에서 가져온 것).
- **불변식**: `origin=local ⇔ local_uuid = uuid`, `origin=remote ⇔ local_uuid IS NULL`. 그래서 `local_uuid`는 따로 사는 값이 아니라
  `uuid`+`origin`에서 나오는 값이 된다. 37곳은 그대로 두고 감사로 불변식을 고정한다. 나중에 `local_uuid`를 걷어 낼 때 이 감사가 근거다.
- **API는 원장과 관계없이 같은 말을 쓴다**: 모든 CMS 항목은 `uuid · id · origin`. 필터도 `origin=local|remote`.
  `direction`은 DB 열 이름으로만 남고 API에 나가지 않는다. Actors(진행 중)는 이미 이 모양이고, Objects도 이 모양으로 간다.
- **예: 로컬 Actor끼리의 배달.** Bridge 로컬 배달(`axismundi-s2s-bridge-for-activitypub` actor-inbox.php)이
  `axismundi_act_receive_local_activity()`(activities inbox.php)를 불러, 같은 로컬 Activity 행을 받는 Actor의 inbox에 연결한다.
  한 행이 보낸 쪽 outbox와 받는 쪽 inbox에 함께 속해도 `origin=local`·`id`·`uuid`는 그대로다(코드 경로 확인, 실측 아님).
  그래서 API의 `origin`과 `actor`·`collection=inbox|outbox`는 서로 독립된 필터다.
- **자기 주소 지정(self-addressing)도 같은 모델이다.** 내 Actor를 `to`(또는 cc 등)에 명시한 Activity 한 건은 내 outbox와
  내 inbox에 함께 보인다. 원장 행·uuid·id는 하나, `origin=local` 그대로, 늘어나는 것은 내 inbox 수신 기록 하나뿐.
  지금은 Bridge 로컬 수신(`axismundi-s2s-bridge-for-activitypub` actor-inbox.php 31행)이 `발신자 = 수신자`를 명시적으로 거절한다
  — 이번 슬라이스에서 고친다(아래 3절). `Public`으로 보냈다는 이유만으로 내 inbox에 복사하지는 않는다(명시 주소만).
- **uuid는 CMS에서 행을 여는 안정 키다.** 이번 슬라이스에서 기존 DB 관계를 uuid로 옮기지 않는다. inbox 소속은 계속 내부
  `activity_id`로, 연합 참조는 계속 AP IRI로 잇는다. 새 uuid·origin 열과 읽기 API만 붙인다.

## 서버가 지금 주는 것 (2026-12-06 소스·wp-env 실측)

```txt
원장 wp_ax_activities (axismundi-activities repository.php)
  id · local_uuid · activity_uri · activity_type · actor_uri · object_uri · target_uri · instrument_uri
  direction inbound|outbound · effective_status active|undone · has_public_audience · reaction_key/raw
  audience_json · payload_json(불변) · published_at · received_at · feed_sort_at · created_at · updated_at
  local_uuid: outbound 만.  AP id 경로(/activities/{uuid})의 uuid 이고, inbound 는 언제나 NULL
  local_uuid 를 읽는 곳이 플러그인 전체 37곳 — "NULL 아님 = 우리 AP id" 로 쓰인다
inbox 소속 wp_…_inbox (inbox.php)  actor_identity_id · activity_id · received_at · received_via actor|shared
wp-env 분포  outbound 71행(Create 44, Delete 15, Like 9, Undo 3), inbound 0행 — inbound 확인은 테스트 픽스처로
GET /axismundi/activitypub/activities            없음(404).  AP 스펙에 사이트 전체 Activity 컬렉션은 없다
GET /axismundi/activitypub/activities/{uuid}     versionless-resources.php.  outbound(local_uuid)만 AP 문서
GET /actors/{uuid}/outbox · /inbox · /sent      object-projections integrations.  Actor 별 컬렉션(AP)
wp-admin   Activity Log(manage_options, 최근 100행 + 불변 payload) · Sent(edit_posts, 행동 Actor 의 보낸 것)
```

## Codex 1 — 서버

### 1. 원장 uuid

```txt
wp_ax_activities 에 uuid char(36) NOT NULL UNIQUE 열을 더한다(DB 버전 올림, 마이그레이션).
  origin 열(local|remote)도 더한다.  기존 행은 direction 에서 채운다(outbound→local, inbound→remote)
  local : uuid = local_uuid (같은 값 — AP id 경로와 CMS 경로가 한 행을 같은 uuid 로 가리킨다)
  remote: 새 uuid4.  local_uuid 는 계속 NULL
  새 행은 기록 시 함께 채운다.  local_uuid 의 뜻과 그 37곳은 건드리지 않는다
  inbox 소속(activity_id)·relations 등 기존 관계 키는 바꾸지 않는다
```

- 별도 열로 두는 이유: `local_uuid`를 inbound에 채우면 "NULL 아님 = 우리 AP id"로 읽는 곳들이 바뀐다.
  Actors처럼 하나의 열이 행 id이면서 로컬 행의 AP 경로가 되게 하되, 기존 열의 뜻은 보존한다.
- 마이그레이션은 배치로(행이 많은 사이트), 중단 후 재실행 안전. 감사: 모든 행에 uuid·origin, 위 불변식.

### 2. 같은 경로에 `?context=`

```txt
GET /axismundi/activitypub/activities?context=view|edit
  context 없으면 지금처럼 404 (AP 컬렉션이 아니다 — 새로 만들지 않는다)
  page · per_page(1~100, 기본 20) · order=desc|asc (feed_sort_at, id)
  actor=<Actor 원장 uuid> · collection=inbox|outbox (actor 와 함께만) · origin=local|remote
  type=Create,Like,…(쉼표) · object=<IRI> · status=active|undone|any (기본 active) · after · before (ISO)
  → JSON 배열 + X-WP-Total · X-WP-TotalPages.  Vary: Accept
GET /axismundi/activitypub/activities/{uuid}?context=view|edit
  local · remote 모두 원장 uuid 로.  context 없으면 지금 그대로(local 은 AP 문서, remote uuid 는 404)
  remote 행을 AP 문서로 내지 않는다(같은 Activity 에 id 가 둘 생김)
```

**보이는 범위 — 세션에 따라** (CMS로 AP 컬렉션을 본다):

```txt
manage_options              모든 행 (wp-admin Activity Log 와 같음)
로그인 사용자               axismundi_actors_can_act_as() 가 참인 Actor 들의
                              outbox: 그 Actor 가 actor 인 행(비공개 포함)
                              inbox : 그 Actor 의 inbox 소속 행
                            + 모든 로컬 Actor 의 공개 outbox 에 이미 나가는 행(local · has_public_audience · active)
익명                        공개 outbox 행만
```

- `actor`·`collection`을 주면 그 컬렉션 하나로 좁힌다. 그 Actor로 행동할 수 없는데 비공개 컬렉션(inbox)을 달라면 403.
- **context=edit**: 행 단위로, manage_options이거나 그 행이 행동 가능한 Actor의 inbox·outbox에 속할 때. 목록 edit은
  edit 가능한 행만 돌려준다. 하나도 가질 수 없는 세션(익명, Actor 없는 구독자)은 `rest_forbidden_context`.
- 상세 view: 위 범위 안이면 200, 밖이면 404(존재를 드러내지 않음).

**항목 모양**:

```txt
view   uuid · id(Activity IRI) · origin · type · status · public(bool)
       actor  {uuid?, id, origin?, name?, handle?, icon?}   Actors 원장에 있으면 채우고, 없으면 id 만
       object(IRI 또는 null) · object_type(payload 에 임베드된 object.type, 없으면 null) · target · instrument
       reaction(raw, Like/EmojiReact 의 표시값, 없으면 null) · published · received (ISO Z, null 가능)
       link: 이 사이트에서 사람이 볼 곳이 있으면(로컬 Object 의 permalink 등) 아니면 null
       _links.self = /activities/{uuid}?context=… · _links.alternate = AP 문서(local 만)
edit   view 에 더해: collections [{actor: uuid, kind: inbox|outbox, received_via?}] (세션에 보이는 것만)
       audience {to, cc, audience} (bto·bcc 는 원장에 있어도 내지 않는다) · payload(불변 원문) · created_at · updated_at
```

- 소유: CMS 표현은 Activities 플러그인 함수. 라우트 등록은 하나(지금 versionless-resources·collection)에서 `context`면 넘긴다.
  Activities가 꺼져 있으면 `context` 요청은 501.
- 새 전역 함수는 추가 전에 정확한 이름으로 전역 grep.
- **이번 범위 밖**: 쓰기 전부. Activity는 C2S outbox로만 생긴다(Undo도 outbox). 삭제·재전송·전달 상태는 다음.
- 감사: context 없는 응답 불변, remote uuid 무-context 404, origin 불변식, 범위 표(manage_options / 행동 가능 Actor / 타인 비공개 / 익명),
  bto·bcc 미노출, 카운트 헤더.

### 3. 자기 주소 지정 배달

```txt
막는 곳이 두 군데다 — 둘 다 "명시적으로 자기를 주소 지정한 경우에만" 통과시킨다:
  ① 배달 후보 필터  bridge transport.php axismundi_activitypub_bridge_excludes_delivery_candidate() (161행 부근)
                    candidate === 발신 Actor 를 무조건 뺀다 → 명시 주소(to/cc/audience)에 자기가 있으면 남긴다
  ② 로컬 수신        bridge actor-inbox.php axismundi_activitypub_bridge_receive_local_activity() (31행)
                    sender = recipient 거절 → 같은 조건이면 허용
Bridge 로컬 수신의 "sender = recipient 거절"만 없애면 ①에서 이미 빠져 도달하지 않는다.  대신 수신자 판정은 지금 규칙 그대로(명시 주소 to/cc/audience, 팔로워 확장)
  자기 자신은 명시 주소일 때만 대상 — 자기 followers 컬렉션 확장이나 Public 만으로는 자기 inbox 에 넣지 않는다
  inbox 소속은 (actor_identity_id, activity_id) UNIQUE 그대로라 재시도해도 한 건
Block·moderation 게이트는 다른 로컬 수신과 같게 거친다(자기 Block 은 없지만 경로를 따로 두지 않는다)
```

- 감사는 수신 함수를 직접 부르지 않고 **실제 C2S outbox 발행부터** 시작한다(① ② 를 모두 지나야 하므로).
  자기에게만 주소 지정한 Note를 C2S로 발행 → 원장 1행, 내 outbox 1건, 내 inbox 소속 1건. 같은 배달 재시도 → 그대로 1건.
  `to: Public`만 → 내 inbox 0건. 자기 followers만 → 내 inbox 0건.

## Codex 2 — 코어 + Tauri

```txt
ax_activities_list(connectionId, page, perPage, query, fresh) → ActivityPage {items, total, totalPages, page, perPage, edit}
  query {actor?, collection?: "inbox"|"outbox", origin?, types?: string[] (≤10), object?, status?, after?, before?}
  edit 먼저, rest_forbidden_context 면 view (목록 epoch 메모, Users·Actors 와 같은 규칙)
ax_activity_get(connectionId, uuid) → {activity, edit}
```

- 픽스처: `gui/src/app/wordpress/activities/activities.fixture.json` (`list` edit, `listView`, `get`). 첫 안은 GUI가 쓴다.

## Opus — GUI

```txt
내비        WordPress 섹션에 Activities
머리        Actor 고르기(행동 가능한 것 + All) · Inbox | Outbox | All · type 칩 · 상태(Undone 포함) 칩
목록        한 줄: 유형 아이콘 · actor(아바타·이름) · 동사 문장("Liked", "Created") · object 짧게 · 시각
상세        필드 + 컬렉션 소속 + audience, payload 는 접힌 JSON(불변)
            actor → Actors 상세, object → (Objects 슬라이스 뒤) Objects 상세, 지금은 IRI 와 "ActivityPub 에서 열기"
```

## 합격

1. 마이그레이션 후 모든 행에 uuid·origin, 불변식 감사 통과. context 없는 응답은 그대로.
2. 자기 주소 지정: 원장 1행 · outbox 1 · 내 inbox 1, 재시도에도 1. Public만으로는 내 inbox에 안 들어감.
3. 같은 wp-env에서 관리자 / Actor 하나 가진 author / 구독자 / 익명이 각각 위 범위만 본다.
4. GUI에서 Inbox·Outbox 전환, type·상태 칩, 상세 payload가 동작한다.

## 후속 (2026-12-06, GUI 검증·리뷰 후 미해결)

GUI는 규모 대응을 먼저 넣었다: Actor 필터 = 서버 검색 dialog(`actors/actor-picker-dialog`, 미리 불러오기 없음),
행 라벨 = `collectionSummary`(이름 없이 "Outbox"·"N inboxes", Actor 선택 시 그 Actor 것만), 상세 = 앞 20개만 이름.
남은 것:

1. **서버 — 목록 응답 크기.** `cms-ledger.php` 목록이 행마다 전체 `payload`와 `collections`를 싣는다. Activity 하나가
   최대 1 MiB, Rust 응답 한도 8 MiB(`core/src/wordpress.rs`)라 정상 데이터로도 한 페이지를 못 읽는다.
   목록: 소속 개수(outbox·inbox)와 `actor` 필터의 그 Actor 소속만, payload 없음. 상세: payload, 소속은 페이지로.
2. ~~GUI — 타입 칩 10개 상한~~ 완료(2026-12-06): `MAX_TYPES=10`, 파서·`activitiesViewParams`가 10개로 자르고 11번째 칩은 disabled.
3. ~~GUI — 페이지 상한~~ 완료(2026-12-06): `readActivitiesView`는 안전한 정수면 상한 없이 받는다(page 1001 spec).

### 1번 서버 작업 지시 (Codex)

목록(`GET /activities?context=view|edit`)과 상세의 모양을 나눈다. 행 구조와 `uuid · id · origin`은 그대로.

```txt
목록 행 (edit)
  payload            넣지 않는다
  collections        actor 필터가 있으면 그 Actor 의 소속만(최대 2: outbox·inbox), 없으면 넣지 않는다
  collection_counts  {outbox: n, inbox: n}  — 이 세션이 볼 수 있는 소속의 수
상세 (edit)
  payload            지금처럼
  collections        앞 20개 + collection_counts (나머지는 나중에 페이지 API, 이번엔 안 만든다)
```

- 목록 응답이 Rust 한도(8 MiB) 안에 들어오는지 감사에 넣는다: 1 MiB payload 행 25개 페이지가 수 KB 안에서 끝나야 한다.
- fixture(`gui/src/app/wordpress/activities/activities.fixture.json`)와 Rust 타입을 같이 바꾼다. GUI `collectionSummary`는
  `collection_counts`를 먼저 읽게 내가(Opus) 고친다 — Codex는 GUI를 건드리지 않는다.

### 숨은 수신자 (2026-12-06, 소유자 결정 — Objects 와 같은 규칙)

`cms-ledger.php` 293행이 audience 를 `to`·`cc`·`audience`로만 잘라 낸다. 자기 Activity 를 그 Actor 자격으로 읽을 때는 `bto`·`bcc`도
보여야 한다: WordPress 라우트에서는 그 Activity 의 actor 로 행동할 수 있는 사용자(edit), ActivityPub 라우트에서는 proxyUrl 로
그 Actor 로서 자기 Activity 를 읽을 때. 그 밖의 사람에게는 내보내지 않는다. manage_options 의 edit 는 원문 그대로라 포함.
fixture 에 bto·bcc 예시를 넣는다(GUI 는 이미 표시한다).
