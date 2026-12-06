# Brief — Local Objects · Remote Objects, 통합 Object 색인 제거

> **범위**: 서버(PHP) → 코어(Rust) + Tauri 명령은 Codex, GUI는 Opus.
> 같은 경로 원칙과 명령 틀은 [BRIEF-WP-ACTORS-DIRECTORY.md](BRIEF-WP-ACTORS-DIRECTORY.md)·[BRIEF-WP-ACTIVITIES.md](BRIEF-WP-ACTIVITIES.md)를 잇는다.

2026-12-06 작성. "소유자 결정"은 확정이다. 측정 결과가 지시와 어긋나면 멈추고 보고한다.
순서: Actors → Activities(완료) → **Objects**. Posts는 WordPress 라우트에서 이미 본다.

## 소유자 결정

```txt
색인 제거    wp_ax_objects(OP object-registry.php — 원장이 아니라 식별자·출처 색인)를 걷어 낸다.  설계부터 잘못됐다
/objects     로컬 객체 원장(wp_ax_local_objects)의 목록이다.  Activity 와 무관하다.
             uploadMedia 로 만든 Video 는 Create 가 없어도 작성 Actor 의 /objects 에 나와야 한다 —
             컴포저가 그 id 를 골라 Create 로 보낸다.  Outbox 는 그 객체에 어떤 Activity 를 보냈는지의 기록일 뿐이다
"미발행"은 없다  id 가 있는 객체는 이미 존재한다.  누가 보느냐는 addressing 만 정한다:
             Public 이 있나, 작성 Actor 의 followers 컬렉션이 있나, 명시한 수신자인가.  Create 여부는 노출과 무관하다.
             (addressing 없이 uploadMedia 로 만든 Video 는 그래서 작성 Actor 만 본다 — 상태가 아니라 주소 때문에)
attributedTo 필수.  누가 고칠 수 있는지가 여기서 나온다(그 Actor 로 행동할 수 있는 세션 = C2S 편집 권한).
             manage_options 는 WordPress 라우트에서 고칠 수 있다(CMS 편집 — 이번 범위 밖).
             작성자를 바꿀 수는 있어도 없앨 수는 없다(WordPress 글의 작성자처럼).  클라이언트는 attributedTo 없이 만들지 못한다
CMS 화면     Posts · Local Objects · Remote Objects 를 각각 원본에서 읽는다.  Actors·Activities 처럼 합치지 않는다
목록 ≠ 조회  /objects 목록 범위를 바꾸는 것과 기존 id 조회를 끊는 것은 별개다.
             목록에서 WordPress 글과 원격 캐시를 빼되, ?p=123 의 AP 단건 조회와 ?ids= 의 권한 있는 읽기는 유지한다
```

## 왜 — wp-env 실측 (2026-12-06)

| source_kind | 색인 행 | 원본 없음 | 비고 |
|---|---|---|---|
| post (`?p=`) | 72 | **64** | 영구삭제가 반영되지 않음. auto-draft 1건도 등록됨 |
| attachment (`?attachment_id=`) | 16 | 16 | `source_ref` 비었는지 함께 확인 |
| page (`?page_id=`) | 1 | 0 | 주석은 "page 는 등록 안 함"인데 들어와 있음 |
| note-post | 1 | 1 | |
| local-object (uuid 경로) | 38 | 0 | `wp_ax_local_objects` 38행과 1:1 |
| remote-object-cache | 103 | **95** | 캐시 행(`wp_ax_remote_objects`)은 8개 |

- 등록 시점: `save_post`(우선순위 100)마다, `post_status` 조건 없이(`axismundi_op_local_object_profile`은 revision·autosave만 거름).
- `status`를 넘기지 않아 기본 `public`. **trash가 `public`인 것은 의도**다(영구삭제 전 복원 가능 → 식별자 생존). 틀린 것은
  AP `/objects` 목록 SQL(`application-object-read.php` 201행)이 이 값을 공개 여부로 쓰고 origin도 거르지 않은 것 —
  익명 목록 15건 중 5건이 원격(`https://remote.example/notes/…`), 로컬 10건 중 2건이 `?p=1`·`?p=5`.
  한 번에 훑는 100행 예산을 이런 행이 써서 페이지 크기가 3·10·2로 들쑥날쑥하다.
- 원본보다 먼저 생기고 늦게 남는다. 고치려면 원본마다 등록·삭제 훅을 계속 맞춰야 하는데, 그게 틀어진 원인이다.

## 서버

### 1. `/objects` 목록 = 로컬 객체 원장

