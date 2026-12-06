# Brief — 우리 서버 컬렉션의 기본 멤버 표현 (Following · Followers · Liked)

> 상태: 초안 (2026-12-06). 구현 = Codex(서버). 측정·클라이언트 후속 = Opus.
> 앞 문서: [BRIEF-COLLECTION-PROPERTIES.md](BRIEF-COLLECTION-PROPERTIES.md)(2026-12-05). 이 문서가 그 문서의
> "itemProperties 없음 → 응답 바이트가 지금과 같다"와 "원격 Actor: 캐시 있음 → 투영"을 **대체**한다. 나머지
> (세 경계, 객체 조회는 원문, 다음 슬라이스 기록)는 그대로 유효하다.

## 왜

스테이징(designbusan)에서 클라이언트를 직접 쓰며 잰 것(2026-12-06):

- 활동 Actor 자신의 Following·Followers는 직접 GET + `itemProperties`라서 멤버가 채워져 온다.
- 같은 서버의 **다른** 로컬 Actor 컬렉션은 proxyUrl로 읽는데, proxy를 거치면 서버가 투영을 끈다
  (`axismundi_op_get_actor_followers()`의 `! axismundi_op_proxy_viewer()`). 멤버가 URI로만 와서 클라이언트가
  멤버마다 proxyUrl을 다시 부른다(한 페이지 최대 40건).
- 그래서 "내 것"과 "같은 서버의 남의 것"이 다른 모양으로 오고, 클라이언트 경로도 둘로 갈라졌다.

다른 서버들은 자기 웹 UI가 DB를 직접 읽으니 컬렉션을 화면용으로 만들 이유가 없었다. 우리는 C2S 클라이언트가
컬렉션으로 화면을 그리므로, **우리 서버의 컬렉션은 기본값부터 목록을 그릴 수 있는 모양**이어야 한다.

## 소유자 결정 (2026-12-06, 다시 열지 않는다)

1. **표현은 요청자와 무관하게 하나.** 익명 GET · 인증 GET · 연합 서버의 서명 GET · proxyUrl 경유 읽기가 같은 기본
   표현을 받는다. 권한은 **어떤 멤버가 보이는지**와 **임베드할 객체를 이 요청자가 읽을 수 있는지**만 정한다.
   "우리 클라이언트 요청"이라는 별도 신호나 인증 여부로 표현을 가르지 않는다.
2. **우리 서버가 발급한 것만 임베드한다.** 원격 Actor·원격 객체는 캐시가 있어도 **URI로 둔다.** 캐시는 원격 권위를
   주지 않는다. 클라이언트는 그 URI를 proxyUrl로 읽고, 서버는 그 조회 주체에게 돌려줘도 되는 신선한 캐시가 있으면
   원격 요청 없이 답한다(이미 있는 proxy 캐시 동작. 이 슬라이스에서 바꾸지 않는다).
3. **컬렉션 응답 중에는 원격 fetch를 하지 않는다.**
4. **멤버십은 그대로.** 멤버 id, 순서, 페이지 크기, 커서, `first`·`next`·`prev`·`partOf`·`totalItems`를 바꾸지 않는다.
   요청자가 읽을 수 없는 로컬 객체는 **빼지 않고 URI로 남긴다**(앞 문서의 경계 2와 같음).
5. **범위는 Following · Followers · Liked.** Outbox · Inbox · Shared inbox는 범위 밖(아래 "다음").
   Liked를 Outbox보다 먼저 하는 이유: 항목이 객체이고 로컬·원격이 섞여서, "객체를 어떻게 임베드하는가"를 여기서
   정해 두면 Outbox의 Announce·Create 안 `object`가 같은 규칙을 쓸 수 있다.

## 계약

### Following · Followers (항목 = Actor)

| 멤버 | 표현 |
|---|---|
| 로컬 Actor, 공개(`get_status() === 'public'`)이고 `axismundi_op_actor_visible()` | 아래 필드만 남긴 객체 |
| 로컬 Actor, 그 외 | URI |
| 원격 Actor | URI (캐시 여부 무관) |

필드: `id`, `type`, `name`, `nameMap`, `preferredUsername`, `icon`, `image`. 값은 Actors가 조립하는 Actor 문서
(`axismundi_op_transform_object()`)의 것을 그대로 쓴다. `id`·`type`은 항상 들어간다.

