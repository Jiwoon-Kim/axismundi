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

### 0. 로컬 객체 원장 — 복수 귀속 (소유자 결정, 2026-12-06)

`attributedTo`는 스칼라가 아니다("one or more", Functional 아님, 배열은 순서 없음). 지금 원장은 `attributed_to_uri` 한 열이
권위 자리를 겸하고, C2S는 배열을 거절한다(Codex 확인 1(b): `local-objects.php` 152, `c2s-local-object.php` 128). 나눈다.
원칙은 이미 정해져 있다(복수 귀속 결정, 2026-11-09): **권위는 하나 — Create 의 actor = id 를 발급한 outbox 의 Actor,
귀속은 집합 — 객체의 attributedTo.** 공동저자의 수정은 2026-12-06 결정으로 바뀌었다 → 아래 "공동저자 Update".

```txt
wp_ax_local_objects
  authority_uri · authority_uri_hash      ← 지금 attributed_to_uri(·_hash) 를 이름만 바꿔 옮긴다.  NOT NULL.  outbox 의 Actor.
                                            Update·Delete 권한, "누가 발행했나"는 이것만 본다
wp_ax_local_object_attributions            ← 새 테이블.  attributedTo 집합
  local_object_id · actor_uri · actor_uri_hash
  PRIMARY KEY (local_object_id, actor_uri_hash) · KEY actor_uri_hash
```

- 불변식: 권위 Actor ∈ 귀속 집합(`as:actor` ⊂ `as:attributedTo`). 집합은 비지 않는다(작성자를 없앨 수 없다).
- 마이그레이션: 기존 행마다 귀속 1행(= 권위)을 채운다. 문서(`document_json`)는 바꾸지 않는다.
- C2S 생성: `attributedTo` 없음 → [outbox Actor]. 스칼라·배열 모두 받고, outbox Actor 가 들어 있어야 한다(없으면 지금처럼 거절).
  다른 Actor 를 함께 적는 것은 저장한다 — 동의 기구는 없으므로 편집 UI 에는 노출하지 않는다(2026-11-09 결정 그대로).
- C2S Update 로 `attributedTo`가 바뀌면 집합을 다시 쓴다. 권위는 바뀌지 않는다(바꾸는 것은 CMS 편집 슬라이스, 범위 밖).
- 읽는 자리는 질문으로 가른다 — 기계적 치환 금지. 권위 질문(권한·발행자) → `authority_uri`. 집합 질문("X 가 저자인가",
  `attributedTo=` 필터) → 귀속 테이블. 첫 원소·스칼라 캐스트로 권위를 읽지 않는다.
- `attributed_to_uri`를 쓰는 곳을 bare-token rg 로 모두 찾아 위 기준으로 하나씩 옮긴다(호출 목록을 보고에 남긴다).
- 문서 안 순서 정규화와 공동저자 Update 는 **후속 슬라이스**(아래 "후속 — 공동저자"). 이번 슬라이스는 지금 동작(공동저자 Update 거절)을 바꾸지 않는다.

**수신자 색인** — 비공개 객체의 열람 조건에 addressing 이 들어가므로(아래 §1), 목록 SQL 이 거를 수 있게 꺼내 둔다:

```txt
wp_ax_local_object_audience
  local_object_id · field(to|cc|bto|bcc|audience) · recipient_uri · recipient_uri_hash
  PRIMARY KEY (local_object_id, field, recipient_uri_hash) · KEY recipient_uri_hash
```

- 생성·Update 때 문서의 addressing 으로 다시 쓴다(`publicly_readable` 계산과 같은 자리, 같은 트랜잭션). 마이그레이션 때 기존 행을 채운다.
- `bto`·`bcc`도 넣는다 — 서버는 누가 볼 수 있는지 알아야 한다. 응답에 내보내는 조건은 §1의 "숨은 수신자" 규칙.
- `publicly_readable`은 그대로(`to`·`cc`의 Public). Public 은 이 테이블로 판정하지 않는다.

### 1. `/objects` 목록 = 로컬 객체 원장

