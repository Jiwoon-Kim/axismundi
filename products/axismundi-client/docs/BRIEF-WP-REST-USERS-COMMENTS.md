# Brief — WordPress REST 세 번째 슬라이스 (Users · Comments 읽기)

> **범위**: 코어(Rust) + Tauri 명령은 Codex, GUI는 Opus. [BRIEF-WP-REST-POSTS.md](BRIEF-WP-REST-POSTS.md)의 경계를 그대로 잇는다.
> 그 브리프의 "Users 관리 화면 없음"은 이 브리프가 바꾼다(2026-12-05 소유자). 이번 범위도 **읽기 전용**이다.

2026-12-05 작성. "소유자 결정"은 확정이다. 측정 결과가 지시와 어긋나면 멈추고 보고한다.

## 소유자 결정

```txt
라우트 역할  WordPress 라우트 = 서버를 설정·운영하는 화면(Stalwart 관리 UI 자리).  Mail·Contacts·Files·ActivityPub = 쓰는 화면.
            나중에 Actor 원장·인스턴스 정책·Axismundi JMAP 관리·로컬 객체 조회가 이 라우트에 붙는다.  이번은 그 바탕으로 Users·Comments 읽기
순서        Users → Comments.  Posts·Media와 같은 목록 → 상세 → 관련 리소스 열기 흐름
Comments    별도 목록 화면 + 글 상세(post-reader) 아래 스레드, 둘 다
경계        Post.comments(WP REST, post·parent)와 Article.replies(AP 컬렉션)는 별개 관계다.
            ?p=123 이 같아도 서로 대신 채우지 않고, 합치거나 개수를 더하지 않는다.  재사용하는 것은 스레드 UI뿐
            AP 리더의 replies 읽기는 이 브리프 밖(나중에 AP 쪽에서)
식별자      User = WP user id, 댓글 작성자 = comment.author(0이면 손님).  이름이 같다고 User·Actor를 합치지 않는다
```

## WordPress가 실제로 주는 것 (코어 근거, 착수 전 wp-env 7.1.x 로 재확인)

```txt
/wp/v2/users      list_users 권한이 없으면 공개 글이 있는 사용자만 나온다(has_published_posts).  context=edit 은 list_users 필요
                  view: id name url description link slug avatar_urls      edit: + username email roles registered_date capabilities…
/wp/v2/users/:id  보이지 않는 사용자는 401/404 (rest_user_invalid_id 등)
/wp/v2/comments   기본 status=approve.  다른 status·context=edit 은 moderate_comments 필요
                  post · parent · author(0=손님) · author_name · author_url · date · content.rendered · link · status · type · author_avatar_urls
                  post 로 거르면 비공개·암호 글의 댓글은 읽기 권한이 있을 때만
```

## Codex — 코어 + Tauri 명령

```txt
wp_users_list(connectionId, page, perPage, query?)     query: {search?, roles?: string[], orderby?: "name"|"registered_date"|"id", order?}
                                                        → WpPage.  기본 context(view) 그대로.  권한을 먼저 확인하지 않는다
                                                        _fields 로 capabilities·extra_capabilities·meta 는 빼고 받는다(크고 목록에 안 씀)
wp_user_get(connectionId, id)                           → Value.  같은 규칙.  _links 는 남긴다(관련 리소스용)
wp_comments_list(connectionId, page, perPage, query?)   query: {post?, parent?: u64[], status?: string, search?, author?: u64[],
                                                                order?: "asc"|"desc"}
                                                        → WpPage.  context 없음, 권한 확인 없음(아래 "Comments 세부")
wp_comment_get(connectionId, id)                        → Value
```

- **권한 판정은 클라이언트가 하지 않는다**(2026-12-05 소유자). 같은 요청을 보내면 WordPress가 계정의 권한에 맞춰
  다른 목록을 준다. 관리자는 전체 사용자를 받고, list_users가 없는 계정은 공개 글이 있는 작성자만 받는다.
  GUI는 받은 목록을 그대로 보여 주고, 범위 안내나 `context` 필드는 두지 않는다. users/me 권한으로 미리 갈라 요청하지도 않는다.
- 기존 `wp_posts_list`·`wp_media_list`와 같은 `run` 경로, 같은 `WpError`, 같은 페이지 상한을 쓴다.
- IPC 모양 테스트: Rust 테스트가 실제 코어 응답을 직렬화해 `gui/src/app/wordpress/users/users.fixture.json`,
  `gui/src/app/wordpress/comments/comments.fixture.json`과 비교한다(AGENTS.md "Verify"). 픽스처의 첫 안은 GUI가 쓴다.
  - Users 픽스처는 이미 있다: `list`(이름 없는 사용자 하나 포함) · `get`. 모양이 Rust 쪽과 안 맞으면 픽스처를 고치고
    GUI에 알린다.
  - Comments 픽스처 첫 안도 있다(2026-12-05): `list`에 등록 사용자 댓글(11), 그 답글인 손님 댓글(12, author 0),
    부모(13)가 응답에 없는 답글(14, 이름 빈 손님)이 있다. `get`은 `_links`(up·author)를 남긴다.