```txt
GET /axismundi/activitypub/objects            (AP, context 없음)
  읽는 곳     wp_ax_local_objects  — wp_ax_objects 를 읽지 않는다.  post·attachment·원격 캐시는 나오지 않는다
  필터        type · attributedTo · cursor.  **actor= 는 쓰지 않는다**(소유자): actor 는 Activity 의 속성이고,
              Object 가 누구 것인지는 attributedTo 다.  지금 목록이 받는 actor= (읽는 Actor 지정)는 없앤다
  커서        local_objects.id 내림차순.  SQL 에서 보이는 범위까지 거른 뒤 자른다 — 문서 단계에서 버리는 행으로
              페이지가 줄지 않게.  (지금의 "100행 훑고 20개" 예산은 걸러진 후보에만 쓴다)
```

**보이는 범위 (AP)** — Create 가 있든 없든 같다. 목록은 "누구의 객체인가"(attributedTo)로만 가른다:

```txt
요청                                         결과
attributedTo=<A>, 인증된 사용자가 A 로 행동 가능   A 의 객체 전부 (주소 없음·followers·명시 수신자·Public)  ← 컴포저 목록
attributedTo=<A>, 그 외(익명 포함)               A 의 Public 객체만
attributedTo 없음                              Public 객체만
삭제(tombstone)                                publicly_readable 이면 Tombstone 으로 (지금 규칙)
```

- **attributedTo 는 필터이지 권한이 아니다.** 앱 비밀번호로 인증된 사용자가 그 Actor 로 행동할 수 있는지(`axismundi_actors_can_act_as`)를
  서버가 확인한 뒤에만 비공개까지 연다. 값을 보냈다는 것만으로는 아무것도 열리지 않는다.
- 다른 Actor 의 비공개 객체를 팔로워·수신자 자격으로 읽는 것은 목록의 일이 아니다 — 단건 조회(§2 `?ids=`)와 inbox 의 일이다.
  그래서 목록 SQL 은 `attributed_to_uri_hash = A [AND publicly_readable = 1]` 로 끝나고, 수신자 색인은 필요 없다.
- 작성자 판정(행동 가능 여부)은 목록과 상세가 같은 함수를 쓴다.
- 원장은 이미 이 모델에 가깝다: `attributed_to_uri NOT NULL`, `publicly_readable`은 저장 때 addressing에서 계산
  (`axismundi_op_local_document_public`), 발행 상태 열은 없다(`published_at`은 AS `published` 시각). 발행 상태를 새로 만들지 않는다.
- **확인 1**: (a) `publicly_readable`이 Update로 addressing이 바뀔 때도 다시 계산되는지. (b) 복수 귀속(attributedTo 배열)일 때 `attributed_to_uri`
  한 열이 무엇을 담고, 편집 권한이 귀속된 Actor 전부인지.

### 2. 단건 조회는 그대로 (끊지 않는다)

```txt
GET <post 의 AP id>  (?p=123 등)        지금처럼 AP 문서.  색인 없이 wp_posts 에서
GET /objects/{uuid}                     지금처럼.  local_objects 에서 (삭제는 410 Tombstone, 지금 규칙)
GET /objects?ids=<URI,…>&actor=…        지금처럼 권한 있는 읽기.  **actor= 는 목록에서만 없애고 이 조회 계약은 유지한다.**
                                        둘은 다른 질문이다: 목록의 attributedTo = "누구에게 귀속된 객체를 찾나",
                                        ?ids= 의 actor = "누구의 권한으로 읽나".  후자를 attributedTo 로 바꾸면 수신자가
                                        자기에게 귀속되지 않은 객체를 읽는 경우를 표현할 수 없다.  URI 모양으로 원본을 바로 찾는다:
                                          uuid 경로(/objects/{uuid})      → wp_ax_local_objects
                                          ?p= · ?page_id= · ?attachment_id= → wp_posts (지금 프로필 함수로 id 재구성·대조)
                                          그 외                           → wp_ax_remote_objects.object_uri_hash
```

- 바뀌는 것은 "어디서 찾나"뿐, 응답 바이트는 같아야 한다. 감사에서 제거 전후 응답을 대조한다.

### 3. 색인 제거 — 호출을 모두 옮긴 뒤 테이블

삭제 전에 bare-token 전역 rg로 다시 센다(아래는 2026-12-06 기준, tests 제외).