```txt
GET /axismundi/activitypub/objects            (AP, context 없음)
  읽는 곳     wp_ax_local_objects  — wp_ax_objects 를 읽지 않는다.  post·attachment·원격 캐시는 나오지 않는다
  필터        type · attributedTo · cursor.  **actor= 는 쓰지 않는다**(소유자): actor 는 Activity 의 속성이고,
              Object 가 누구 것인지는 attributedTo 다.  지금 목록이 받는 actor= (읽는 Actor 지정)는 없앤다
  커서        local_objects.id 내림차순.  SQL 에서 보이는 범위까지 거른 뒤 자른다 — 문서 단계에서 버리는 행으로
              페이지가 줄지 않게.  (지금의 "100행 훑고 20개" 예산은 걸러진 후보에만 쓴다)
```

**보이는 범위** — Create 가 있든 없든 같다. AP 목록과 CMS(§4)가 같은 규칙을 쓴다.
"비공개"는 addressing(`to`·`cc`)에 Public 이 없는 것이다(`publicly_readable = 0`). 비공개 객체를 볼 수 있는 Actor X 는:

```txt
X ∈ attributedTo 집합                                         (저자는 본다)
X ∈ addressing (to · cc · bto · bcc · audience 의 URI)          (수신자는 본다)
권위 Actor 의 followers 컬렉션 ∈ addressing, 그리고 X 가 권위 Actor 를 팔로우 중(accepted)   (지금 actor_can_read 규칙)
```

세션은 WordPress 사용자(앱 비밀번호)다. 사용자가 행동할 수 있는 Actor 들(`axismundi_actors_can_act_as`) 중 하나라도 X 이면 보인다.
`attributedTo=<A>`는 그 위에 거는 필터("A 에게 귀속된 객체 — 공동저자 포함")다:

```txt
요청                       결과
attributedTo=<A>            A 에게 귀속된 객체 중 Public 이거나 위 조건을 만족하는 것   ← 컴포저 목록(A 로 행동하면 A 의 것 전부)
attributedTo 없음            Public 이거나 위 조건을 만족하는 것 전부
익명                         Public 만
삭제(tombstone)             publicly_readable 이면 Tombstone 으로 (지금 규칙)
```

- **attributedTo 는 필터이지 권한이 아니다.** 여는 것은 위 조건뿐이고, 값을 보냈다는 것만으로는 아무것도 열리지 않는다.
- SQL: `publicly_readable = 1 OR EXISTS(귀속 ∈ 내 Actor 들) OR EXISTS(수신자 ∈ 내 Actor 들) OR (followers 조건)`.
  followers 조건은 수신자 색인의 권위 followers URI + 팔로우 관계 조인. 문서 단계에서 버리는 행이 없게 한다 — 조인이 무거우면 보고.
- **읽기와 쓰기는 다르다.** 수신자·팔로워는 일반 목록·상세(AP, CMS view)를 읽을 수 있을 뿐이다. 그 이유만으로 관리용
  `context=edit`(원문·삭제 기록)나 C2S Update·Delete 권한을 얻지 않는다. edit 는 manage_options 또는 권위 Actor.
  쓰기: Delete·`attributedTo` 변경은 권위 Actor 만, Update 는 귀속 집합 전원(§0 "공동저자 Update").
  공동저자도 bto·bcc 는 아래 규칙대로 — 권위 Actor 자격이 아니면 보이지 않는다.
- **숨은 수신자(`bto`·`bcc`)는 자기 것을 그 Actor 자격으로 읽을 때만 보인다**(소유자 결정):
  WordPress 라우트에서는 권위 Actor 로 행동할 수 있는 사용자, ActivityPub 라우트에서는 proxyUrl 로 권위 Actor 로서 자기 객체를
  읽을 때. 그 밖의 사람(공동저자·수신자·팔로워, 권위 Actor 로 행동할 수 없는 관리자의 view)에게는 내보내지 않는다 —
  판정에만 쓴다. 지금 단건 읽기의 blind members(`axismundi_op_application_blind_members`)가 이 동작이다: 없애지 않는다(§2 대조 대상).
  manage_options 의 `context=edit`(관리용 원문)는 원문 그대로이므로 포함한다.
- **주소가 바뀌면 원문과 수신자 색인을 같은 트랜잭션에서 갱신한다.** 주소에서 빠진 Actor 는 다른 근거(저자·남은 주소·팔로워)가
  없으면 그 즉시 목록·상세에서 보이지 않아야 한다. 캐시된 목록 응답이 이걸 늦추지 않게 한다.
