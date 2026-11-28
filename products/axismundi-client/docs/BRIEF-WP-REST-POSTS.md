# Brief — WordPress REST 두 번째 슬라이스 (Posts · 분류)

> **범위**: 코어(Rust) + Tauri 명령 + GUI. 첫 슬라이스([BRIEF-WP-REST-FIRST-SLICE.md](BRIEF-WP-REST-FIRST-SLICE.md))의 결정·경계를
> 그대로 잇는다. 실측은 [INTEROP-WP-REST.md](INTEROP-WP-REST.md). 코어 동작 근거는 wp-env 의 WordPress 7.1.x 소스.

2026-11-29 작성. "소유자 결정"·"있는 것"은 확정, "지시"는 착수 지시다. 측정이 지시와 어긋나면 멈추고 보고한다.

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
순서     Posts·분류 → (그다음) types·statuses·settings·search 중 필요한 것 → 편집기 때 blocks·block-renderer.
         pages·comments 는 범위 밖.  ActivityPub 클라이언트는 WP REST 를 몇 가지 더 한 뒤(2026-11-29)
합격     ① 글 목록에서 상태 칩으로 "임시글"을 고른다 → ② 새 임시글을 제목·본문·카테고리·대표 이미지로 만든다 →
         ③ 반환된 id 로 다시 읽어 그 값들이 그대로인지 확인한다 → ④ 임시글 목록에 나타난다.  이 흐름뿐
라우트   /wordpress/posts.  /wordpress/media 와 같은 WordPress 목적지 안 — 이번에 WordPress 내부 내비게이션
         (Posts · Media)을 붙인다.  레일 항목은 여전히 "WordPress" 하나
경계     JMAP·AP 와 저장 모델을 섞지 않는다(첫 슬라이스와 같음).  Users 관리 화면 없음 — users/me 의 id 만("내 글")
쓰기     이번 쓰기는 **새 임시글 만들기 하나**.  기존 글 본문 수정은 하지 않는다: 블록 마크업을 평문 편집기로
         다시 쓰면 블록이 깨진다.  게시·예약·삭제(휴지통)도 하지 않는다
검증     쓰기는 wp-env(localhost:8884)에서.  designbusan.ai.kr 에선 읽기만(목록·상세·분류)
```

## 있는 것 (재사용)

```txt
페이지 처리      core/src/wordpress.rs — page·per_page·X-WP-Total·X-WP-TotalPages, 헤더 없거나 이상하면 invalid_pagination
오류             WpError {code, message, status, wpStatus}
권한             wp_me → users/me?context=edit 의 capabilities.  이번엔 edit_posts·publish_posts 도 읽는다(같은 응답)
미디어           wp_media_list / wp_media_get — 대표 이미지 고르기에 그대로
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
1. **코어 `wordpress` 모듈 확장**(Codex):
   - 목록 공용 경로를 posts·terms 에 같이 쓴다. 필터는 리소스별 구조(`PostQuery`, `TermQuery`) — 미디어 때와 같다.
   - `status` 는 여러 값(쉼표). 권한 밖 상태의 400 은 그대로 올린다(GUI 가 문장으로).
   - **임시글 만들기**: `POST wp/v2/posts {title, content, status: "draft", categories, tags, featured_media}`.
     본문은 GUI 가 준 **평문**을 Rust 가 문단 블록으로 만든다 — 빈 줄로 문단을 나누고, 각 문단을 HTML 이스케이프해
     `<!-- wp:paragraph --><p>…</p><!-- /wp:paragraph -->` 로 감싼다(줄바꿈은 `<br>`).  GUI 는 블록 마크업을 만들지 않는다.
   - 결과는 업로드와 같은 네 갈래: **4xx = failed, 5xx·응답 유실 = unknown(다시 보내지 않음), 201 뒤 다시 읽기 실패 =
     unconfirmed, 다시 읽기 성공 = ready**.  만들기는 멱등이 아니라 재전송하면 임시글이 둘 생긴다.
   - 다시 읽기는 `context=edit` 로, 응답의 title.raw·categories·featured_media 가 보낸 값과 같은지 GUI 가 볼 수 있게
     그대로 돌려준다.
2. **Tauri 명령**(얇은 래퍼, 공용 fixture `gui/src/app/wordpress/posts/posts.fixture.json`):
   `wp_posts_list`(page, perPage, query) · `wp_post_get`(id) · `wp_post_create_draft`(title, text, categories, tags,
   featuredMedia) · `wp_taxonomies`(type) · `wp_terms_list`(restBase, page, perPage, query) · `wp_statuses`.
   `wp_me` 는 응답에 `editPosts`·`publishPosts` 를 `uploadFiles` 와 같은 세 판정(true/false/null)으로 더한다.
3. **GUI `/wordpress/posts`**(내가):
   - WordPress 안 내비게이션: 사이트 헤더 아래 Posts · Media.  미디어 화면도 같은 틀에 넣는다.
   - 목록: 상태 칩(게시됨 · 임시글 · 예약됨 · 비공개 · 휴지통 — 이름은 wp_statuses, 못 읽으면 코어 기본 이름),
     작성자 메뉴(나 · 모두), 카테고리 필터, 검색, MatPaginator.  edit_posts 가 명시적 false 면 게시됨 칩만.
   - 상세(list-detail) = **읽기**: 제목·상태·날짜·작성자·카테고리·태그 이름·대표 이미지(렌디션 URL 그대로) ·
     본문(아래 "본문 읽기").  **원본 보기**는 글의 `link` 를 시스템 브라우저로 연다 — 테마·플러그인이 적용된 원래 화면.
   - 새 임시글: 제목, 본문(평문), 카테고리(체크 목록), 태그(기존 태그만), 대표 이미지(미디어 그리드에서 고르기).
     결과 문장은 업로드 대기열과 같은 네 갈래.  unknown 이면 "임시글 목록을 확인하세요" — 다시 만들기 버튼 없음.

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
이미지      사이트 제공 = 사이트 origin, 또는 i0~i3.wp.com 의 첫 경로 조각이 사이트 호스트이고 그 뒤가 wp-content/uploads/ 인 것.
            Photon 이라는 이유만으로 사이트 것으로 보지 않는다.
            사이트 제공은 처음부터 불러온다.  그 밖(외부 핫링크, Photon 이 감싼 외부 포함)은 막고 자리에 "외부 이미지 · <원래 호스트>",
            글 단위 "외부 이미지 보기"로 허용.  같은 판정을 src · srcset 각 후보 · <picture><source srcset> 각 후보에 적용하고,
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
기존 글 본문 수정 · 게시/예약/비공개 전환 · 휴지통·삭제 · 새 태그·카테고리 만들기 · 블록 편집기 · 리비전/자동저장 ·
pages · comments · Users 관리 · 사이트 이름(settings) — 헤더는 여전히 호스트만 · ActivityPub
```

후속 후보(이번 범위 아님, 2026-11-29):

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
실창   wp-env: 합격 흐름 ①~④, 한글 제목·여러 문단 본문이 블록 편집기에서 문단 블록으로 열리는지(wp-admin 에서 확인),
       결과 불명(전송 중 끊기) 한 번.  designbusan: 목록·상태 칩·상세·분류 읽기만.
       테스트로 만든 임시글은 끝나고 지우되 영구 삭제라 소유자 확인 후
기록   docs/INTEROP-WP-REST.md 에 Posts 절 추가
```