| 파일:행 | 쓰는 것 | 옮길 곳 |
|---|---|---|
| `object-registry.php` 405·412·413 | `save_post`·`add_attachment`·`edit_attachment` 등록 훅 | 훅 제거 |
| `local-objects.php` 208·292 | 생성·삭제 때 등록 | 제거(원장 자체가 권위) |
| `remote-objects.php` 785 | 캐시 쓰기 때 등록 | 제거. `identity_id` 대신 아래 `uuid` |
| `remote-objects.php` 449·481 | 스키마 설치·v15 backfill | 새 마이그레이션으로 대체 |
| `application-object-read.php` 49·368 | `get_object_by_identity` | local_objects 직접 |
| `application-object-read.php` 203 | 목록 SQL | §1 |
| `application-object-read.php` 346 | `?ids=` 조회 | §2 |
| `object-read-api.php` 98 | id/URI 조회 | §2의 URI 분기 |
| `post-attribution.php`(OP) 48·109, (Activities) 129 | post 등록·조회 | `wp_posts` + 프로필 함수 |
| `tag-references.php` 201·273 | `local_object_profile` | 프로필 함수는 남긴다(id 재구성용). 등록만 뺀다 |
| `term-members.php` 55 | 색인 조인 | 원본 조인 |
| `admin-publishing-filters.php` 274 | 색인 조인(wp-admin 필터) | `wp_posts` 조건으로 |
| `integrations/activities.php` 27·35 | 등록 | 제거 |
| `axismundi-actors/includes/featured.php` 60·91 | URI 조회 | §2의 URI 분기 |
| `axismundi/v1/objects/{id}` 라우트 | 색인 숫자 id | 클라이언트에서 쓰는 곳 없음(rg 확인). 제거하되 보고에 명시 |

- `wp_ax_remote_objects`에 `uuid char(36)` 열을 더하고 **색인의 uuid를 그대로 옮긴다**(이미 나간 CMS 링크가 있다면 유지).
  색인 행이 없는 캐시 행은 새로 만든다. 그 다음 `identity_id`를 뗀다.
- 테이블 `wp_ax_objects`는 마지막에 drop. DB 버전 올림·minimum-version guard는 release train 규칙대로.
- 고아 행 정리는 drop으로 끝난다(따로 지우지 않는다).

### 4. Local Objects — 같은 경로에 `?context=`

```txt
GET /axismundi/activitypub/objects?context=view|edit
  context 없으면 §1 (AP)
  page · per_page(1~100, 기본 20) · type=Note,Video,…(≤10) · attributedTo=<Actor URI> · status=active|deleted|any(기본 active)
  audience=public|followers|direct   (addressing 으로.  direct = Public·followers 없이 명시 수신자만 또는 주소 없음)
  → JSON 배열 + X-WP-Total · X-WP-TotalPages.  Vary: Accept
GET /axismundi/activitypub/objects/{uuid}?context=view|edit
```

항목:

```txt
모든 context   uuid(local_uuid) · id(object_uri) · origin:"local" · type · status(active|deleted)
               public(publicly_readable) · attributed_to {uuid, id, name, preferred_username, icon} (Actor 원장에서, 없으면 id 만)
               name · summary(HTML, 원문) · excerpt(본문 앞 200자 텍스트) · media {url, media_type, width, height, duration}|null
               published(published_at) · link(사람용 URL|null)
모든 context   audience(public|followers|direct)  — 위 필터와 같은 판정
edit           activity_counts {create, update, delete} (이 object 를 가진 로컬 Activity 수 — 기록일 뿐, 노출과 무관) · version
               created_at · updated_at · deleted_at
상세 edit      document(원문 JSON, 그대로)  — 목록에는 넣지 않는다(Activities 와 같은 이유)
```

**보이는 범위 (CMS — 읽는 Actor 가 없다)**: WordPress 라우트는 앱 비밀번호로 들어온 **WordPress 사용자** 세션이다.
지금 어느 Actor 로 행동하는지가 없으므로 §1 의 addressing 표(followers·명시 수신자)를 쓸 수 없다 — 수신자는 Actor 단위이고
사용자는 Actor 가 아니다. 대신 Activities CMS 와 같은 규칙:

```txt
manage_options            전부(주소 없음·비공개·삭제 포함)
그 외 로그인 사용자         작성 Actor 가 이 사용자가 행동할 수 있는 Actor 중 하나인 객체 전부(axismundi_actors_can_act_as)
                          + Public 객체
익명                       Public 객체만 (context=view)
edit                      manage_options, 또는 그 객체의 작성 Actor 로 행동할 수 있는 사용자.  아니면 rest_forbidden_context
```

- 다른 Actor 가 받은 비공개 객체(내 Actor 가 수신자)는 CMS 에 나오지 않는다 — 그건 단건 조회·inbox 의 일이다.
- 복수 귀속이면 귀속된 Actor 중 하나라도 행동 가능하면 보인다 — 단일 `attributed_to_uri_hash` 열로 이걸 정확히 거를 수 있는지는
  확인 1(b) 결과를 보고 구현한다(못 거르면 보고 후 귀속 색인 등을 정한다).