- 작성자 판정(행동 가능 여부)은 목록과 상세가 같은 함수를 쓴다.
- 원장은 이미 이 모델에 가깝다: `attributed_to_uri NOT NULL`, `publicly_readable`은 저장 때 addressing에서 계산
  (`axismundi_op_local_document_public`), 발행 상태 열은 없다(`published_at`은 AS `published` 시각). 발행 상태를 새로 만들지 않는다.
- **확인 1 결과(Codex, 2026-12-06)**: (a) Update 는 `publicly_readable`을 다시 계산한다(`to`·`cc` 기준). (b) 지금은 복수 귀속을
  저장하지 않는다 → §0 으로 바꾼다. C2S Update 의 "Create 이력 없으면 409"는 쓰기 경로 제약일 뿐 객체 상태가 아니다 — 목록에
  가져오지 않는다.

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
| `axismundi/v1/objects/{id}` 라우트 | 색인 숫자 id | Desktop IPC는 쓰지 않고 WordPress Capstone(`includes/assets.php`·`src/apps/frontend/app.js`)만 쓴다. **소유자 결정(2026-12-06): Capstone의 `/objects/{숫자 id}` 화면과 그 REST 호출을 걷어낸다**(JSON을 보여 주는 정도라 색인을 붙잡아 둘 이유가 못 된다). URI 기반으로 옮기지 않는다 — Capstone은 나중에 클라이언트 구조에 맞춰 다시 손본다. 그때도 앱 화면 주소와 조회할 AP IRI를 분리한다(원격 URL 전체를 경로에 넣지 않는다). 기존 AP id와 `?ids=&actor=`는 그대로. Capstone 화면 제거 → 숫자 라우트 제거 → 색인 제거 순서 |
| `axismundi/v1/objects/read?uri=\|id=` 라우트 (`object-read-api.php` 156) | 색인 전용 단건 읽기("Registry-only Object reads"), 원격 캐시도 색인 경유 | 클라이언트에서 쓰는 곳 없음. `id=`(색인 id)는 색인과 함께 없앤다. `uri=`는 서버 안 호출처를 rg로 찾아 보고 — 없으면 라우트째 제거, 있으면 §2 URI 분기로 |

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
               public(publicly_readable) · authority {uuid, id, name, preferred_username, icon} (권위 Actor, Actor 원장에서, 없으면 id 만)
               attributed_to [ 같은 모양 … ] (귀속 집합, 권위 포함, 순서 의미 없음)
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
그 외 로그인 사용자         §1 의 규칙 그대로 — Public, 또는 행동할 수 있는 Actor 가 저자·수신자·(팔로워 주소일 때) 팔로워인 객체
익명                       Public 객체만 (context=view)
edit                      manage_options, 또는 그 객체의 권위 Actor 로 행동할 수 있는 사용자.  아니면 rest_forbidden_context
```

- **`context=edit`는 관리용 읽기다.** 관리자가 원문·삭제 기록을 읽을 수 있다는 것이 C2S 에서 다른 Actor 를 대신해 Update·Delete 를
  보낼 수 있다는 뜻은 아니다. C2S 쓰기 권한은 지금 규칙(그 Actor 로 행동할 수 있는가) 그대로이고, 이 슬라이스는 쓰기를 만들지 않는다.
- SQL 은 §1 과 같다(같은 함수로). CMS 라고 해서 범위를 따로 짜지 않는다.

### 5. Remote Objects — CMS 전용 경로

원격 캐시는 우리가 발급한 AP id가 아니다. id 네임스페이스(`axismundi/activitypub`, 버전 없음) 밖, AP 클라이언트 응용 API
네임스페이스(`axismundi/activitypub/v1` — `/session`·`/types`·`/proxy`와 같은 곳)에 둔다. proxy는 읽어서 전달하고 캐시는 저장한다 — 짝이다.
`axismundi/v1`은 걷어낼 경로(`/objects/{id}`·`/objects/read`)가 모인 옛 네임스페이스라 새 경로를 두지 않는다.

```txt
GET /axismundi/activitypub/v1/remote-objects?context=view|edit        manage_options 만 (캐시는 서버 운영 데이터)
  page · per_page · type · search(name·summary·object_uri) · host · attributedTo=<URI>
  state=fresh|stale|failed|any   (next_refresh_at · expires_at · failure_count 로)