### Users 2차 — 역할 필터와 관리용 필드(2026-12-05 소유자)

wp-admin Users 화면처럼 역할로 거르고, 목록에 로그인 이름·역할을 보인다. 권한 판정은 여전히 WordPress가 한다.

```txt
wp_users_list   먼저 context=edit 로 요청한다.  _fields=id,username,name,slug,roles,avatar_urls,link
                WordPress 가 rest_forbidden_context 로 거절하면 같은 요청을 context 없이(view) 다시 보낸다.
                  view _fields=id,name,slug,link,avatar_urls (지금과 같음).  다른 오류는 그대로 돌려준다
                users/me 로 미리 가르지 않는다.  응답에 roles 가 있는지가 곧 결과다(별도 context 필드 없음)
                email 은 목록에서 받지 않는다
                query.roles 는 이미 있다.  list_users 없는 계정이면 WordPress 가 거절(rest_user_cannot_view 등) → 그대로 WpError
wp_user_get     같은 방식.  edit _fields=id,username,name,first_name,last_name,nickname,slug,email,url,description,
                  link,locale,roles,capabilities,avatar_urls,_links
                거절되면 view(지금 _fields).  extra_capabilities·meta·registered_date 는 받지 않는다
wp_users_role_totals(connectionId, roles: string[]) → {role: string, total: number}[]
                역할마다 roles=<role>&per_page=1&context=edit&_fields=id 로 X-WP-Total 만 읽는다.  최대 20개, 순서는 받은 대로
                어느 하나라도 거절되면 전체를 그 오류로 돌려준다(부분 결과 없음).  전체 수는 GUI 가 이미 목록 total 로 안다
```

- **edit 거절 기억(목록 전용)**: 권한 없는 계정이 목록을 열 때마다 거절 한 번을 치르지 않도록, core는 연결별로
  "users 목록이 edit를 거절함"을 기억하고 그동안은 view로 바로 보낸다. 근거는 WordPress의 실제 거절이고 users/me가 아니다.
  - 목록에만 적용한다. **상세에 전파하지 않는다.** 목록 edit가 거절된 구독자도 자기 상세는 edit로 읽힌다(코어가 본인이면
    권한 검사 맨 앞에서 통과). `wp_user_get`은 매번 edit부터 시도한다.
  - `wp_users_list`에 `fresh?: bool`을 받는다. true면 기억을 지우고 edit부터 다시 시도한다. 연결을 다시 맺어도 지운다.
- **역할 필터는 조용히 풀지 않는다**: `roles`를 붙인 요청은 권한이 없으면 `rest_forbidden_context`보다 먼저
  `rest_user_cannot_view`로 거절될 수 있다. view 폴백은 `rest_forbidden_context`에만 하고, 그 밖의 거절은 필터를 뺀 재요청 없이
  WordPress 오류 그대로 돌려준다. GUI는 그 오류를 보여 주고 필터를 뺀 결과를 성공처럼 표시하지 않는다.
- **users/me의 자리**(GUI): 연결 상세가 이미 읽는 users/me는 정체성 표시에만 쓴다. edit 요청 여부를 판정하는 데 쓰지 않는다.
  - list_users가 없는 계정의 목록엔 공개 글이 없는 자기 자신이 나오지 않는다(코어가 `has_published_posts`를 강제).
    내 계정은 연결 설정의 Current user가 이미 보여 주므로 Users 목록 위에 따로 링크를 두지 않는다(2026-12-05 소유자).
  - 목록 응답에 끼워 넣지 않는다. total·페이지는 WordPress가 준 값 그대로다. 목록에 이미 있으면 그 행에 "나"만 붙인다.
- **역할 목록의 출처**: 코어 REST에는 역할 목록 엔드포인트가 없다. GUI는 WordPress 기본 역할 다섯
  (administrator·editor·author·contributor·subscriber)에, 받은 행에서 본 역할을 더한 후보로 `wp_users_role_totals`를 부르고
  total 0 인 것은 숨긴다. 아직 행에서 보지 못한 커스텀 역할은 빠질 수 있다. 이 한계는 나중에 Axismundi REST(서버 운영 화면)에
  역할 목록을 붙여서 푼다. 역할 표시 이름도 코어가 주지 않으므로 slug를 사람이 읽게 바꾼 값을 쓴다.
