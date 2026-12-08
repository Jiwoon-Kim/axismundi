# BRIEF: wp_posts(post·attachment)의 likes · shares 를 `/collections/{uuid}` 로

작성 2026-12-08. 소유자 결정 + wp-env 실측을 Codex 구현용으로 정리. 범위 밖은 마지막 절.
선례: [BRIEF-LOCAL-OBJECT-COLLECTIONS.md](BRIEF-LOCAL-OBJECT-COLLECTIONS.md) (C2S 로컬 객체 쪽, 구현 완료).

## 왜

- 로컬 객체의 컬렉션은 레지스트리(`wp_ax_ap_collections`)에 있고 `/collections/{uuid}` 로 광고된다.
  wp_posts 는 `local_uuid` 가 없어 `objects/likes?object=<URI>` 쿼리 id 로 폴백한다(`reactions.php`
  `axismundi_op_object_likes_url`). 같은 likes 인데 하나는 레지스트리 안, 하나는 밖이다.
- 다음 단계인 CMS Collections 화면(`/collections?context=edit`, 레지스트리 읽기 전용)이 로컬 객체와 wp_posts 를
  같은 행으로 보여 주려면 wp_posts 컬렉션도 레지스트리에 있어야 한다.
- 이 결정은 위 선례 BRIEF 의 "wp_posts 는 쿼리 id 그대로, 통합 제안하지 않는다"를 **바꾼다**(소유자, 2026-12-08).
  단 "객체 id 공간 통합"이 아니라 **컬렉션 id 만** 레지스트리로 들인다. 객체 정본은 계속 wp_posts.

## 결정 (소유자)

1. **중계(바인딩) 계층을 둔다.** wp_posts 에 직접 붙이지 않는다. 대상은 `post_type` 이 `post`·`attachment` 인
   글만(허용 목록은 이 계층이 쥔다). 범위는 **likes·shares**.
2. **바인딩은 원본 상태를 복사하지 않는다.** publish/trash/private/draft 는 읽을 때마다 wp_posts 에서 본다.
   (`ax_objects` 가 원본과 어긋났던 지점 — 다만 `ax_objects` 는 PWA 링크용 식별자 색인으로 목적이 다르고, 여기서
   가져오는 교훈은 "상태 복사 금지" 하나다.)
3. 바인딩이 기억하는 것은 wp_posts 가 답할 수 없는 사실뿐이다:
   - 이 `collection_uuid` 가 post N(URI U)의 likes/shares 라는 것
   - post N 이 **영구삭제됐다는 것**(`deleted_at`)
4. wp_posts 쪽에 새 uuid(`wppost_uuid` 류)를 만들지 않는다. 바깥에 보이는 정체성은 `collection_uuid` 하나다.
   레지스트리는 `object_uuid`(로컬 객체)와 별도 열 `post_id`(wp_posts)로 이름공간을 가른다.
5. 생애:
   | 상태 | 글 URI | 정식 `/collections/{uuid}` 와 옛 별칭 |
   |---|---|---|
   | publish(attachment 는 공개 판정 통과) | 문서, likes·shares 광고 | 멤버 |
   | trash · draft · private 등 비공개 | 비공개(지금처럼) | 글을 따라 닫힘. **uuid 유지** |
   | 다시 공개 | 문서 | **같은 uuid** 로 광고 회복, 닫힌 동안 쌓인 멤버도 보임 |
   | 영구삭제 | **404 유지(글 Tombstone 없음)** | `Tombstone`, `formerType` = 실제 광고했던 타입 |

## 실측 (wp-env, 2026-12-08)

스크립트: post 와 attachment 각각 공개 → Like → trash → (다른 Actor) Like → 복원 → (post 는 재공개) → 영구삭제.
Like 는 bridge actor inbox 콜백(`axismundi_activitypub_bridge_receive_actor_inbox`)에 서명 검증만 건너뛰고 넣음,
발신자는 wp-env 에 캐시된 원격 Actor 둘. 측정 후 원장 행·inbox 멤버십 삭제(잔여 0 확인).

