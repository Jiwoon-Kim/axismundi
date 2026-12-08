# BRIEF: Media Library 의 ActivityPub 투영 경로 제거 — 첨부는 core 투영 하나만

작성 2026-12-08, 같은 날 소유자 결정으로 확정. Codex 구현용. 범위 밖은 마지막 절.
다음 순서: 이 작업 → 공유 inbox 라이브피드(별도 브리프). 클라이언트가 공유 inbox 에서 처음부터 최종 모양의 Image 를 받게
하려는 순서다.

## 왜

- 소유자 판단: Media Library 플러그인이 ActivityPub 투영에 관여하는 것 자체가 잘못된 설계였다.
  Media Library 는 폴더·아카이브·사용처 색인 같은 자기 일만 하고, 첨부의 AS2 표현은 OP 의 core 투영 하나가 맡는다.
- 드러난 계기(2026-12-08 스테이징 dev.6): 스테이징은 Media Library 가 켜져 있어 첨부가
  `axismundi_op_media_attachment` 경로로 투영되고, 그래서 [BRIEF-POST-COLLECTION-BINDING.md](BRIEF-POST-COLLECTION-BINDING.md)
  의 likes·shares 바인딩이 첨부에 붙지 않는다(`?attachment_id=11003` 이 여전히 쿼리 URL). wp-env 는 Media Library
  가 꺼져 있어 감사가 이 경로를 한 번도 지나지 않았다.

## 결정 (소유자)

1. **첨부는 Media Library 가 켜져 있든 꺼져 있든 core 투영 하나**(`axismundi_op_core_attachment_transform` /
   `axismundi_op_core_attachment_visible`)로 나간다.
2. **Article 첨부는 core 경로 그대로.** 대체 작업 없음 — wp-env(Media Library 꺼짐) 실측으로 이미지 블록·대표 이미지가
   있는 글의 `image`·`attachment` 가 `?attachment_id=` Image(url·mediaType·width·height)로 이미 나온다.
   wp_posts 쪽에 새 예산을 쓰지 않는다.
3. **used-in 은 제거.** 이미 광고된 used-in URL 이 404 가 되는 것을 소유자가 받아들였다.
4. **`sensitive` 는 OP 의 `_ax_op_sensitive` 하나로 통일**(지금 post 에만 등록, `post-settings.php:10`).
   attributedTo(`_ax_op_attributed_to`, post·attachment 공통 등록·해석) 와 같은 모양으로 만든다:
   - OP: 같은 키를 `attachment` 에도 등록하고, core 첨부 투영이 이 키로 `sensitive` 를 낸다.
   - Media Library: 자기 UI(`includes/sensitivity.php`)와 Media RSS(`includes/feeds.php`)가 `_ax_media_sensitive`
     대신 `_ax_op_sensitive` 를 읽고 쓴다.
   - **이전 규칙: 새 키가 없는 첨부만** 옛 `_ax_media_sensitive` 값을 옮긴다. 새 키에 명시적으로 `0` 이 있으면 옛
     플래그가 다시 켜지 않는다. 스테이징 대상은 `_ax_media_sensitive=1` 1건(ID 7822).
   - 흐림·가림 같은 해석은 이번 범위 밖(나중에 테마·클라이언트). 서버는 플래그만 발행.
