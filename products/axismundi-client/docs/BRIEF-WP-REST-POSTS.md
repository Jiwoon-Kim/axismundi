# Brief — WordPress REST 두 번째 슬라이스 (연결 상세 · Posts 읽기)

> **범위**: 코어(Rust) + Tauri 명령 + GUI. 첫 슬라이스([BRIEF-WP-REST-FIRST-SLICE.md](BRIEF-WP-REST-FIRST-SLICE.md))의 결정·경계를
> 그대로 잇는다. 실측은 [INTEROP-WP-REST.md](INTEROP-WP-REST.md). 코어 동작 근거는 wp-env 의 WordPress 7.1.x 소스.

2026-11-29 작성, 같은 날 읽기 전용으로 범위 축소(소유자 — 쓰기는 후속). "소유자 결정"·"있는 것"은 확정, "지시"는 착수 지시다. 측정이 지시와 어긋나면 멈추고 보고한다.

## 먼저 처리 (첫 슬라이스에서 넘어온 것, Codex)

```txt
1 업로드 시간 제한   업로드 요청만 timeout_global(30s) 을 풀고 연결·응답 대기 제한을 따로 길게.  근거: wp-env 에서 13 MB
                     PNG 가 18.4 s(렌디션 실제 생성) — 30 s 의 60 %.  초과하면 저장됐는데 unknown 이 된다
2 전송 오류 원인     wp_get 의 map_err(|_| …) 가 TLS·DNS·프록시 원인을 버린다 → message 에 남긴다(URL 에 자격증명 없음)
3 발견 필드          discovery 의 WordPress 결과에 application_passwords: Option<String>
                     (REST 인덱스 authentication["application-passwords"].endpoints.authorization).  GUI 는 받을 준비 됨
4 P3 두 개           Me::from_result 에 "키 없음 = 모름" 근거 주석(allcaps 는 user_has_cap·슈퍼 관리자를 안 담음),
                     5xx 뒤 id 로 되살린 Ready 에 recovered 표시(렌디션이 비었을 수 있음)
```

## 소유자 결정

```txt
범위     ① Settings › Connections › 연결 › WordPress 상세(읽기 전용) → ② /wordpress/types/:type 목록 → 앱에서 읽기 → 원본 보기.
         이번 타입은 post · jetpack-portfolio (아래 "타입" 절, 2026-11-29 소유자).
         **쓰기 없음**: 새 초안·글 수정·대표 이미지 지정·미디어 편집은 이번 범위 밖(2026-11-29 소유자).  Media 화면은 그대로
합격     ① 연결 상세 5탭이 REST 루트·발견 방식·현재 사용자·역할·권한·wp/v2 리소스와 라우트·네임스페이스 원문을 보여 주고,
         열어도 활성 연결이 바뀌지 않는다 → ② 같은 화면에서 Posts 와 Portfolio 를 각각 열어 목록(상태 칩 — 권한 있으면 임시글
         포함 · 검색, Posts 는 카테고리도)에서 고른다 → ③ 상세에서 정제한 content.rendered 로 읽는다 → ④ "원본 보기"가 글의 link 를
         시스템 브라우저로 연다.  Portfolio 를 광고하지 않는 사이트(wp-env)에서는 그 메뉴가 없다
순서     연결 상세 → types → Posts·Portfolio 목록·읽기.  그다음 statuses·settings·search 중 필요한 것, 쓰기는 그 뒤, 편집기 때 blocks·
         block-renderer.  pages·comments 는 범위 밖.  ActivityPub 클라이언트는 WP REST 를 몇 가지 더 한 뒤
라우트   /wordpress/types/:type · /wordpress/types/:type/:id.  연결 id 는 URL 에 넣지 않는다 — Mail·Contacts 처럼 활성 연결을
         따른다(소유자, 2026-11-29).  /wordpress/media 는 그대로(attachment 를 types 로 여는 별칭은 타입 내비가 필요할 때).
         WordPress 내부 내비게이션(Posts · Portfolio · Media)을 붙인다.  레일 항목은 여전히 "WordPress" 하나
경계     JMAP·AP 와 저장 모델을 섞지 않는다(첫 슬라이스와 같음).  Users 관리 화면 없음 — users/me 의 id 만("내 글")
검증     designbusan.ai.kr 와 wp-env 둘 다 읽기만
```