| 단계 | 투영 | 광고 likes | 별칭 GET | 원장 Like | proxy POST |
|---|---|---|---|---|---|
| post 공개 | 문서 | 쿼리 URL | 200, total 1 | 1 | 200 |
| post trash 중 Like | — | — | — | **202, 기록됨** | — |
| post trash | `ax_op_not_public` | (계산은 됨) | **500** `ax_op_not_public` | 2 | 404 `ax_op_proxy_refused` |
| post untrash | **draft** 로 돌아옴 | | 500 | 2 | 404 |
| post 재공개 | 문서 | 쿼리 URL | 200, **total 2** | 2 | 200 |
| post 영구삭제 | — | | 404 `ax_op_likes_not_found` | 2(원장 행은 남음) | 404 |
| attachment 공개 | 문서, **`likes` 없음** | | 200, total 1 | 1 | **404 `ax_op_proxy_refused`** |
| attachment trash | `ax_op_not_public` | | **500** | 2 | 404 |
| attachment untrash | inherit 로 돌아옴, 문서 | | 200, total 2 | 2 | 404 |
| attachment 영구삭제 | — | | 404 | 2 | 404 |

읽는 법:

- **trash 중 원격 Like 는 수락·기록되고, 다시 공개하면 멤버로 보인다.** 결정 5의 "닫힌 동안 쌓인 멤버도 보임"이
  현재 수신 정책으로 성립한다. 수신 정책은 바꾸지 않는다.
- untrash 는 WordPress 기본대로 post 를 **draft** 로 돌린다(attachment 는 inherit). "복원"은 재공개까지다.
  draft 동안에도 uuid 는 같다(post_id 가 같으므로).
- 영구삭제 뒤에도 원장의 Like 행은 남는다. Tombstone 컬렉션은 멤버를 내보내지 않는다.
- 같은 Actor 의 Like 두 건은 컬렉션에서 1로 센다(Actor 당 하나, 기존 규칙). 측정은 서로 다른 Actor 로 했다.

실측에서 나온 기존 결함(이번에 같이):

- **비공개 글의 별칭 likes GET 이 500.** 5xx 가 아니어야 한다. 정식 IRI 와 같은 판정·같은 상태 코드를 쓴다
  (로컬 객체의 비공개 `/collections/{uuid}` 응답과 맞출 것).
- **attachment 문서에 `likes` 가 광고되지 않는다**(별칭은 응답함). 결정 1에 따라 attachment 도 likes·shares 를
  광고한다. 공개 판정은 기존 `axismundi_op_core_attachment_visible`.

원인 미확인(조사만, 고칠지는 보고 후):

- **공개 attachment 를 proxyUrl 로 POST 하면 404 `ax_op_proxy_refused`**(post 는 200). 클라이언트가 첨부 객체를
  proxy 로 못 읽는다는 뜻이라 원인을 보고해 줄 것.

## 구현 요청

### A. 레지스트리 (Activities `collections.php`)

- `wp_ax_ap_collections` 에 `post_id bigint unsigned NULL` + `UNIQUE(post_id, kind)`. 로컬 객체 행은
  `object_uuid` 만, wp_posts 행은 `post_id` 만 채운다. 스키마 버전·설치 검증 갱신.
- `resolve()` 가 post 행을 돌려줄 수 있게 하고, 읽기는 기존 `axismundi_act_object_collection_read` 필터처럼
  OP 에 위임한다(Activities 는 wp_posts 를 모른다).

### B. 바인딩 (OP)

- 새 테이블(이름 제안 `wp_ax_op_post_objects`, 바꿔도 됨): `post_id` PK, `post_type`, `object_uri`,
  `object_uri_hash`, `deleted_at NULL`, `created_at`. **status 열 없음.**
- 행 생성 시점: 글을 **처음 공개 투영할 때**(likes·shares IRI 를 처음 계산할 때). 로컬 객체의
  `object_path( …, true )` 와 같은 지연 생성. `save_post` 에서 미리 만들지 않는다(draft·auto-draft 는 행 없음).
  백필은 필요 없다(공개 글은 다음 투영 때 생김) — 필요하다고 판단되면 근거와 함께.