5. **이미지 렌디션 목록은 OP core 투영으로 옮겨 보존한다**(2026-12-08 Codex 실측 후 소유자 결정).
   실측: 걷어내기만 하면 이미지 `url` 이 "원본 + 축소본 여러 개 + HTML 링크"에서 "원본 Link 하나"로 줄어든다
   (11003: 축소본 4개, 7822: 2개 소실). 그래서:
   - **독립 첨부 문서의 `url`**: 원본 Link + WordPress 등록 크기 **`thumbnail`·`medium`·`large`**(설정 → 미디어의
     Thumbnail/Medium/Large size) Link 들. 각 Link 에 `href`·`mediaType`·`width`·`height`(있으면 `size`).
     같은 href 이거나 같은 크기면 하나만. 원본보다 큰 크기는 만들지 않는다(WP 가 생성하지 않은 크기는 없는 것).
   - **HTML 링크(첨부 페이지)는 기본으로 `url` 에서 뺀다.** core 는 첨부 페이지를 파일 URL 로 리디렉션하므로(실측 301)
     광고할 가치가 없다.
   - **`icon`**: 위 렌디션 중 `thumbnail` 을 `Image`(href 대신 `url`, `mediaType`·`width`·`height`)로 지정한다.
     새 파일·새 저장소가 아니라 이미 광고하는 렌디션 중 미리보기용 하나를 가리키는 힌트. `thumbnail` 이 없으면 생략.
     첨부가 공개 투영을 통과한 뒤에만 붙는다(투영 안에서 만들어지므로 자연히 그렇다).
   - **선택 로직은 OP 소유로 새로 쓴다.** 지금 렌디션 선택은 Media Library 함수(`axismundi_media_federation_renditions`,
     `axismundi_media_federation_renditions_allowed`)에 있어서 OP 가 그대로 부를 수 없다(결정 1과 어긋남).
     크기별 URL 은 `wp_get_attachment_image_src( $id, $size )` 처럼 WordPress 가 주는 값을 쓴다 — 스테이징(WP.com
     Atomic)에서는 Photon 이 가상 렌디션 URL 을 준다. OP 의 `local-media.php` 가상 호스트 필터
     (`axismundi_media_federation_virtual_hosts`)와 기존 Photon 처리 결론("virtual 렌디션 수용")을 따른다.
   - **다른 문서에 임베드된 미디어**(Article 의 `image`·`attachment`)는 지금 core 경로처럼 URL 하나. 목록은 독립 첨부 문서에만.
   - 비디오·오디오·문서는 지금처럼 원본 하나(트랜스코딩 없음). 실측에서 core 가 비디오에 `width`·`height`·`duration` 을
     더 내는 것은 유지.
   - Media Library 의 `axismundi_media_federation_renditions_allowed` 가 첨부별로 렌디션 광고를 끄는 설정이라면, 그 설정이
     실제로 쓰이는지(스테이징 건수) 보고하고 OP 로 옮길지는 소유자 결정. 지금 데이터에 없으면 옮기지 않는다.
6. **폴더·아카이브·사용처 색인은 남긴다.** 걷어내는 것은 OP 가 Media Library 를 거쳐 AS2 를 만드는 경로뿐.
   나중의 폴더 연합(공유 폴더)은 Media Library 투영을 되살리는 게 아니라 OP 컬렉션으로 새로 설계한다.

## 걷어낼 것 (`includes/integrations/media-library.php` 기준, 2026-12-08 목록)

| 무엇 | 지금 하는 일 |
|---|---|
| 객체 transformer `axismundi-media-attachment` | Media Library 가 있으면 core 대신 첨부를 투영(`sensitive`, 권리 어휘, 렌디션 링크, used-in) |
| `axismundi_op_post_article` 필터 `axismundi_op_media_enrich_article`(우선순위 8) | Article 의 `image`·`attachment` 를 Media Library 관계 색인에서 채움 |
| `axismundi_op_attachment_descriptor_visible` 필터 `axismundi_op_media_descriptor_visible` | core 가 블록에서 읽은 미디어를 Media Library 등급·잠금 게이트로 다시 거름 |
| used-in 컬렉션 계약·transformer·라우트 | 첨부의 역방향 사용처 컬렉션(AP 읽기 라우트) |
| 미디어 어휘 등록 `axismundi_op_register_media_vocabulary` | 권리·작성자 등 확장 term |
| 필터 `axismundi_op_media_attachment_actor_uri` | Media Library 경로의 귀속 기본값. 기본값이 같은 저장 메타라 결과 차이 없음, 실제 코드에서 거는 곳 없음 |