## 연결 상세 (Settings) — 시안의 5탭으로 (소유자, 2026-11-29)

처음엔 탭을 덜어내려 했으나 소유자가 시안 구조로 정했다: **Overview · Current user · Resources · Routes · JSON**.
처음 시안의 User · Capabilities 는 같은 users/me 한 번의 답이라 나눌 이유가 없어 Current user 하나로 합쳤다(소유자).
JMAP 상세(Overview · Accounts · Capabilities · Session)와 같은 결이다. `wp-json` 을 기본 지원하고, `wp/v2` 를 코어로 본다.

```txt
계층        Settings › Connections › <로그인한 사람, 예: kimjiwoon96> › WordPress   (/settings/connections/:id/wordpress)
            연결 목록·개요에선 인증 주체가 먼저(호스트를 같이), 프로토콜 상세에선 API 가 먼저.  WordPress · JMAP · ActivityPub 은 나란히
제목        "WordPress REST API", 아래 "kimjiwoon96 · designbusan.ai.kr"
Overview    REST 루트 · 발견 방식 · Application Passwords · 네임스페이스(`wp/v2` / "기타 광고된 네임스페이스" — 전부를 "플러그인"이라
            부르지 않는다: wp-site-health/v1 처럼 코어가 내는 것도 있다. 설치 출처는 확인된 경우만)
            · 위에 Discovered resources 타일(아래 Resources 와 같은 데이터).  사용자 정보는 두지 않는다(Current user 탭)
Current user users/me 한 번: 프로필(avatar_urls 가장 큰 크기 · 이름 · id · 역할).  아바타는 사이트가 정한 곳에서
            불러온다(기본 Gravatar, 로컬 아바타 플러그인이면 사이트) — 실패하면 이니셜, referrer 없음 (소유자, 2026-11-29)
            "Key WordPress capabilities"(upload_files · edit_posts · publish_posts — publish_posts 는 읽기 슬라이스에서
            아직 안 쓰므로 "Used by this app" 이라 부르지 않는다), "Reported by the site"(allcaps 전체).
            목록에 없는 권한은 "No" 가 아니라 "Not reported".  조회 실패·필드 없음도 "Not reported" — "빈 목록을 받음"과 구분.
            users/me 는 Current user 탭을 처음 열 때 연결마다 한 번(Overview 만 열면 안 부름), 늦게 온 이전 응답은 버림
Resources   wp/v2 네임스페이스 인덱스에서 사람이 읽는 리소스 목록(posts · pages · media · comments · categories · tags · users ·
            types · taxonomies · statuses · settings …).  JMAP 의 Available services 처럼 상태를 셋으로:
              In this app            Posts(· Read-only) · Media — 실제 화면이 있을 때만, "앱에서 열기"
              Advertised · Not in this app   Pages · Comments 등 — 클라이언트 구현 상태이지 권한이 없다는 뜻이 아니다
              (광고 안 됨)           카드 없음
            서버 광고 = 네임스페이스 인덱스, 앱 지원 = 실제 구현, 사용자 권한 = users/me — 각각 따로 판단
Routes      선택한 네임스페이스의 경로와 메서드(기본 wp/v2, 기타 네임스페이스는 골라서)
JSON        읽기 전용. Formatted(기본)는 들여쓰기한 JSON, As received는 서버가 보낸 응답 텍스트 그대로.
            raw는 파싱 전 텍스트이고 Routes 요약만 파싱한 값에서 만든다.
데이터      루트 인덱스(1 MB 안팎)는 보관·재조회하지 않는다.  Resources·Routes·JSON 은 탭을 열 때 **네임스페이스 인덱스**
            (GET /wp-json/<namespace>)를 한 번 받아 세 탭이 같이 쓴다.  Rust 명령 wp_rest_namespace(connectionId, namespace):
            그 연결이 광고한 네임스페이스만 허용, 활성 연결은 바꾸지 않음.  요약이 없는 예전 연결은 "발견 정보 없음"
빼는 것     인증된 임의 요청 실행기 · 편집 기능
```