- `object_uri` 는 행 생성 때 고정. 같은 `post_id` 인데 계산한 URI 가 다르면(테이블 비움·import 로 id 재사용)
  새 글로 보지 말고 오류로 드러낸다.

### C. 영구삭제 → Tombstone (Codex 지적 반영)

- **삭제가 성공한 뒤에만 확정한다.** 삭제 전 훅에서 식별자를 확보하고, `deleted_post` 처럼 DB 삭제가 끝난 뒤의
  훅에서 `deleted_at` 을 찍는다. 중간에 실패하면 살아 있는 글의 컬렉션이 Tombstone 이 되면 안 된다.
  `wp_delete_post` 와 `wp_delete_attachment` 는 경로가 다르니 **post·attachment 각각** 훅 순서를 확인하고 감사에 넣는다.
- 바인딩 행이 없는 글(한 번도 공개 투영되지 않은 글)은 아무것도 하지 않는다.
- Tombstone 응답: `formerType` 은 그 컬렉션이 실제로 광고했던 타입(`OrderedCollection` 이면 그 값).
  `deleted` 시각 포함. 410 여부는 기존 규칙(Tombstone 본문을 낼 때만 410)을 따른다.
- 글 URI 자체는 404 유지(글 Tombstone 은 하지 않는다).

### D. 광고와 별칭

- 바인딩이 있으면 문서의 `likes`·`shares` 는 정식 `/collections/{uuid}`.
- 이미 광고된 `objects/likes|shares?object=<URI>` 는 별칭으로 계속 응답. **정식 IRI 와 별칭은 같은 공개·삭제
  판정**을 쓴다 — 정식에서 닫혔는데 별칭으로 멤버가 보이면 안 되고, 영구삭제 뒤 별칭도 같은 Tombstone(또는 같은
  판정 결과)을 낸다.
- 멤버 공개 정책·임베드 형식·`totalItems` 계산은 로컬 객체 BRIEF 의 C 절과 같다(같은 함수면 그대로).
- proxy 로컬 라우팅은 `/collections/{uuid}` 를 이미 안다 — post 의 새 IRI 가 proxyUrl 로 열리는지 실측.

## 확인 (끝났다고 볼 기준)

post 와 attachment 각각 한 바퀴: 공개 → trash → 복원(post 는 재공개) → 영구삭제.

- 공개 문서의 likes·shares 가 `/collections/{uuid}`, 복원 전후 **uuid 동일**.
- 닫힌 동안 정식 IRI 와 별칭 **둘 다** 멤버를 내보내지 않고, 5xx 가 없다.
- 닫힌 동안 받은 Like 가 재공개 후 멤버로 보인다.
- 영구삭제 뒤 정식 IRI 는 Tombstone(`formerType` 정확), 별칭도 같은 판정, 글 URI 는 404.
- 삭제가 중간에 실패하는 경우(훅에서 강제 실패) Tombstone 이 찍히지 않는다.
- 같은 `post_id` 에 다른 URI 가 오면 오류.
- 감사 스크립트(`tests/audit-*`)에 위 계약. 측정 때 inbox 주입: `WP_REST_Request('POST','/inbox')` 에
  `set_url_params(['uuid'=>수신 Actor uuid])` + JSON 본문으로 `axismundi_activitypub_bridge_receive_actor_inbox()` 를
  직접 호출(서명 검증은 permission 단계라 건너뜀). 발신 Actor 는 `wp_ax_actors` 에 캐시된 원격 Actor 여야 한다
  (아니면 `ax_bridge_inbox_actor`). proxy POST 는 `X-WP-Nonce: wp_create_nonce('wp_rest')` 필요.

## 범위 밖 (따로)

- wp_posts 의 `replies` 를 레지스트리로 옮길지(이번엔 likes·shares 만).
- 글 URI 의 Tombstone(영구삭제 뒤 404 → Tombstone 은 공개 URL 응답 변경이라 별도 결정).
- CMS `/collections?context=edit` 목록·상세(다음 단계, 이 작업이 끝나야 wp_posts 행이 보인다).
- Bridge 송수신 기록 REST(그 다음 단계).
- page 등 다른 post type(지금 투영 정책상 대상 아님).