- **`context=edit`는 관리용 읽기다.** 관리자가 원문·삭제 기록을 읽을 수 있다는 것이 C2S 에서 다른 Actor 를 대신해 Update·Delete 를
  보낼 수 있다는 뜻은 아니다. C2S 쓰기 권한은 지금 규칙(그 Actor 로 행동할 수 있는가) 그대로이고, 이 슬라이스는 쓰기를 만들지 않는다.
- SQL 로 거를 수 있다: `attributed_to_uri_hash IN (행동할 수 있는 Actor 들) OR publicly_readable = 1`. 문서 단계에서 버리는 행이 없다.

### 5. Remote Objects — CMS 전용 경로

원격 캐시는 우리가 발행하는 AP 문서가 아니다. AP id 네임스페이스 밖에 둔다.

```txt
GET /axismundi/v1/remote-objects?context=view|edit        manage_options 만 (캐시는 서버 운영 데이터)
  page · per_page · type · search(name·summary·object_uri) · host · attributedTo=<URI>
  state=fresh|stale|failed|any   (next_refresh_at · expires_at · failure_count 로)
GET /axismundi/v1/remote-objects/{uuid}?context=view|edit
```

항목:

```txt
모든 context   uuid · id(object_uri) · origin:"remote" · type · status(object_status) · attributed_to {uuid?, id, name?}
               name · summary · excerpt · media|null · sensitive(is_sensitive) · published · updated(remote_updated_at)
               url(human_url) · host
edit           cache {fetched_at, last_success_at, next_refresh_at, expires_at, last_accessed_at, failure_count, last_error_code,
                      etag, last_modified}
               in_reply_to · created_at · updated_at
상세 edit      document(payload_json, 그대로)
```

- 원격 컬렉션은 없다(proxy는 저장하지 않는다 — `proxy.php` 머리 주석). 목록 대상이 아니다.
- Refresh(다시 fetch)·Purge는 이번에 만들지 않는다. 다음 슬라이스.

## 코어 (Rust) + Tauri

```txt
ax_local_objects_list(connectionId, page, perPage, query{type[], attributedTo, status, audience}, fresh) → {items, total, totalPages, page, perPage, edit}
ax_local_object_get(connectionId, uuid)                                                          → {object, edit}
ax_remote_objects_list(connectionId, page, perPage, query{type[], search, host, attributedTo, state}, fresh) → 같은 틀
ax_remote_object_get(connectionId, uuid)                                                         → {object, edit}
```

- 응답 한도 안에서 끝나는지 감사(목록에 document 없음).
- fixture: `gui/src/app/wordpress/objects/local-objects.fixture.json`, `remote-objects.fixture.json` — Opus 초안을 Rust가 직렬화한
  실제 응답과 대조한다(Actors·Activities와 같은 방식). 모양이 다르면 Rust 쪽을 맞추거나 이유와 함께 보고.

## GUI (Opus)

- WordPress 라우트에 **Local Objects**(`/wordpress/objects`)·**Remote Objects**(`/wordpress/remote-objects`) 두 화면.
- Local: 타입·상태·Audience 칩, 작성 Actor는 검색 dialog(`actors/actor-picker-dialog`, 고른 Actor의 id를 attributedTo로). 행 = 타입 아이콘·이름/발췌·작성 Actor·
  audience 아이콘(공개/팔로워/지정). 상세 = 식별자(uuid·id), addressing, 미디어, 이 object의 Activity 목록
  (`/wordpress/activities?object=<id>`), "Open in ActivityPub".
- Remote: 상태(fresh/stale/failed)·호스트·검색. 상세 = 캐시 상태, "Open in ActivityPub".

## 받아들이는 기준

1. 익명 `/objects`에 post(`?p=`)·원격 id가 0건. 페이지 크기가 걸러지지 않은 후보 때문에 줄지 않는다.
2. 주소 없이 uploadMedia로 만든 Video: 작성 Actor 세션의 `/objects`에 나오고 다른 Actor·익명에는 안 나온다. Create로 보내도
   노출은 그 객체의 addressing이 바뀔 때만 바뀐다(Create 자체는 노출을 바꾸지 않는다).
3. `?p=123` AP 문서, `/objects/{uuid}`, `?ids=` 응답이 제거 전후 바이트 단위로 같다(감사).
4. `wp_ax_objects` 참조 0(bare-token rg, tests 포함), 테이블 drop, `wp_ax_remote_objects.uuid`가 옛 색인 uuid와 같다.
5. CMS 목록 4종(local view/edit, remote view/edit) fixture 대조 통과.

## 범위 밖

스테이징 배포(설치 버전·`itemProperties` 응답 확인 후 승인), Remote Refresh/Purge, CMS 편집(작성자 변경 포함 —
작성자 변경이 Update 를 누구 이름으로 보내는지는 그때 정한다), post id를 uuid 경로로 바꾸는 일(이미 나간 id).