### Liked (항목 = 좋아요한 객체)

| 멤버 | 표현 |
|---|---|
| 로컬 객체(C2S 로컬 객체 · WP 투영 객체), 이 요청자가 단건으로 읽을 수 있음 | 아래 필드만 남긴 객체 |
| 로컬 객체, 삭제됨 | 단건 읽기가 내는 Tombstone에서 `id`, `type`, `formerType`, `deleted`만 |
| 로컬 객체, 이 요청자가 못 읽음 | URI |
| 원격 객체 | URI (캐시 여부 무관) |

**순서: 노출 판정 → 임베드 판정.** "못 읽으면 URI"는 이 요청자에게 **이미 노출이 허용된 Liked 멤버**에만 적용한다.
먼저 Liked 컬렉션이 이 요청자에게 멤버 URI를 내보일 수 있는지(지금의 `axismundi_actors_liked_visibility()`와 소유자
판정) 정하고, 그다음 각 멤버를 임베드할 수 있는지 본다.

**Liked 항목은 목록 한 줄이지 객체 원문이 아니다.** 본문 전체는 객체를 열 때(단건 조회) 읽는다.

기본 필드: `id`, `type`, `attributedTo`, `name`, `nameMap`, `summary`, `summaryMap`, `content`, `contentMap`,
`mediaType`, `published`, `updated`, `url`, `sensitive`, `inReplyTo`, `attachment`, `icon`, `image`, `tag`.
클라이언트 목록 행(`core/src/activitypub/reader.rs`의 `ItemView`)이 읽는 것과, 첨부 미리보기·민감 표시·커스텀 이모지에
필요한 것이다. 단, 아래 제한을 따른다.

- **`Article` 예외(소유자, 2026-12-06)**: `content`·`contentMap`·`attachment`를 빼고 `summary`·`summaryMap`을
  넣는다. `summary`가 없는 Article은 제목·작성자·시각만 낸다. **본문을 잘라 요약을 대신하지 않는다.**
- **길이 제한은 자르지 않고 뺀다.** HTML을 중간에서 자르면 깨진 마크업이 되고, 잘린 값이 원문처럼 보인다.
  - `content`(+`contentMap`): 직렬화 UTF-8 8 KiB 이하일 때만 넣고, 넘으면 그 필드를 뺀다.
  - `summary`(+`summaryMap`): 2 KiB 이하일 때만 넣는다(Article 포함).
  - `attachment`: 항목마다 `type`, `mediaType`, `url`, `name`, `width`, `height`, `blurhash`, `focalPoint`,
    `sensitive`만, 최대 4개. 원본 바이트나 긴 설명은 넣지 않는다.
- **페이지 바이트 예산**: 한 페이지의 임베드 합계를 512 KiB로 묶는다. 순서대로 임베드하다가 예산을 넘는 멤버부터는
  URI로 남긴다. 멤버·순서·커서는 바뀌지 않는다. 근거: 객체 하나가 약 900 KB까지 간 사례가 있고(Objects 슬라이스),
  클라이언트의 proxy 본문 한도가 2 MiB다(`core/src/activitypub/proxy.rs`, `limit(2 * 1024 * 1024)`).
- 위 숫자(8 KiB · 2 KiB · 4개 · 512 KiB)는 시작값이다. 측정 뒤 조정한다.
- **긴 본문은 클라이언트가 다룬다(소유자, 2026-12-06).** 서버는 미리보기 필드를 만들지 않는다.
  - `content`가 있으면 목록 행에서 높이를 제한하고 펼치기를 둔다.
  - `content`가 빠졌거나(한도 초과) 멤버가 URI면 행에서 객체를 연다: dialog 또는 새 창으로, proxyUrl 단건 원문을 읽는다.
  - 클라이언트 작업은 측정 뒤 Opus 몫이다(이 브리프의 서버 범위 밖).
- 이 규칙은 **컬렉션 목록 표현에만** 적용한다. 단건 조회·proxy 단건·`objects?ids=`는 원문 그대로다.

- 읽기 판정은 단건 읽기와 같은 함수로 한다: `axismundi_op_read_application_object_uri()`가 하는 판정(공개 여부,
  `axismundi_op_application_actor_can_read()`, `bto`·`bcc` 제거)을 그대로 거친 문서에서 필드를 고른다. 새 판정 코드를
  만들지 않는다.
