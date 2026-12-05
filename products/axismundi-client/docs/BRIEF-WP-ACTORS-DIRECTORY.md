# Brief — Actors 원장, WordPress 라우트 (첫 슬라이스, 읽기)

> **범위**: 서버(PHP) → 코어(Rust) + Tauri 명령은 Codex, GUI는 Opus. 라우트 역할은
> [BRIEF-WP-REST-USERS-COMMENTS.md](BRIEF-WP-REST-USERS-COMMENTS.md) "소유자 결정"을 잇는다:
> WordPress 라우트는 서버를 설정·운영하는 화면이고, Actor 원장은 그 자리에 붙는다.

2026-12-06 작성, 같은 날 "같은 경로" 결정으로 다시 씀(앞 안의 cursor 기반 `ax_actors_directory`는 폐기).
"소유자 결정"은 확정이다. 측정 결과가 지시와 어긋나면 멈추고 보고한다.

## 소유자 결정

```txt
경로        REST(CMS)와 ActivityPub C2S 는 같은 경로를 쓴다.
            AP 라우트는 그 경로에서 스펙이 정한 동작만(순수 구현), WordPress 라우트는 같은 리소스를 CMS 관점으로 다룬다
            /wp/v2/ap_actor 는 쓰지 않는다(공식 ActivityPub 플러그인의 원격 Actor 캐시 CPT, Axismundi 원장 아님)
라우트      /wordpress/actors.  목록 보기와 그리드 보기
원장        로컬과 리모트는 한 원장(identities + actors)이다.  화면도 한 목록이고 origin 은 필터일 뿐이다
            리모트 Actor 도 이 사이트의 사람용 허브(/@user@host)와 원장 행(wp-admin actor_id)을 가진다 — 로컬과 같은 대접
필드        로컬/리모트 · type · name · preferredUsername · icon · image · summary · inbox
가져오기    wp-admin "Fetch Actor"(@user@host 또는 URL)와 같은 일을 클라이언트에서도 한다 — 이번 슬라이스에 넣는다
이름        Import Actor = 외부 Actor 를 이 서버 원장에 추가(Contacts·Mail 의 Import 와 같은 뜻).  POST /actors, ax_actor_import
            Refresh      = 이미 있는 행의 사본 갱신(같은 POST, 원래 Actor id·원장 행 유지)
            Open Actor   = 저장하지 않고 보기(ActivityPub 라우트).  이번 슬라이스 아님
            fetch 는 서버가 안에서 문서를 읽는 동작의 이름일 뿐 UI 동작 이름이 아니다.  wp-admin 버튼 글자는 건드리지 않는다
조회 API    WebFinger·NodeInfo 를 따로 묻는 API 는 만들지 않는다.  /actors 가 안에서 핸들이면 WebFinger, IRI 면 문서 조회
            저장 없는 Actor 탐색이 서버 대행을 필요로 하게 되면 그때 activitypub/v1/resolve-actor (결과 = 열어 볼 Actor id)
            남의 WebFinger·NodeInfo 응답 자체를 운영 화면에서 검사할 수요가 생기면 ActivityPub 밖의 별도 discovery API
            /.well-known/ 은 우리 문서를 내는 자리라 그대로 둔다(axismundi/wellknown 네임스페이스 만들지 않음)
```

## 서버가 지금 주는 것 (2026-12-06 소스 확인)

```txt
GET /axismundi/activitypub/actors            object-projections application-object-read.php.  공개, GET 만
  origin · type · cursor → AS OrderedCollection(20개, next).  status='public' 만.  ?ids= 는 별개 모드
GET /axismundi/activitypub/actors/{uuid}     object-projections versionless-resources.php
  로컬 + 공개 프로필만 AP 문서.  리모트 행·비공개·tombstone 은 404 (ax_ap_resource_not_found)
원장                                         axismundi-actors repository.php
  identities(uuid, canonical_uri, origin, status public|disabled|tombstone, created_at, updated_at)
  actors(actor_type, preferred_username, display_name, summary, profile_url, avatar/header attachment,
         local_user_id, personal_owner_user_id, discoverable, indexable, manually_approves_followers,
         followers_total, following_total, published_at …)
  fetch_state(fetched_at, last_success_at, next_refresh_at, failure_count, last_error_code)  — 리모트
  instances(host, software_name, software_version, fetch_status …)
wp-admin                                     Actor 목록은 manage_options
  axismundi-remote-actors: "Fetch Actor" → admin-post axismundi_actors_discover_remote (manage_options + nonce)
    axismundi_actors_discover_remote_input($input, 서명자=acting Actor) → 인스턴스 없으면 discover_remote_instance
    → ?ax_actor_done=1&actor_id={identity_id}.  캐시된 리모트 목록·검색·페이지도 이 화면에 있다
사람용 허브                                  routing.php axismundi_actors_profile_hub_url()
  로컬 /@tester, 리모트 /@thaumiel999@designbusan.ai.kr (acct 없으면 /actors/{uuid}).
  리모트 허브의 <link rel=alternate activity+json> 은 그 Actor 의 원래 id(상대 서버)다
```