### 프로토콜끼리는 서로 모른다 (소유자, 2026-11-29)

WordPress REST(`api.w.org` → `wp/v2`), JMAP(SRV · `/.well-known/jmap`), ActivityPub(기본은 WebFinger → Actor, 우리 다중 Actor
Session 은 `/.well-known/activitypub` 확장)은 각자 발견하고 각자 인증한다.  `/.well-known/activitypub` 은 우리가 다중 Actor
Session 용으로 만든 경로라, 그것 없이도 WebFinger 만으로 Actor 를 찾아 동작해야 한다(DESIGN-CONNECTION-DISCOVERY.md).
같은 호스트이거나 `/wp-json/axismundi/` 아래 경로가 겹쳐도 서버 배치일 뿐이다 — 나중에 JMAP·AP 가 다른 서브도메인으로 옮겨도
화면 계층은 그대로이고, WordPress 앱 비밀번호가 새 호스트로 따라가지 않는다. Connections 는 연결을 한곳에 보여 주는 UI 이지
한 프로토콜이 다른 프로토콜 주소를 알아내는 곳이 아니다.

- JMAP 은 이미 그렇다(실측: 두 사이트 모두 `/.well-known/jmap` 이 자기 Session 으로 302).
- ActivityPub 은 아직 아니다: `/.well-known/activitypub` 이 designbusan·wp-env 둘 다 404 라, WordPress 인덱스의 AP Session 광고로
  로그인 주소를 만드는 경로(`connection.rs` 로그인 계획)가 유일하다. 순서: 서버(Actors/Activities)에 `/.well-known/activitypub`
  → 두 사이트 배포 확인 → 클라이언트에서 WordPress 인덱스 경로 제거. AP 클라이언트를 미뤘으므로 이번 범위 밖.

## 타입 (소유자, 2026-11-29)

경로는 글 종류마다 따로 만들지 않고 WordPress 포스트 타입 하나로 연다. `GET /wp/v2/types` 는 서버가 REST 에 낸 타입마다
`rest_namespace` · `rest_base` · `taxonomies` · `hierarchical` 를 알려 준다(designbusan: post→posts, attachment→media,
jetpack-portfolio→jetpack-portfolio, page→pages, 모두 wp/v2).

```txt
발견 ≠ 지원   wp_types 는 서버가 광고한 타입을 보여 준다.  목록·단건 읽기 명령은 앱에 화면이 있는 타입만 받는다:
              이번엔 post · jetpack-portfolio.  attachment 는 기존 Media 그리드·업로드.  page 는 이번 내비에서 제외(계층형이고
              쿼리 루프 같은 템플릿 의존이 커서 같은 읽기 화면에 맞지 않음) — Connections 에는 광고된 그대로 남는다.
              내비 = 광고됨 ∧ 앱 지원.  권한(capabilities)으로 메뉴를 숨기지 않는다
경로          Rust 가 그 연결에서 직접 받은 types 응답의 rest_namespace · rest_base 로 정한다(wp_rest_namespace 와 같은 세그먼트
              검사, REST 루트 아래 같은 origin).  GUI 는 타입 slug 만 넘기고 경로·네임스페이스를 넘기지 않는다.
              post 에 s 를 붙이는 식의 추측 금지
공유하는 것   목록–상세 화면과 표시값(제목 · 평문 요약 · 대표 이미지 · 상태 · 날짜).  각 값은 있으면 쓰고, 빠져도 목록과 읽기는
              동작한다
안 하는 것    Posts 의 categories·tags 필터를 다른 타입에 보내지 않는다(Portfolio 는 jetpack-portfolio-type · -tag).
              타입별 분류 필터는 후속 — 그때 types 응답의 taxonomies 를 따른다
ActivityPub   타입을 보고 화면을 고르는 패턴만 같다.  AP 는 outbox·객체 id 로 읽고 받은 type 으로 표시를 고른다 —
              타입으로 조회 경로를 만들지 않는다
```