- 이름: `first_name`·`last_name`은 따로 보여 주고 클라이언트가 순서를 정해 합치지 않는다. 목록의 이름은 `name`(표시 이름).
- 아바타: `avatar_urls`는 여러 장이 아니라 같은 이미지의 크기별 URL이다. 받은 키 중 필요한 크기 이상에서 가장 작은 것을 고른다.
  Gravatar 헤더 이미지 같은 프로필 확장은 이 범위 밖이다.
- 픽스처: `users.fixture.json`에 `listEdit`(roles·username 포함)·`getEdit`·`roleTotals`를 추가한다. 첫 안은 GUI가 쓴다.

### Comments 세부(Users 구현 뒤 확정)

- `wp_comments_list`도 `context`를 받지 않는다. `status`가 `approve`가 아니면 그 status만 넘기고, 권한이 없으면
  WordPress가 주는 오류(`rest_forbidden_status` 등)를 그대로 `WpError`로 돌려준다. moderate_comments를 미리 확인하지 않는다
  (Users와 같은 규칙. 위 "moderate_comments 확인 후 context=edit"은 이 줄로 대체).
- 목록 `_fields`: `id,post,parent,author,author_name,author_url,date,date_gmt,content,link,status,type,author_avatar_urls`.
  `get`은 `_fields` 없이 받아 `_links`를 남긴다.
- `query.post`는 숫자 하나, `parent`·`author`는 배열(쉼표로 이어 보냄). 스레드용으로 GUI는
  `{post, order:"asc"}`·`perPage 100`으로 페이지를 차례로 받는다. 정렬 기준은 WordPress 기본(date_gmt)을 그대로 둔다.
- `type`은 보내지 않는다. 그러면 WordPress 기본값(`comment`)이 적용되어 pingback·trackback·note는 목록에 오지 않는다
  (코어: `type`이 `comment`가 아니면 권한이 필요하다). 다른 type을 보는 화면은 이 범위 밖이다.

### Comments 필드 — wp_comments 열과 REST 필드(2026-12-06 소유자)

소유자가 고른 열과 REST 이름. 목록·상세 모두 이 범위만 받는다.

```txt
comment_ID          id                 view
comment_post_ID     post               view
comment_parent      parent             view
user_id             author             view   0 = 손님
comment_author      author_name        view
comment_date_gmt    date_gmt           view   표시는 이 값(사이트 시간 date 는 받지 않음)
comment_content     content.rendered   view   (raw 는 edit, 받지 않음)
comment_approved    status             view   approved · hold · spam · trash
comment_type        type               view   기본 목록은 comment 만 오므로 거의 늘 comment. 싸서 남긴다
comment_author_IP   author_ip          edit
comment_agent       author_user_agent  edit
(아바타)             author_avatar_urls view
```

- `author_ip`·`author_user_agent`는 `context=edit`에서만 온다. edit는 목록이면 moderate_comments, 상세면 그 댓글의
  edit_comment가 필요하다. Users와 같이 edit를 먼저 보내고 `rest_forbidden_context`일 때만 view로 다시 받는다.
  목록 거절 기억도 Users와 같은 규칙(연결별·목록 전용·epoch·`fresh`)이다.
- `author_email`·`author_url`·`date`·`link`는 받지 않는다. 전체 IP·user agent는 개인정보라 카드에서 접힌 곳에 둔다.
- 유동닉 표시(2026-12-06 소유자): 손님(author 0) 이름 옆에 IP 앞 두 마디를 붙인다(`ㅇㅇ(118.235)`, IPv6는 앞 두 그룹).
  등록 사용자에게는 붙이지 않는다. `author_ip`가 오는 edit 응답(관리 권한)에서만 보인다.
- commentmeta(`meta`)는 받지 않는다. REST는 `show_in_rest`로 등록된 메타만 내보내고, 코어가 댓글에 등록한 것은
  note 상태(`_wp_note_status`)뿐이다. Akismet 같은 플러그인 메타는 REST에 나오지 않는다.
- 참고(코어): 관리 권한이 없으면 `author`·`status`(approve 외)·`type`(comment 외) 파라미터 자체가 `rest_forbidden_param`으로
  거절된다. "Mine" 필터도 관리 권한이 있을 때만 된다.

### Comments 2차 — 상태 필터와 개수(2026-12-05 소유자)

Comments는 피드로 보여 주고, 위에 wp-admin처럼 상태 필터 칩(All · Mine · Pending · Approved · Spam · Trash)과 개수를 둔다.

```txt
wp_comments_totals(connectionId, statuses: string[], query?: {post?: u64, author?: u64[]})
                → {status: string, total: number}[]
                status 마다 status=<s>&per_page=1&_fields=id (+ post·author) 로 X-WP-Total 만 읽는다.  최대 10개, 순서는 받은 대로
                status 는 WordPress 값 그대로: all · hold · approve · spam · trash (all = 승인+대기, 코어 WP_Comment_Query)
                approve 가 아닌 status 는 권한이 없으면 WordPress 가 rest_forbidden_param 으로 거절한다.  어느 하나라도 거절되면
                전체를 그 오류로 돌려준다(부분 결과 없음).  사전 권한 확인 없음
```