## Codex 1 — 서버: 같은 경로에 `?context=`

**기본 응답은 그대로다.** `context` 파라미터가 없으면 두 경로 모두 지금과 바이트 단위로 같은 AP JSON-LD를 낸다
(연합 상대가 보는 것). CMS 표현은 `context=view|edit`일 때만 연다. Accept 헤더로 가르지 않는다(원격 서버의 느슨한
`Accept: application/json`이 연합을 깨뜨린다). 두 표현 모두 `Vary: Accept`를 붙인다.

```txt
GET /axismundi/activitypub/actors?context=view|edit
  page (1~), per_page (1~100, 기본 20), search, origin=local|remote(없으면 둘 다), type=Person,Group,…(쉼표, 다섯 이름)
  status=public|disabled|tombstone|any   edit 에서만.  기본: view=public, edit=public,disabled
  orderby=updated|name|id (기본 updated), order=desc|asc
  → JSON 배열 + X-WP-Total · X-WP-TotalPages (WP REST 컬렉션과 같은 모양).  Content-Type: application/json
  context 와 cursor 또는 ids 를 함께 주면 400 (ax_actor_list_arguments)
  search: preferred_username · display_name · canonical_uri · 주소(acct) 부분 일치

GET /axismundi/activitypub/actors/{uuid}?context=view|edit
  로컬과 리모트 원장 행 모두.  view 는 공개 행만(아니면 404), edit 은 status 무관
  context 없이 리모트 uuid 를 부르면 지금처럼 404.  리모트 행을 AP 문서로 내지 않는다(같은 Actor 에 id 가 둘 생김)
```

**권한**: view는 공개(지금 목록과 같은 범위). edit는 `manage_options`(wp-admin Actor 목록과 같은 능력).
권한이 없으면 WP REST와 같은 `rest_forbidden_context`(401/403)로 거절한다 — 코어가 이 코드 하나로 view로 내려간다.

**항목 모양** (snake_case, WP REST 관례):

```txt
view   uuid · id(AP IRI, canonical_uri) · origin · type · preferred_username · name · summary(HTML)
       icon · image (http(s) URL 문자열 또는 null) · url · inbox · handle(대표 acct 주소, 없으면 null)
       followers_total · following_total (null 가능) · published(ISO, null 가능)
       link = axismundi_actors_profile_hub_url() (로컬·리모트 모두, WP REST 의 link 와 같은 뜻: 이 사이트의 사람용 페이지)
       _links.self = /actors/{uuid}?context=…  ·  _links.alternate = AP 문서(로컬만, type application/activity+json)
edit   view 에 더해: identity_id(wp-admin actor_id) · status · created_at · updated_at · local_user_id · personal_owner_user_id
       discoverable · indexable · manually_approves_followers
       fetch (리모트만, 없으면 null): fetched_at · last_success_at · next_refresh_at · failure_count · last_error_code
       instance (리모트만): host · software_name · software_version
날짜   GMT, "Z" 붙인 ISO 8601
```

- `uuid`는 이 사이트 원장 행의 uuid다. 리모트 Actor의 `id`(상대 서버 IRI)에 uuid처럼 보이는 조각이 있어도 둘은 다르다
  (예: designbusan의 `…/actors/313024ad-…`를 가져온 행은 wp-env에서 자기 uuid와 identity_id 417을 가진다).
- 리모트 값은 원장 열에서 읽는다. `payload_json` 원문을 통째로 내지 않는다.
- **소유**: CMS 표현(항목 빌더, 검색, 개수)은 Actors 플러그인 함수다. 라우트 등록은 하나로 두고(지금 object-projections),
  `context`가 있으면 그 함수로 넘긴다. Actors가 꺼져 있으면 `context` 요청은 501. 같은 경로·같은 메서드를 두 번
  `register_rest_route`하지 않는다.
- 새 전역 함수는 추가 전에 정확한 이름으로 전역 grep(재선언 fatal).
**가져오기 (이번 슬라이스)**:

```txt
POST /axismundi/activitypub/actors        body {"resource": "@user@host" | "https://…"}  (JSON)
  manage_options.  wp-admin 핸들러와 같은 함수를 부른다 — 핸들러 본문(서명자 고르기, discover_remote_input,
  인스턴스 없으면 discover_remote_instance)을 Actors 함수 하나로 빼고 admin-post 와 REST 가 둘 다 그것을 부른다
  → 새 행 201, 이미 있던 행(갱신) 200.  본문은 edit 항목.  Location: /actors/{uuid}?context=edit
  실패는 discover 가 낸 WP_Error 코드 그대로(상태 400/404/502 등), 메시지 유지
  로컬 주소(이 사이트 handle)를 넣으면 가져오지 않고 그 로컬 행을 200 으로 돌려준다 — 같은 원장이므로
```