## 화면 — Posts · Portfolio (소유자, 2026-11-29)

```txt
배치     List Detail.  칸 개수는 Mail 과 같은 M3 window size class: expanded 이상(≥840) 목록 + 읽기 두 칸, 그 미만 한 칸
         전환(상세에서 뒤로 = 목록).  840 은 출발점 — 목록을 옆에 두고도 본문이 편히 읽히는지 실제 글로 재서 정한다.
         뒤로 가면 보던 페이지 · 필터 · 스크롤 위치가 그대로.  선택 상태는 URL(/wordpress/types/:type/:id)에만
목록 행  대표 이미지 · 제목 · 평문 요약이 핵심, 상태 · 날짜는 보조.  행 배치는 목록 칸 폭의 container query(Mail 과 같음).
         excerpt.rendered 는 태그를 걷은 평문으로만(목록에서 HTML 렌더 안 함).  대표 이미지가 없어도 행 높이는 같다
대표     그 페이지의 featured_media id 를 모아 media 를 한 번(include= · _fields=id,source_url,media_details.sizes) — _embed
이미지   안 씀.  글 목록을 먼저 보여 주고, 이미지가 늦거나 실패해도 글은 바로 열린다.  썸네일 크기·사이트 판정은
         wordpress-images(Media 와 같은 경로) — 사이트 밖 이미지는 본문 규칙처럼 허용 전에 부르지 않는다
```

## 있는 것 (재사용)

```txt
페이지 처리      core/src/wordpress.rs — page·per_page·X-WP-Total·X-WP-TotalPages, 헤더 없거나 이상하면 invalid_pagination
오류             WpError {code, message, status, wpStatus}
권한             wp_me → users/me?context=edit 의 capabilities.  이번엔 edit_posts·publish_posts·roles 도 읽는다(같은 응답)
발견             connection.rs 가 로그인 때 WordPress 발견 결과(index_url · found_by · namespaces · ap_session_advertised)를 쓰지만
                 연결(Connected)에 남기지 않는다 — 연결 상세에 쓰려면 남겨야 한다(지시 1)
GUI              wordpress/media/ (그리드·필터 칩·상세 시트·페이지네이터), safe-html-frame.component.ts(메일 HTML:
                 DOMPurify + sandbox srcdoc + CSP, 원격 이미지 토글)
```

## 코어가 하는 일 — 근거 (7.1.x 소스)

```txt
posts 목록    GET wp/v2/posts.  status 기본 publish(class-wp-rest-posts-controller.php 3127행).  publish 밖의 상태를
              물으면 edit_posts 가 있어야 하고 없으면 400 rest_forbidden_status(sanitize_post_statuses).
              author → author__in, author_exclude, categories·tags(id 배열), search, orderby/order, sticky
글 하나       GET wp/v2/posts/{id}?context=edit → title.raw·content.raw(블록 마크업)·excerpt.raw
분류 목록     GET wp/v2/taxonomies?type=post → slug·name·types·hierarchical·rest_base·rest_namespace
              (class-wp-rest-taxonomies-controller.php 248~265행).  categories·tags 도 여기서 찾은 rest_base 로 부른다
용어          GET wp/v2/{rest_base} → parent(계층일 때)·hide_empty·post·search, 페이지 처리 같음
상태 이름     GET wp/v2/statuses — context=edit 는 어떤 글 유형에든 edit_posts 가 있어야 함(아니면 rest_cannot_view)
```

