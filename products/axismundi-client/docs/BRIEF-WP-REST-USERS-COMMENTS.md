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
                                                        → WpPage.  status 가 approve 가 아니면 moderate_comments 확인 후 context=edit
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

## Opus — GUI

```txt
라우트      /wordpress/users · /wordpress/users/:id · /wordpress/comments · /wordpress/comments/:id.  연결 id 는 URL 에 넣지 않는다
내비        WordPress 섹션: Posts · Portfolio · Media · Users · Comments.  사이트가 리소스를 광고할 때만
Users       목록: 아바타 · 이름 · slug(역할은 응답에 있을 때만).  검색.  받은 목록을 그대로
            상세: 프로필 · 설명 · 링크(시스템 브라우저) · 이 사용자의 글(Posts 목록을 author 로) · 이 사용자의 댓글
Comments    목록: 작성자 · 글 제목 · 날짜 · 발췌 · 상태 칩(권한 있으면).  상세: 본문 · 원글 · 부모 댓글 · 작성자(등록 사용자만 링크)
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