GET /axismundi/activitypub/v1/remote-objects/{uuid}?context=view|edit
```

`state` 판정은 GUI `cacheState()`(remote-objects-model.ts)와 같은 순서여야 한다 — 다르면 필터 결과와 행의 칩이 어긋난다:
`failure_count > 0` → failed. 아니면 `COALESCE(next_refresh_at, expires_at) <= now` → stale(같은 시각도 stale). 둘 다 NULL이면 fresh.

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

- **지금 원격 캐시를 목록으로 읽는 REST 경로는 없다.** 이 경로가 처음이다(`objects/read`는 색인 경유 단건 읽기라 §3에서 정리).
- 원격은 `attributed_to` 하나(객체)다 — 원격 캐시 기록은 단일 귀속일 때만 받는다(2026-11-09 결정).
- 원격 컬렉션은 없다(proxy는 저장하지 않는다 — `proxy.php` 머리 주석). 목록 대상이 아니다.
- Refresh(다시 fetch)·Purge는 이번에 만들지 않는다. 다음 슬라이스.

## 코어 (Rust) + Tauri

```txt
ax_local_objects_list(connectionId, page, perPage, query{type[], attributedTo, status, audience}, fresh) → {items, total, totalPages, page, perPage, edit}
ax_local_object_get(connectionId, uuid)                                                          → {object, edit}
ax_remote_objects_list(connectionId, page, perPage, query{type[], search, host, attributedTo, state}, fresh) → 같은 틀
ax_remote_object_get(connectionId, uuid)                                                         → {object, edit}
```

- 로컬 목록은 항상 `context=view`로 읽어 공개·수신 객체를 포함한다. 로컬 상세만 `edit`를 먼저 요청하고 권한이 없으면 `view`로 다시 읽는다. 원격 캐시 읽기는 계속 관리자 전용이다.
- 목록에 document는 없다. 로컬·원격 모두 name(200자)과 summary(300자)는 태그를 벗긴 미리보기이며 상세 원문에는 이 제한을 적용하지 않는다. 큰 요약을 가진 목록으로 응답 한도를 감사한다.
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
4. 복수 귀속: `attributedTo: [A, B]`로 만든 객체가 B 로 `attributedTo=<B>` 목록에 나오고, B 로는 Update 가 거절되며,
   A(권위)로는 된다. 기존 행은 귀속 1행씩 채워져 있다.
   비공개 객체(to: [C], Public 없음)가 C 로 행동하는 사용자에게는 목록에 나오고 D 에게는 안 나온다. bcc 수신자도 보지만
   그 응답에 bcc 는 없다. 권위 Actor 로 행동하는 사용자(WordPress)와 proxyUrl 의 권위 Actor 에게는 bto·bcc 가 있다. followers 주소 객체는 팔로우 중인 Actor 의 사용자에게만 나온다.
   Update 로 to 에서 C 를 빼면 C 의 사용자에게서 바로 사라진다. C 는 읽을 수 있어도 context=edit 는 거절된다.
5. `wp_ax_objects` 참조 0(bare-token rg, tests 포함), 테이블 drop, `wp_ax_remote_objects.uuid`가 옛 색인 uuid와 같다.
6. CMS 목록 4종(local view/edit, remote view/edit) fixture 대조 통과.

## 후속 — 공동저자 (이번 슬라이스 아님, 소유자 2026-12-06)

클라이언트 Objects 화면(§1~§5 + 코어/GUI)이 먼저다. 지금 다저자 객체를 만드는 UI 가 없어(편집 UI 미노출) 미뤄도 데이터가 쌓이지 않는다.
**다저자를 노출하는 UI·C2S 클라이언트보다 순서 정규화가 먼저** 들어가야 한다.

- **문서 안 순서는 정규화한다: 권위를 맨 앞, 나머지는 받은 순서.** AS2 배열은 순서가 없으니 재배열은 스펙 위반이 아니고,
  구현은 첫 원소를 저자로 읽는다(원본 측정 2026-12-06 — Misskey `getOneApId()` = `value[0]`, inbox Create 는
  `attributedTo[0] !== actor.uri`면 거부. Mastodon fetch 경로 `first_of_value()` = `value.first`, 그 host ≠ 객체 id host 면 버림).
  지금은 클라이언트 순서 그대로 저장하므로 `[B, A]`를 A 의 outbox 에 보내면 Misskey 가 Create 를 거부한다. 생성·Update 둘 다
  쓰는 자리에서 정규화하고, 기존 행은 한 번 backfill(문서만 바뀌고 집합은 그대로). 집합 1명이면 지금처럼 스칼라.

**공동저자 Update (소유자 결정, 2026-12-06)** — 객체 id 의 권위가 우리 서버에 있으니, 귀속 집합의 누구든 객체를 바꿀 수 있다.
연합 쪽 전달은 서버가 권위 이름으로 한 번 더 보내 맞춘다. 로컬과 원격에서 영향받는 인스턴스가 다를 수 있는 것은 페디버스의
원래 성질이라 받아들인다.

```txt
누가            경로                              허용
권위 Actor       C2S Update / Delete              지금 그대로
로컬 공동저자     자기 outbox 로 C2S Update          허용. Delete 는 불가(권위만)
원격 공동저자     S2S Update → 우리 inbox            허용(서명 Actor ∈ 귀속 집합, 객체 id 가 로컬). Delete 불가
```

- 공동저자 판정은 `authority_uri`가 아니라 귀속 테이블(서명·인증된 Actor URI 정확 일치). 버전 충돌은 지금의 409 그대로.
- `attributedTo`와 addressing(`to`·`cc`·`bto`·`bcc`·`audience`) 변경은 권위만. 공동저자의 Update 에 그 필드가 있으면
  422 `object.<field>: authority_only`. 권위 제거·타인 추가를 공동저자가 못 하게 하고, 공동저자는 bto·bcc 를 볼 수 없으니
  (§1 숨은 수신자) 보지 못한 수신자를 덮어쓰지 않게 한다. 공동저자 자기 탈퇴는 나중에 따로.
- 공동저자의 Update 는 그 Actor 의 활동으로 원장에 남는다(actor = 공동저자). 연합으로는 보내지 않는다 — 아래 재발행만 나간다.
- **전달용 재발행**: 공동저자 Update 로 문서가 바뀌면, 같은 트랜잭션 뒤에 서버가 actor = 권위 Actor 인 Update 를 하나 더 만들어
  객체의 현재 addressing 으로 보낸다(Activity 원장에 권위 Actor 의 것으로 기록 — id 가 있어야 역참조된다). 이유(원본 측정):
  Mastodon `update.rb`는 `Status.find_by(uri: object_uri, account_id: @account.id)`라 공동저자 actor 의 Update 를 거부도 없이
  무시한다. 어느 공동저자 Update 가 이 재발행을 일으켰는지는 원장에 기록하되, 내보내는 JSON 에 비표준 필드를 넣지 않는다.
- 원격 공동저자 S2S Update 수용은 그 다음 작업(절차만 정해 둔다). 후속 슬라이스의 첫 범위는 순서 정규화 → 로컬 공동저자 C2S Update + 재발행.
- **기록과 전달을 가른다**(Codex 검토 반영): 공동저자의 Update 는 실제 수정자의 활동으로 원장에 남기고, 연합에는 권위 Actor 명의의
  서버 생성 Update 만 보낸다. 전달본은 커밋된 객체 버전으로 만들고, 같은 수정이 재시도돼도(Idempotency-Key) 재발행은 한 번만 기록한다.
  우리 서버 안에서 수정자와 전달 주체를 구분해 추적할 수 있어야 한다.
- 받아들이는 기준(그때): `[B, A]`로 만들면 `[A, B]`로 저장, B 의 C2S Update 로 content 변경 + actor=A 재발행 1건(재시도해도 1건),
  B 의 Update 에 attributedTo·addressing 이 있으면 422 `authority_only`, B 의 Delete 403.

## 범위 밖

스테이징 배포(설치 버전·`itemProperties` 응답 확인 후 승인), Remote Refresh/Purge, CMS 편집(작성자 변경 포함 —
작성자 변경이 Update 를 누구 이름으로 보내는지는 그때 정한다), post id를 uuid 경로로 바꾸는 일(이미 나간 id).