## 지시

0. **위 "먼저 처리" 1~4.**
1. **연결에 WordPress 발견 정보 남기기**(Codex): 로그인 때 쓴 발견 결과에서 `index_url`·`found_by`·`namespaces`·
   `application_passwords`(먼저 처리 3)를 연결 정보로 남긴다. REST 인덱스를 다시 읽지 않는다. 기존(저장된) 연결을 복원할 때
   값이 없으면 "발견 정보 없음"으로 둔다 — 다시 발견하지 않는다.
2. **코어 `wordpress` 모듈 확장**(Codex):
   - `wp_me` 의 `_fields` 에 `roles` 를 더하고, 응답에 `editPosts`·`publishPosts` 를 `uploadFiles` 와 같은 세 판정으로.
   - 목록 공용 경로를 posts·terms 에 같이 쓴다. 필터는 리소스별 구조(`PostQuery`, `TermQuery`) — 미디어 때와 같다.
   - `status` 는 여러 값(쉼표). 권한 밖 상태의 400(rest_forbidden_status)은 그대로 올린다(GUI 가 문장으로).
   - 쓰기 명령은 만들지 않는다.
3. **Tauri 명령**(얇은 래퍼, 공용 fixture `gui/src/app/wordpress/posts/posts.fixture.json`):
   `wp_posts_list`(page, perPage, query) · `wp_post_get`(id) · `wp_taxonomies`(type) · `wp_terms_list`(restBase, page, perPage,
   query) · `wp_statuses`.  연결 상세는 기존 연결 목록 응답(또는 별도 `wp_connection`)으로 — 구현자가 판단·보고.
   (구현됨 935aa0a: 연결 응답의 `wordpress_rest`.)  **추가**: `wp_rest_namespace(connectionId, namespace)` — 그 연결의
   `wordpress_rest.namespaces` 에 있는 이름만 받아 `GET <REST 루트><namespace>` 를 하고, 응답의 `routes`(경로 → methods ·
   endpoints 의 args 이름) 요약과 원문을 돌려준다.  요약이 없는 연결은 거절(발견 정보 없음).  활성 연결은 바꾸지 않는다.
   fixture 는 `gui/src/app/settings/wordpress-namespace.fixture.json`.  (구현됨 511e0d2.)
   **타입으로 바꾸기**(2026-11-29, 위 "타입" 절): `wp_types(connectionId)` — 서버가 광고한 타입(slug · name · rest_namespace ·
   rest_base · taxonomies · hierarchical), 연결마다 Rust 가 들고 있는다.  `wp_posts_list`·`wp_post_get` 은 `type`(slug)을
   받아 그 types 응답으로 경로를 정하고, 지원 타입(post · jetpack-portfolio) 밖이면 요청 전에 거절한다.  그 타입의
   taxonomies 에 없는 분류 필터(categories·tags)도 요청 전에 거절.  이름은 구현자가 정해 보고(바꾸면 fixture·spec 같이).
   알려진 예외: `wp_terms_list` 는 아직 GUI 가 rest_base 를 넘긴다 — 분류 캐시 P3 때 같은 방식(slug → Rust 가 경로)으로.
4. **GUI**(내가):
   - 연결 상세 `/settings/connections/:id/wordpress`: 위 "연결 상세" 절.  연결 개요의 WordPress 카드에서 들어간다.
   - WordPress 안 내비게이션: 사이트 헤더 아래 Posts · Portfolio(광고될 때만) · Media.  미디어 화면도 같은 틀에 넣는다.
   - 목록: 위 "화면" 절의 행.  상태 칩(게시됨 · 임시글 · 예약됨 · 비공개 · 휴지통 — 이름은 wp_statuses, 못 읽으면 코어 기본
     이름), 작성자 메뉴(나 · 모두), 카테고리 필터(post 만), 검색, MatPaginator.  edit_posts 가 명시적 false 면 게시됨 칩만.
   - 상세(list-detail) = **읽기**: 제목·상태·날짜·작성자·카테고리·태그 이름·대표 이미지(렌디션 URL 그대로) ·
     본문(아래 "본문 읽기").  **원본 보기**는 글의 `link` 를 시스템 브라우저로 연다 — 테마·플러그인이 적용된 원래 화면.