바깥 소비자도 같이 정리한다:

- **Note** `includes/attachments.php`·`includes/federation.php` 가 `axismundi_op_media_library_available`,
  `axismundi_op_media_attachment_descriptor`, `axismundi_op_media_subject_descriptors` 를 부른다. core 투영 쪽
  descriptor 로 옮기거나, 없으면 그 분기를 걷는다. (스테이징엔 Note 가 없지만 wp-env 엔 있다.)
- 감사:
  - `tests/audit-media-library.php` 는 대부분 걷어낼 계약을 검사한다. 남길 것만 남기고 정리.
  - `tests/audit-media-library.php`(74·323행)와 Note `tests/audit-note-attachments.php`(40행)는
    `axismundi_op_media_attachment_actor_uri` 필터로 귀속을 흉내 낸다 → 실제 메타 `_ax_op_attributed_to` 로 세팅하게 바꾼다.
  - `audit-local-object-is-deleted.php`, `audit-vocabulary-context-registry.php` 의 Media Library 언급도 확인.

## 남길 것 (AP 투영이 아님)

- `local-objects.php` 의 `axismundi_media_relations_replace(...)` 호출: C2S 로컬 객체가 쓰는 미디어를 Media Library
  사용처 색인(`wp_ax_media_relations`)에 기록하는 쓰기. Media Library 화면용 데이터라 유지.
- `local-media.php` 의 `axismundi_media_federation_virtual_hosts` 필터: 이름은 media 지만 OP 소유(Photon 가상 렌디션
  호스트). 유지.
- Media Library 의 폴더·아카이브·첨부 페이지 옵션·rewrite·사용처 색인.

## 먼저 실측할 것 (구현 전, 보고 후 진행)

스테이징(읽기 자유)에서 같은 첨부·글을 두 경로로 비교해 **차이 목록**을 먼저 보고할 것:

- 첨부 몇 건(Image, Video, Document, `sensitive` 인 ID 7822)과 미디어가 들어간 Article 몇 건.
- 방법: 같은 첨부에 `axismundi_op_media_attachment_transform()` 과 `axismundi_op_core_attachment_transform()` 을 각각
  뽑아 필드 단위 diff(쓰기 없음). Article 은 enrich 필터를 뺀 결과와 비교.
- 특히: `url`(렌디션 링크·크기), `sensitive`, Article 의 `image`/`attachment`, `name`/`summary`, 권리 term.
- used-in URL 이 실제로 어디에 광고돼 있는지(문서 속성·건수).

스테이징 실측(2026-12-08): 첨부 2,838건 전부 Media Library 등급 `public`, 잠금 게이트 0건, `sensitive` 1건(7822).
그래서 **공개 범위는 바뀌지 않는다**. 잃을 수 있는 것은 표현이고, 위 diff 로 확인한다. 결정 4로 `sensitive` 는 잃지 않는다.

**Codex diff 결과(2026-12-08, 읽기 전용, 바인딩 생성 필터는 요청 범위에서 빼고 비교):** 이미지 11003 원본+축소본 4+HTML →
원본 하나, 7822 원본+축소본 2+HTML → 원본 하나(+`sensitive`·자동 요약 소실), 비디오 7731·문서 7664 원본+HTML → 원본 하나
(비디오는 core 가 width·height·duration 추가), Article 3건 `image`·`attachment` 차이 없음(1건 `contentMap` 차이 — 원인 보고할 것),
비교한 첨부 4건 모두 `usedIn` 광고 중. → 결정 5(렌디션 보존) 추가.

**Codex 질문(Media Library 비공개·잠금·위치 숨김을 OP 플래그로 이관할지)에 대한 답(2026-12-08 소유자): 이관하지 않는다.**