- GUI는 `["all","hold","approve","spam","trash"]`를 한 번, "Mine"은 users/me id로 `author:[id]`·`["all"]`을 따로 부른다.
- 거절되면(관리 권한 없음) 상태 칩을 두지 않고 기본 목록(승인된 댓글)만 보인다. 이전에 받은 칩·개수는 남기지 않는다.
  URL에 status가 있는데 목록이 거절되면 그 오류를 보여 주고, 필터를 빼고 다시 요청하지 않는다(Users 역할 필터와 같다).
- `wp_comments_list`의 `status`도 같은 값을 그대로 보낸다. All 칩은 `status=all`이다(기본 목록 `approve`와 다르다).
- 픽스처: `comments.fixture.json`에 `statusTotals`를 둔다. 첫 안은 GUI가 쓴다.
- **원글 제목**: 피드 카드는 "글 제목에 단 댓글"과 원글 링크(post-reader 는 `/wordpress/types/{type}/{id}`)가 필요하다.
  `wp_comments_list`가 `_embed=up`을 보내고 `_fields`에 `_links,_embedded`를 더해, 응답 항목에 `_embedded.up[0]`
  (`id,type,title,link`)이 오게 한다. 한 요청으로 끝내고 글마다 따로 읽지 않는다. 원글을 읽을 수 없으면(비공개·삭제)
  `_embedded.up[0]`이 오류 객체(`code`)이거나 없다. 그대로 두고 GUI가 "Post #id"로 보인다. 모양은 wp-env에서 실측해 픽스처를 고친다.
  `wp_comment_get`도 `_embed=up`을 보낸다(단독 댓글 페이지의 원글 제목·타입).
- 본문: 피드에 카드가 많아 글 본문처럼 프레임을 카드마다 두지 않는다. WordPress가 이미 댓글 허용 태그(kses)로 거른
  HTML을 같은 범위의 DOMPurify 허용 목록으로 다시 걸러 인라인으로 넣는다(이미지·스타일 없음, 링크는 시스템 브라우저).

## Opus — GUI

```txt
라우트      /wordpress/users · /wordpress/users/:id · /wordpress/comments · /wordpress/comments/:id.  연결 id 는 URL 에 넣지 않는다
내비        WordPress 섹션: Posts · Portfolio · Media · Users · Comments.  사이트가 리소스를 광고할 때만
Users       목록: 아바타 · 이름 · slug(역할은 응답에 있을 때만).  검색.  받은 목록을 그대로
            상세: 프로필 · 설명 · 링크(시스템 브라우저) · 이 사용자의 글(Posts 목록을 author 로) · 이 사용자의 댓글
Comments    피드(2026-12-05 소유자, list-detail·테이블 아님).  카드: 아바타·작성자(등록 사용자만 Users 링크) · "글 제목에 단 댓글"(원글 링크)
            · 날짜 · 본문 전체 · 상태 칩 · 답글이면 "@부모 작성자".  위에 상태 필터 칩(개수) · 검색
            원글 링크는 post-reader 를 열고 그 아래 스레드에서 해당 댓글로 이동한다
            /wordpress/comments/:id 는 단독 페이지: 카드 하나 + 부모 댓글 · 원글 맥락(다른 곳에서 링크로 열 때)
스레드      post-reader 아래.  post=id 로 오래된 순 페이지를 받고 parent 로 트리를 만든다.  깊이 3~4 이상은 "@부모 작성자" 로 평평하게
            부모가 받은 범위에 없으면(휴지통·비공개·안 받은 페이지) 답글을 버리지 않고 "원 댓글을 볼 수 없음" 으로 최상위에 둔다
            본문은 글 본문과 같은 정제 경로
연결 상세   Resources 탭: Users·Comments 를 "In this app" 으로
아바타      avatar_urls 를 사이트가 정한 곳에서 불러온다(연결 상세 Current user 와 같은 규칙, 실패하면 이니셜)
```

## 합격

wp-env와 designbusan 양쪽에서 읽기만 한다.

1. Users 목록에서 사용자를 골라 상세를 보고, 그 사용자의 글로 이동한다.
2. 글 상세 아래 댓글 스레드를 보고, 등록 사용자 댓글의 작성자를 열고, 손님 댓글은 이름만 보인다.
3. Comments 목록에서 댓글을 열어 원글로 간다.
4. wp-env 관리자 계정은 전체 사용자를, list_users가 없는 계정은 공개 글 작성자만 받는 것을 실제로 확인한다.
   승인 대기 댓글은 권한 있는 계정에서만 나온다.