## 본문 읽기 (GUI) — WordPress Reader 의 "읽기"처럼, 테마 재현이 아니라 읽히게

designbusan 공개 글 20개의 content.rendered 실측(2026-11-29): 이미지 46개 전부 Jetpack Photon(`i0.wp.com`) — 34개는
`i0.wp.com/designbusan.ai.kr/wp-content/uploads/…`(사이트 업로드), 12개는 `i0.wp.com/blog.gravatar.com/…`(외부 핫링크를
Photon 이 감싼 것).  srcset 34개(후보도 Photon 리사이즈 주소).  iframe 5개(광고 `coupa.ng` 3, WordPress 글 임베드 2).
`data-wp-*`(Interactivity API — 이미지 라이트박스 등) 758개.  블록: 문단 1639 · 제목 542 · 목록 443 · 구분선 198 · 코드 131 ·
인용 86 · 이미지 46 · 표 33 · 갤러리 5, 레이아웃 `is-layout-flow/flex`, 테마 변형 `is-style-text-annotation` 등.

```txt
입력        content.rendered 를 정제해 safe-html-frame 으로(DOMPurify + sandbox srcdoc + CSP).  content.raw 파싱·
            block-renderer 호출은 하지 않는다 — 편집기 때
살린다      제목·문단·목록·인용·코드·표·이미지·캡션(figcaption)·갤러리·구분선·링크·강조.  동적 블록은 서버가 만든 HTML 그대로
벗긴다      script · style 요소 · on* · data-wp-* · 테마/플러그인 CSS(가져오지 않음).  스타일은 앱이 핵심 블록용 읽기
            스타일을 M3 토큰으로 준다(갤러리 flex, 정렬, 프리셋 글자 크기 정도).  테마 변형 is-style-* 은 기본 모양 — 알려진 한계
이미지      판정 기준은 요청이 가는 곳(2026-11-30 소유자).  사이트 제공 = 사이트 origin, 또는 i0~i3.wp.com 의 첫 경로 조각이
            사이트 호스트인 것 — 처음부터 불러온다.  Photon 이 감싼 외부(예: i0.wp.com/blog.gravatar.com/…)는 요청이 Photon 으로만
            가므로 기본 자동 표시, Settings › Privacy "Load external images served through Jetpack Photon" 를 끄면 글 단위 허용
            전까지 대기.  직접 연결되는 외부 이미지는 설정과 관계없이 막고 자리에 "External image · <호스트>", 글 단위 "Show
            external images"로 허용.  Photon 은 WordPress.com·Jetpack 이미지 CDN 을 쓰는 사이트에만 해당한다(그 밖의 호스팅엔
            해당 없음).  나중의 개인정보 보호 페이지: Photon 을 거치면 원래 호스트엔 앱이 요청하지 않지만 Photon 운영자
            (Automattic)에게는 이미지 요청과 IP 주소가 간다고 적는다.  같은 판정을 src · srcset 각 후보 · <picture><source srcset> 각 후보에 적용하고,
            허용된 것의 srcset·sizes 는 살린다.  CSP img-src 는 호스트까지만(사이트 origin + i0~i3.wp.com, 허용 시 외부 https) —
            경로 판정은 정제 단계에서
임베드      iframe 은 띄우지 않는다.  출처가 확인되는 임베드(figure.wp-block-embed 안의 URL, 사이트 글 임베드)는 눌러서 시스템
            브라우저로 여는 링크로 남긴다.  출처가 불명확한 iframe(광고 등)은 그냥 뺀다
보호된 글   content.protected=true 면 본문 대신 "비밀번호로 보호된 글 — 원본 보기에서"
안 가져옴   Reader 의 구독·좋아요·리블로그·댓글, 이미지 라이트박스(나중에 앱 기능으로)
```