- 이 POST는 AP C2S의 Actor 컬렉션 쓰기가 아니다(AP는 이 경로에 POST를 정의하지 않는다). 같은 경로의 CMS 메서드다.
- 이미 있는 Actor를 다시 Import하면 원래 Actor id와 원장 행(uuid·identity_id)은 그대로, 사본만 갱신한다(200). Refresh도 이 경로다.
- **이번 범위 밖**: PATCH · DELETE, 로컬 Actor 등록, resolve-actor. 다음 슬라이스.
- 감사: 기본 응답 불변(context 없는 요청의 본문·헤더 스냅샷), 리모트 uuid 무-context 404, view의 비공개 404,
  edit 무권한 `rest_forbidden_context`, 카운트 헤더.

## Codex 2 — 코어 + Tauri 명령 (Users와 같은 틀)

```txt
ax_actors_list(connectionId, page, perPage, query, fresh) → ActorPage
  query  {search?, origin?: "local"|"remote", types?: string[] (다섯 이름, 최대 5), status?: string}
  GET {WP REST 루트}axismundi/activitypub/actors?context=edit&…   Accept: application/json
  rest_forbidden_context 이면 view 로 다시(목록만, 연결별 epoch 메모 — wp_users_list 의 ListEditAccess 와 같은 규칙)
  status 는 edit 에서만 보낸다.  view 로 내려가면 status 가 있는 요청은 거절을 그대로 돌려준다(조용히 빼지 않음)
ActorPage { items, total, totalPages, page, perPage, edit: bool }   items 는 서버 항목 그대로(Value)

ax_actor_import(connectionId, resource) → { actor, created: bool }
  POST, 201 이면 created.  resource 는 빈 문자열·2048자 초과를 요청 전에 거절.  재시도하지 않는다(서버가 원격을 부르는 일)

ax_actor_get(connectionId, uuid) → { actor, edit: bool }
  edit 먼저, rest_forbidden_context 면 view.  상세는 목록의 거절 메모를 따르지 않는다(Users 와 같음)
  uuid 는 36자 소문자 형식만, 아니면 요청 전에 거절
```

- WordPress 연결과 같은 사이트·같은 인증(run). WP REST 루트에서 경로를 만들고 다른 호스트로 가지 않는다.
- 응답 본문이 배열이 아니거나 카운트 헤더가 없으면 `invalid_response`(AP OrderedCollection이 왔다는 뜻 — context가 안 붙은 것).
- IPC 모양 테스트: `gui/src/app/wordpress/actors/actors.fixture.json`(`list` = edit, `listView`, `get`, `import`). 첫 안은 GUI가 썼다.
  모양이 안 맞으면 픽스처를 고치고 알린다.

## Opus — GUI

```txt
내비        WordPress 섹션에 Actors
머리        All | Local | Remote (segmented, 기본 All — 한 원장) · "Import Actor"(@user@host / URL, edit 일 때) · type 칩(여럿) · 검색 · (edit 일 때) status 칩
보기        목록(아바타·이름·@handle·type·origin) / 그리드(image 배너 + 아바타·이름·summary 두 줄).  보기 선택은 URL
페이지      page/per_page, 총 개수 표시(X-WP-Total)
상세        icon·image·name·@handle·type·origin·summary·id·inbox·url, edit 면 status·날짜·가져오기 상태·인스턴스
            리모트 행 + edit 면 "Refresh"(ax_actor_import 에 그 행의 id)
            "ActivityPub 프로필 열기"(AP 라우트로 id 를 넘김) · "사이트에서 보기"(link, 시스템 브라우저).  이 화면에서 연다고 원장에 등록되지 않는다
이미지      원본 직접(핫링크 정책).  리모트 이미지도 숨기지 않는다
빈 행       name 이 없으면 preferred_username, 그것도 없으면 id 의 호스트·경로
inbox       사실 표시.  팔로우는 선택한 Actor 의 outbox(C2S)로 Follow — 클라이언트가 원격 inbox 에 POST 하지 않는다
```

## 합격

1. 서버: context 없는 두 경로의 응답이 바뀌지 않았다(감사 통과). edit/view 목록과 상세가 위 모양으로 나온다.
2. wp-env에서 All/Local/Remote, type 칩, 검색, 페이지, 목록/그리드가 동작하고 총 개수가 wp-admin과 맞는다.
3. `@thaumiel999@designbusan.ai.kr`을 가져오면 wp-admin에서 가져온 것과 같은 행(identity_id)이 되고, 목록에 로컬과 함께 보인다.
4. 빈 리모트 행이 깨지지 않고 id로 보인다. 상세에서 ActivityPub 프로필로 넘어간다.

## 후속 (2026-12-06 GUI 확인 중 발견)

- wp-env `@tester`(identity 2)에 primary acct가 둘: `tester@localhost:8884`와 이름 없는 `@localhost:8884`.
  `axismundi_actors_primary_acct_address()`(repository.php 2468행 부근)가 첫 `primary`를 형식 검사 없이 돌려줘서 CMS `handle`이
  `@localhost:8884`로 나간다. GUI에서 문자열을 고치지 않는다. 서버에서 형식이 틀린 후보(빈 local part 등)를 건너뛰고,
  그 주소가 어떤 등록 경로로 들어왔는지 따로 확인한다(다음 서버 슬라이스, Codex).