- 판정의 조회 주체: proxy 경유면 `axismundi_op_proxy_viewer()`, 아니면 없음(= 공개만). 인증 GET의 현재 사용자가
  여러 Actor를 가질 수 있으므로, proxy가 아닌 인증 GET은 공개 기준으로 판정한다(Actor를 추측하지 않는다).
- Liked 컬렉션 자체의 공개 여부(`axismundi_actors_liked_visibility()`)는 지금 그대로. 이 브리프는 보이는 페이지의
  멤버 표현만 다룬다.

### 공통

- 붙일 자리: 멤버십을 바꾸지 않고, 조립 뒤 표현 단계에서 멤버를 바꾼다(리더 = 멤버십, 투영 = 표현). Following·
  Followers는 `axismundi_op_get_actor_followers()`, Liked는 `axismundi_op_get_actor_liked()`의
  `axismundi_op_assemble_collection()` 뒤.
- proxy 경유 로컬 읽기(`axismundi_op_proxy_dispatch()`)도 같은 표현을 낸다. 지금 proxy에서 투영을 끄는 조건은
  `itemProperties`에만 남기고, 기본 표현에는 적용하지 않는다.
- `itemProperties`는 **이 슬라이스에서 바꾸지 않는다.** 측정 비교 기준이고, 걷어낼지는 아래 측정을 보고 정한다.
  (`itemProperties`가 원격 캐시를 임베드하는 지금 동작은 결정 2와 어긋난다. 정리는 측정 뒤 한 번에.)
- 캐시 헤더는 지금 그대로(`no-store`·`private`·`Vary`).
- `@context`: 임베드된 필드가 쓰는 용어가 컬렉션 문서의 `@context`에 있어야 한다(`axismundi_op_jsonld_context()`로
  다시 계산). 예: `sensitive`, `Emoji` 같은 확장 용어.

## 연합 호환 (구현 전에 확인)

표현을 연합에도 똑같이 주므로, 우리 컬렉션을 읽는 상대가 URI와 임베드 객체가 섞인 `orderedItems`를 받아도 되는지
먼저 본다. 확인할 것:

- wp-env의 공식 ActivityPub 플러그인은 FEP-8fcf 헤더에 공식 플러그인 네임스페이스의 숫자 Actor 경로
  `actors/{id}/followers`를 collectionId로, `actors/{id}/followers/sync?authority=…`를 읽을 URL로 넣는다
  (`Followers::generate_sync_header()`). 둘 다 OP의 UUID 컬렉션과 다르다. Bridge 합성 모드에서는 공식
  `Collection_Sync`의 수신·송신 훅과 reconciliation 스케줄러를 해제한다(`composition.php`).
- 우리 Followers를 읽는 쪽이 있으면, Mastodon과 Misskey가 객체 멤버를 `id`로 읽는지 그 구현을 확인한다(추측 금지).
- 문제가 확인되면 그 소비자 경로만 따로 다룬다(예: 동기화용 URL은 URI 목록 유지). 기본 표현을 둘로 나누지 않는다.

## 측정 (Opus, 구현 뒤)

스테이징 dev 배포 후 클라이언트로 잰다. 바꾸기 전 수치는 2026-12-06 측정값을 기준으로 쓴다.

- 활동 Actor의 Following·Followers: 직접 GET(`itemProperties` 있음/없음) 각각의 `ap_resolve_identities` 건수
- 같은 서버 다른 Actor의 Following·Followers·Liked: proxyUrl 경유 시 멤버 해석 요청 수(지금: 멤버 수만큼)
- 응답 크기: Liked 50건 페이지 바이트

이 숫자로 클라이언트의 직접 GET 분기(`projected_url`)와 `itemProperties`를 걷어낼지 정한다.

## 수용 기준 (감사로 고정)

- Following·Followers: 공개 로컬 Actor 멤버 = 위 필드만, 비공개·비활성 로컬 Actor = URI, 원격 Actor = URI(캐시가
  있어도). 익명·인증·proxy 경유 응답의 멤버 표현이 같다
- Liked: 공개 로컬 객체 = 위 필드만, 요청자가 못 읽는 로컬 객체 = URI(빠지지 않음), 삭제된 로컬 객체 = Tombstone
  최소 필드, 원격 객체 = URI. 임베드에 `bto`·`bcc` 없음
