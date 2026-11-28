# Brief — WordPress REST 첫 슬라이스 (미디어)

> **범위**: 코어(Rust) + Tauri 명령 + GUI. 기준은 WordPress REST API 레퍼런스
> (https://developer.wordpress.org/rest-api/reference/)와 코어 소스. 코어 동작 확인은 wp-env 의 WordPress 7.1.2
> 소스(`wp-includes/`, `wp-admin/includes/`)로 했다. 규칙은 [gui/AGENTS.md](../gui/AGENTS.md).

2026-11-29 작성. "소유자 결정"·"있는 것"은 확정, "지시"는 착수 지시다. 측정이 지시와 어긋나면 멈추고 보고한다.

## 소유자 결정

```txt
순서     ① 미디어(이 문서) → ② Posts·분류(아래 "두 번째 슬라이스") → 그 뒤 types·statuses·settings·search
         → 편집기를 만들 때 blocks·block-renderer.  pages·comments 는 지금 범위 밖
첫 범위  기존 연결로 미디어 목록 열기 → 파일 올리기 → 반환된 id 로 상세 다시 읽기.  **합격 기준은 이 흐름뿐**.
         Posts 의 대표 이미지 연결은 두 번째 슬라이스에서 검증
경계     WP 미디어(wp/v2/media) · JMAP FileNode · AP uploadMedia(OP/C2S)는 저장 모델을 합치지 않는다
         (업로드 3영역 분리).  공유하는 건 GUI 부품뿐 — 파일 선택(네이티브 핸들), 업로드 대기열, 실패·결과 불명 표시.
         통합 업로드 추상화를 만들지 않는다
Users    전체 사용자 관리 화면은 만들지 않는다.  users/me 만 쓴다(권한 확인, 두 번째 슬라이스의 "내 글" author id)
라우트   출처를 경로에 넣는다(2026-11-29 소유자 결정):
           /files               JMAP FileNode(그대로)
           /wordpress/media     WP 미디어(이 슬라이스)
           /wordpress/posts     WP 글(두 번째 슬라이스)
         GUI 코드·fixture 는 gui/src/app/wordpress/media/.  레일엔 "WordPress" 목적지 하나 — 연결에 WordPress 가
         있을 때만 보이고, 지금은 바로 /wordpress/media 를 연다.  내부 내비게이션은 Posts 가 생길 때 더한다
         (빈 Posts 화면·WordPress 개요 화면을 미리 만들지 않는다).  JMAP 쪽을 /jmap/files 등으로 옮기는 일은
         나중에 할 수 있지만 이번 범위가 아니다
도메인   공유하는 건 파일 선택(네이티브 핸들)과 업로드 대기열뿐.  권한 판정 · 업로드 결과 해석 · 미리보기 정책은
         각 도메인에 둔다 — WP 는 서버가 준 렌디션 URL, JMAP Files 는 기존 Rust 미리보기(files_preview) 그대로
```

## 있는 것 (재사용)

```txt
연결·발견         gui/src-tauri/src/connection.rs — 홈페이지의 rel="https://api.w.org/" 로 REST 인덱스를 찾고,
                  wp/v2 네임스페이스가 있으면 users/me 로 로그인 확인.  JMAP 과 다른 origin 이면 자격증명을 주지 않고
                  알림만 낸다.  `?rest_route=` 인덱스는 로그인 미지원(기록된 한계, 이번에도 그대로)
WP 코어 모듈      core/src/wordpress.rs — users/me 문서 읽기(22줄).  이 모듈을 넓힌다
HTTP              core/src/http.rs Client — Authorization 은 자기 origin 에만.  지금 `get` 은 (본문, content-type) 만
                  돌려줘 X-WP-Total 같은 헤더를 못 넘긴다 → 응답 헤더를 함께 돌려주는 경로가 필요(지시 1)
파일 선택·드롭     gui/src-tauri/src/compose_files.rs 레지스트리(웹뷰엔 핸들만).  Files 업로드가 이미 쓴다
업로드 대기열      gui/src/app/shell/upload-queue.ts(+ upload-queue.component.ts) — 상태 uploading/done/unconfirmed/
                  conflict/failed/unknown.  "unknown" = 요청은 나갔고 답이 없음, 다시 보내지 말고 확인
Files 패턴         목록·상세 시트·선택 모드·그리드·썸네일 대기열(app/files/).  재사용은 컴포넌트 단위로 판단하고,
                  FileNode 타입을 WP 미디어에 끼워 맞추지 않는다
```

## 정확히 지킬 네 가지

### 1. 권한 — 모름과 거절을 나눈다

```txt
조회      GET wp/v2/users/me?context=edit  →  capabilities.upload_files
판정      true      업로드 켜짐
          false     명시적 거절 → 업로드 끄고 이유 표시("This account cannot upload media")
          모름      필드 없음 · 조회 실패(네트워크, 5xx, 이상한 모양) → 업로드를 **끄지 않는다**.  로그인 실패로도,
                    업로드 불가로도 해석하지 않는다.  최종 판정은 업로드 응답(403 rest_cannot_create 등)에 맡긴다
```

인증 오류 코드(코어 `wp-includes/user.php`, `class-wp-rest-users-controller.php` 확인)는 그대로 올리고 GUI 가 문장으로
바꾼다:

```txt
incorrect_password                         비밀번호가 틀렸거나 폐기됨
invalid_username / invalid_email           사용자를 찾지 못함(사용자 칸에 이메일도 받는다)
application_passwords_disabled(_for_user)  사이트/그 사용자에게 앱 비밀번호가 꺼짐
rest_not_logged_in                         인증이 성립하지 않았다.  **원인 단정 금지** — 헤더가 서버에 닿지 않은
                                           경우(일부 Apache/CGI 호스트가 Authorization 을 지움)는 "가능한 원인"으로만 안내
```

### 2. 목록 — 페이지는 공용, 필터는 리소스별

```txt
공용      page · per_page(코어 최대 100) · 응답 헤더 X-WP-Total · X-WP-TotalPages.
          GUI 는 MatPaginator: length = X-WP-Total, 마지막 페이지 판단 = X-WP-TotalPages.
          코어가 per_page 를 낮춘다고 전제하지 않는다(요청값이 그대로 쓰인다는 것만 가정하고, 받은 개수로 끝을 추측하지 않는다).
          범위 밖 page 는 400 rest_post_invalid_page_number → 첫 페이지로 돌아가 다시 읽는다
          두 헤더가 없거나 숫자가 아니면 **오류로 보인다** — 0건이나 마지막 페이지로 조용히 처리하지 않는다
          context(view|edit) · _fields(필요한 필드만) · search · orderby/order 는 공용 인자로 받을 수 있다
리소스별  media: media_type · mime_type · author · parent
          (두 번째 슬라이스 posts: status · categories · tags · author)
          필터를 공용 구조에 넣지 않는다 — 리소스마다 허용 값이 다르다
모양      Rust Serialize 구조체 {items, total, totalPages, page, perPage}.  item 은 serde_json::Value 로 보존
          (플러그인이 필드를 더한다).  GUI 타입은 쓰는 필드만, 공용 fixture 로 고정
```

### 3. 업로드 — 결과 불명은 다시 보내지 않는다

```txt
요청      **multipart/form-data 를 먼저 검토**(필드 이름 file — 블록 편집기가 쓰는 경로, 파일명은 파트의 filename).
          raw POST(본문 = 바이트)를 쓴다면 Content-Disposition 의 **filename** 을 보낸다: 코어
          get_filename_from_disposition 은 filename 만 읽고 filename* 는 모른다(7.1.2 소스 확인).  어느 쪽이든
          **한글 파일명으로 올리고 다시 읽은 응답의 저장 이름(source_url·media_details.file)까지 확인**해 INTEROP 에 적는다.
          첫 슬라이스는 title·alt_text·meta·featured_media 같은 부가 필드를 보내지 않는다 — create_item 은 첨부를 만든 뒤
          그 필드들을 처리하다 4xx 를 돌려줄 수 있어, 보내면 "4xx = 저장 안 됨"이 깨진다
성공      201 + 첨부 JSON → 반환된 id 로 GET wp/v2/media/{id}?context=edit 를 **다시 읽어** 확정(합격 기준)
거절      4xx + {code, message, data.status}(rest_cannot_create · rest_upload_* · 413 등) → "failed", code 와 함께 보존
불명      5xx(프록시 502·504 포함) · 응답 유실(전송 오류·타임아웃) → "unknown".  create_item 은 첨부를 만든 **뒤에**
          이미지 후처리(wp_generate_attachment_metadata)를 돌려 거기서 자원이 모자라 죽을 수 있다(코어 주석).
          서버에 첨부가 이미 있을 수 있으니 **자동 재전송 금지**(FileNode 와 같음).  GUI 는 "미디어 목록을 확인하세요"로
          안내하고 목록 새로고침을 연다
id 확보   코어는 첨부를 만든 직후(후처리 전) X-WP-Upload-Attachment-ID 헤더를 보낸다.  5xx 여도 이 헤더가 있으면
          id 로 다시 읽기를 시도하고, 읽히면 저장된 것("unconfirmed" → 다시 읽기 결과), 못 읽으면 "unconfirmed" 유지.
          렌디션을 다시 만드는 POST wp/v2/media/{id}/post-process(action=create-image-subsizes)는 후속
재확인 실패 201(또는 위 헤더)로 id 는 있는데 다시 읽기가 실패 → "unconfirmed"(저장됨, 아직 못 읽음)
```

### 4. Authorize Application — 후속, 이번엔 안 함

연결 개선이라 이 슬라이스와 분리한다. 구현할 때 지킬 것만 적어 둔다.

```txt
성격      OAuth 가 아니라 Application Password **발급** 흐름.  REST 인덱스의
          authentication.application-passwords.endpoints.authorization(= wp-admin/authorize-application.php)
요청      app_name · app_id(UUID 여야 함, wp_is_authorize_application_password_request_valid) · success_url · reject_url
콜백      success_url 은 루프백 http://127.0.0.1 / [::1] 허용, javascript·data 스킴 거절
          (wp_is_authorize_application_redirect_url_valid, 6.3.2+).  루프백 수신은 RFC 8252 를 참고만 한다
비밀      비밀번호가 콜백 URL 쿼리(user_login, password)로 온다 → **그 URL 을 로그·오류 메시지·크래시 보고에 남기지 않는다**.
          받은 즉시 기존 자격증명 저장 경로로 넘기고 문자열을 버린다
```

## 지시

0. **코어 `wordpress` 모듈 확장**: 헤더를 돌려주는 GET(지시 1의 페이지 정보), 바이트 POST(업로드), 오류 본문
   `{code, message, data.status}` 를 잃지 않는 오류 경로.  JMAP 의 `Error::Problem` 에 끼워 넣지 말고 WP 오류를 따로
   나타낼지 구현자가 판단·보고(둘로 복제 금지).  Authorization 은 지금처럼 자기 origin 에만.
1. **Tauri 명령**(얇은 래퍼, 반환은 Rust `Serialize` + 공용 fixture `gui/src/app/wordpress/media/media.fixture.json`):
   `wp_me`(capabilities 포함, 위 1의 세 판정이 드러나는 모양) · `wp_media_list`(page, perPage, 공용 인자, media 필터) ·
   `wp_media_get`(id) · `wp_media_upload`(핸들 → POST → 다시 읽기, 결과는 ready/failed/unknown/unconfirmed).
   연결은 명령마다 connectionId.  업로드 파일 크기 한도는 서버가 알려 주지 않으므로 사전 검사하지 않는다(413 은 거절,
   5xx 는 불명 — 위 3).  결과 모양: ready{item} · failed{code, message, status} · unknown{status?, attachmentId?} ·
   unconfirmed{attachmentId, error}.
2. **GUI `/wordpress/media`**(코드는 `gui/src/app/wordpress/media/`): 레일의 "WordPress" 목적지가 연다.  목록(표 + MatPaginator, 그리드는 나중), 업로드 버튼(권한 판정 1),
   공용 업로드 대기열, 상세 시트(제목 · 파일명 · MIME · 크기 · 업로드 날짜 · 작성자 id · alt_text · 원본 URL ·
   media_details.sizes 렌디션 목록).  **미리보기는 WP 렌디션 URL 을 그대로 쓴다**(2026-11-29 소유자 결정 — Files 처럼
   Rust 에서 재인코딩하지 않는다).  API 응답이 준 URL 만 쓰고 직접 조립하지 않으며, 썸네일은 sizes 의 작은 렌디션
   (thumbnail/medium)을, 없으면 아이콘.  <img> 는 인증 헤더 없이 가므로 비공개 미디어는 안 보일 수 있다 — 그때도 아이콘.
   미리보기는 합격 기준이 아니다: 안 보여도 목록·업로드·다시 읽기가 되면 합격.
3. **보고**: 검증한 사이트(버전, 퍼머링크 구조, 사용자 역할)와 응답 실측(헤더 포함)을 `docs/INTEROP-WP-REST.md` 에.

## 하지 않는 것

```txt
OAuth · Authorize Application(후속) · 전체 Users 관리 · pages · comments · 미디어 편집(제목·alt 수정은 두 번째 이후)
· 렌디션 재생성(post-process) · 삭제(기본 설정은 MEDIA_TRASH 가 꺼져 있어 media DELETE 가 force=true 없이는 rest_trash_not_supported —
즉 영구 삭제다.  따로 확인 대화 설계 뒤) · `?rest_route=` 사이트 로그인 · 업로드 자동 재전송
```

## 후속 — Settings 의 WordPress 상세 (Posts 착수 때 판단)

이번엔 기존 연결 개요의 WordPress 카드만 유지한다. `wp_me` 는 미디어 업로드 권한 확인에만 쓰고 설정 라우트·권한 관리 UI 로
넓히지 않는다.

후속: `Settings › Connections › 연결 › WordPress`(`/settings/connections/:id/wordpress` — settings-crumbs 는 이미 이 경로의
라벨을 안다)에 현재 사용자·역할·주요 권한과 REST 인덱스가 광고한 네임스페이스를 읽기 전용으로 표시한다. 권한 조회
실패는 "확인 못 함"으로 표시하며, 활성 연결을 바꾸지 않는다.

## 두 번째 슬라이스 — Posts · 분류 (예고, 지시 아님)

```txt
범위      Posts 목록·상세·초안 만들기, status · categories · tags 필터, 대표 이미지 선택(featured_media ← 첫 슬라이스의 미디어)
분류      categories · tags 는 글의 id 배열.  다른 분류는 wp/v2/taxonomies 의 rest_base 로 찾는다(이름을 하드코딩하지 않음)
내 글     users/me 의 id 를 author 필터로.  사용자 목록 화면은 만들지 않는다
```

## 검증

```txt
cargo test --manifest-path gui/src-tauri/Cargo.toml --lib      명령 모양 ↔ fixture
node --test "gui/src/**/*.spec.ts"                            fixture ↔ GUI 타입·문장
실창(디버그 포트)  목록 열기 → 업로드 → 반환 id 다시 읽기.  권한 false 계정 · 권한 조회 실패 · 결과 불명(전송 중 끊기)
                  각 한 번.  테스트로 올린 첨부는 끝나고 지우되, 원래 있던 미디어는 건드리지 않는다
검증 사이트        staging(HTTPS, WP.com Atomic)에서 바로 검증해도 된다(2026-11-29 소유자).  먼저 공개 인덱스
                  GET /wp-json/ 에 authentication.application-passwords 가 있는지 본다 — 호스트·보안 플러그인이 꺼 둘 수
                  있다.  앱 비밀번호는 소유자가 staging 에서 만들어 앱에 직접 넣는다(에이전트는 값을 다루지 않는다).
                  Atomic 은 업로드에 프록시·크기 제한이 따로 있을 수 있으니 실측한 한도·응답을 INTEROP 문서에 적는다
```