- Media Library 의 `private` 등급·폴더 비밀번호는 `wp/v2/media`(core REST)와 첨부 HTML 페이지를 가로채는 설정이다.
  ActivityPub 공개 판정과는 별개다. 제거 후 AP 공개 판정은 WordPress 기준(`axismundi_op_core_attachment_visible`) 하나다.
  `descriptor_visible` 필터를 걷어낼 때 이 등급을 OP 로 옮겨 오지 않는다. 스테이징은 `private` 0건·잠금 폴더 0/51이라 실제 변화도 없다.
- 위치: core 첨부 투영은 `location` 을 내지 않는다(OP `post-article.php` 에 위치 출력 없음, 2026-12-08 grep).
  EXIF GPS 읽기는 Media Library 가 아니라 **Geodata** 플러그인(`axismundi-geodata/includes/attachment-gps.php`)에 있다.
  Geodata 의 공개 GeoJSON 은 자체 opt-in(`axismundi_geodata_is_public`)과 공개 부모를 요구한다.
  Media Library 의 `_ax_media_geo_visibility`(스테이징 `hidden` 3건)는 편집 필드만 있고 읽는 코드가 없다. 그러니 제거로 새는 위치는 없다.
- 이미지 객체에 위치 같은 속성을 더하는 것은 "투영에 속성 추가"다. 나중에 OP 확장점으로 재설계하며, 이 작업 범위가 아니다(아래 범위 밖).

## 확인 (끝났다고 볼 기준)

- Media Library **켠 상태와 끈 상태 둘 다**에서 같은 첨부의 공개 판정·문서·likes·shares IRI 가 같다.
  `audit-post-collection-bindings.php`·`audit-attachment-proxy.php`·`audit-core-attachment.php` 를 Media Library 활성
  상태에서도 통과(wp-env 에서 켜고 돌린 뒤 원래대로 끔).
- `_ax_op_sensitive` 가 attachment 에 등록되고 core 첨부 문서에 `sensitive` 로 나온다. Media Library UI·Media RSS 가 같은
  값을 읽고 쓴다. 이전은 새 키가 없는 첨부만(새 키 `0` 인 첨부에 옛 `1` 을 두고 돌려 그대로 `0` 인지 감사).
- used-in 라우트가 등록되지 않는다.
- 이미지 첨부 문서의 `url` 이 원본 + `thumbnail`·`medium`·`large`(생성된 것만), HTML 링크 없음. `icon` 이 `thumbnail` 을
  가리키고, `thumbnail` 이 없는 첨부(작은 원본 등)는 `icon` 생략. 스테이징 11003·7822 를 배포 전 diff 와 다시 비교해
  축소본이 보존됐는지 확인(Photon 가상 URL 포함).
- Note 의 미디어 descriptor 가 깨지지 않음(wp-env Note 활성).
- 위 실측 차이 목록에서 소유자가 받아들인 것 외의 손실 없음.

## 릴리즈

Media Library 는 wp.org SVN 배포가 승인된 플러그인이다(계획 단계 아님). 이 작업으로 Media Library 쪽 코드(`sensitive` 키 이전, Media RSS)가
바뀌면 Media Library 버전을 올린다. 배포는 나중에 스테이징과 SVN 을 같이 한다(SVN 은 릴리즈 ZIP 기준으로 동기화). 이 브리프의 작업은
구현·감사까지이고, 배포는 소유자 지시 때 한다. 보안 블로커는 아니다.

## 범위 밖

- `sensitive` 해석(흐림·가림) — 테마·클라이언트.
- Media Library 플러그인의 다른 코드 정리(OP 연동용 public API 가 남는다면 그대로 둠).
- 스테이징에서 Media Library 비활성화(필요 없어짐).
- 공유 inbox 라이브피드(다음 브리프).
- 첨부 이미지 객체의 위치(`location`) 등 속성 확장: Geodata ↔ OP 투영 확장점 재설계 대상. `_ax_media_geo_visibility` 정리도 그때.
- Media Library `private`·잠금을 AP 판정으로 옮기는 일(하지 않기로 함, 위 답 참고).