- Liked 노출: 멤버 URI를 내보일 수 없는 요청자에게는 지금처럼 컬렉션 자체가 거절된다(임베드 판정까지 가지 않음)
- Liked `Article`: `content`·`attachment` 없음, `summary`는 있으면 포함. `summary` 없는 Article에 본문 발췌가 없다
- 8 KiB 넘는 `content`는 빠지고(잘리지 않음), 다른 필드는 남는다. `attachment`는 허용 필드만, 최대 4개
- 임베드 합계가 512 KiB를 넘는 페이지: 넘는 지점부터 URI, 멤버 수·순서·`next`는 예산 없을 때와 같다
- 단건 조회한 같은 객체는 이 제한과 무관하게 원문이다
- proxy 경유: 조회 Actor가 수신자인 비공개 로컬 객체는 임베드, 아닌 Actor로 읽으면 URI
- 멤버 수·순서·페이지 링크·`totalItems`가 바뀌기 전과 같다
- 요청 중 외부 HTTP 0건
- `itemProperties` 요청의 응답은 바뀌기 전과 같다
- 임베드 필드의 용어가 응답 `@context`로 풀린다

## 다음 (기록만)

- **Outbox**: 우리가 발급한 Activity는 임베드(지금도 주소 범위로 걸러 임베드한다). 그 안의 `object`는 Liked와 같은
  규칙(로컬 = 임베드, 원격 = URI). Announce의 object가 로컬·원격으로 갈리는 경우가 여기 해당한다.
- **Inbox · Shared inbox**: 원격 발급이지만 **받은 사본**이 기록이므로 임베드한다. 다만 조회 주체가 그 Activity의
  수신자로 풀릴 때만 보인다(직접 지정, 지정된 우리 컬렉션의 멤버, 공개). 우리 쪽 주소(`to`·`cc`의 로컬 Actor·
  Followers 컬렉션)는 서버가 멤버로 풀어 판단한다. `bto`·`bcc`는 `axismundi_act_omit_blind_addresses()`로 뺀다.
  로컬 발급 Activity는 Inbox에 있어도 Outbox와 같은 필터.
- **원격 객체 캐시의 획득 경로 기록** (소유자, 2026-12-06 — proxyUrl에 서버 캐시를 붙일 때 다시 본다):
  지금 `wp_ax_op_remote_objects`를 채우는 길은 inbox 임베드(`inbox-observations.php:37`, actor = attributedTo 확인),
  inbox Delete → Tombstone, inbox Announce URI의 백그라운드 익명 fetch(`remote-fetch.php:232`), 관리자 수동 fetch다.
  **proxyUrl(`axismundi_op_proxy_remote()`)은 캐시에 쓰지 않는다**(통과만). 클라이언트 브라우징으로 서버 캐시를 채우게
  되면, "inbox로 들어와 캐시됨"과 "proxyUrl 브라우징으로 캐시됨"을 나눠 기록해야 한다. 이유:
  - 노출: proxy GET은 `axismundi_op_proxy_request_args`로 viewer 서명이 붙을 수 있어 그 Actor에게만 보이는 사본일 수 있다.
    URI당 한 행인 공용 캐시에 섞으면 다른 Actor·익명 요청에 재사용된다. inbox 사본은 그 Activity의 addressing이 정한다.
  - 목록: `axismundi_op_get_observed_actor_objects()`(피드 fallback)·listing projection이 캐시 행을 후보로 본다.
    한 사용자의 탐색이 공개 목록을 바꾸면 안 된다.
  - 보존: 브라우징 캐시는 `last_accessed_at` 만료로 충분하고, inbox 사본은 Activity 원장과 수명을 같이한다.
  - 권위: 어느 쪽도 원격 권위를 주지 않는다(둘 다 사본). 신뢰 근거만 다르다(보낸 사람의 사본 vs 원 서버 fetch).
  형태 후보: 캐시 행의 출처 컬럼 하나는 마지막 경로가 덮어쓰므로 쓰지 않고, 관측 기록을 따로 둔다 —
  `object_uri_hash · channel(inbox | inbox-delete | announce-fetch | proxy | admin) · viewer_actor_id(서명 fetch일 때)
  · activity_id(inbox일 때) · first_at · last_at`, UNIQUE(hash, channel, viewer). 공개 목록은 inbox·announce 관측만,
  서명 proxy 관측은 그 viewer에게만, 익명 proxy 관측은 공개로 확인될 때만 공용.