safe-html-frame 의 원격 이미지 허용은 지금 켜기/끄기 하나라, URL 별 판정(위 규칙)과 srcset·source 후보 거르기를 더해야 한다.
메일 쪽 동작은 바꾸지 않는다(판정 함수를 주입받는 구조로).

## 하지 않는 것

```txt
새 초안 · 글 수정 · 대표 이미지 지정 · 미디어 편집 · 게시/예약/비공개 전환 · 휴지통·삭제 · 새 태그·카테고리 · 블록 편집기 ·
리비전/자동저장 · pages · 타입별 분류 필터(Portfolio) · comments · Users 관리 · 사이트 이름(settings) — 헤더는 여전히 호스트만 · ActivityPub ·
연결 상세의 인증된 임의 요청 실행기 · 루트 인덱스 보관
```

후속 후보(이번 범위 아님, 2026-11-29):

- **새 초안 만들기**(처음 초안에 있던 지시를 보존) — `POST wp/v2/posts {title, content, status: "draft", categories, tags,
  featured_media}`. 본문은 GUI 가 준 평문을 Rust 가 이스케이프한 문단 블록(`<!-- wp:paragraph --><p>…</p><!-- /wp:paragraph -->`,
  빈 줄로 문단, 줄바꿈은 `<br>`)으로. 결과는 업로드와 같은 네 갈래(4xx failed · 5xx·유실 unknown 재전송 금지 · 다시 읽기 실패
  unconfirmed · ready) — 만들기는 멱등이 아니다. 대표 이미지는 미디어 그리드에서 고르기. 쓰기 검증은 wp-env 에서만.

- **YouTube 앱 안 재생** — 이번엔 원본 링크만. 붙일 때는 사용자가 눌렀을 때만 본문 프레임 밖의 별도 플레이어에
  youtube-nocookie iframe 을 연다(`@angular/youtube-player` 는 iframe_api 스크립트를 메인 문서에서 돌려 쓰지 않는다).
  원격 프레임이 Tauri IPC 에 닿지 못하는지 먼저 검증한다.
- **블록 편집기** — Rust 가 블록 파싱·직렬화, Angular/CDK·Material 이 편집 UI. 처음엔 문단·제목만 직접 편집하고, 편집하지
  않는 블록은 원문을 바이트 그대로 보존한다(편집한 블록은 Gutenberg 블록 검증을 통과하면 됨 — 전체 HTML 바이트 일치가 기준이
  아니다). 합격: 앱에서 한 블록만 고쳐 저장 → Gutenberg 에서 열어 고친 블록은 정상, 나머지는 그대로. 읽기는 계속
  content.rendered, content.raw 왕복은 편집기 착수 때.

## 검증

```txt
cargo test --manifest-path core/Cargo.toml --lib · cargo test --manifest-path gui/src-tauri/Cargo.toml --lib
node --test "gui/src/**/*.spec.ts"
실창   연결 상세: designbusan(administrator)·wp-env 에서 값 확인, 열고 닫아도 활성 연결 그대로.
       Posts: designbusan 목록·상태 칩·카테고리·검색·상세 읽기(사이트 이미지 자동, 외부 이미지 토글, iframe → 링크/제거)·원본 보기.
       Portfolio: designbusan 에서 같은 화면으로 목록 → 읽기 → 원본 보기.  대표 이미지가 늦어도 목록이 먼저.
       wp-env 에서 Posts 흐름 한 번 + Portfolio 메뉴 없음.  창 폭: 두 칸 ↔ 한 칸 전환, 뒤로 가면 페이지·스크롤 유지
기록   docs/INTEROP-WP-REST.md 에 Posts 읽기 절 추가
```
