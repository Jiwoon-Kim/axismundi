# 설계 — Mastodon API 연결 (2026-12-29)

상태: 연결(OAuth 로그인·저장·복원·재로그인) 구현. Connections 상세, 라우트 카탈로그, `/mastodon`
라우트는 아직 없음. 플랫폼 라우트 전체 방향은 [DESIGN-PLATFORM-ROUTES.md](DESIGN-PLATFORM-ROUTES.md).

## 1. "Mastodon API"는 인터페이스 이름

- Add a connection의 체크박스는 **어떤 API를 탐색할지**를 고른다(WordPress·JMAP·ActivityPub과 같은 층).
  인증 방식(OAuth)은 고르지 않는다. 발견되면 그 서비스의 로그인 동작(브라우저 로그인)이 붙는다.
- Mastodon API는 Mastodon만 내지 않는다(포크, Pixelfed·GoToSocial류, WordPress 플러그인). 탐색은
  `/api/v2/instance`(+`version`)와 RFC 8414 OAuth 메타데이터만 본다. 서버 종류는 탐색에서 판정하지 않는다.
- 같은 주소에서 WordPress와 Mastodon API가 함께 발견되면 둘 다 보여 주고 **연결은 따로** 만든다.
  연결 경계 = 인증 프로필(Application Password ≠ OAuth 토큰).

## 2. 로그인 — 시스템 브라우저 + loopback (RFC 8252)

- 내장 WebView에 로그인 폼을 띄우지 않는다(§8.12). 비밀번호는 서버 페이지에만 들어간다. Mastodon REST에는
  비밀번호 인증이 없다(Password Grant 제거). 공식 Android 앱도 Custom Tab + authorization code.
- redirect는 `http://127.0.0.1/callback` 한 번 등록, 요청마다 임의 포트. Doorkeeper 5.9.10은 loopback **IP
  리터럴**일 때만 포트를 무시한다(`localhost`는 해당 없음, 소스 확인).
- PKCE S256 필수(메타데이터에 없으면 로그인 거부). state 불일치·다른 경로 요청은 무시하고 계속 기다린다.
  브라우저 페이지는 토큰 교환 전이므로 "Approval received"까지만 말한다. 페이지는 앱 이름("Axismundi Client")과
  결과, "이 탭을 닫고 앱으로" 안내만 보인다. 닫기 버튼은 두지 않는다(스크립트는 자기가 연 창만 닫을 수 있다).
  주소창의 `code`는 지우지 않는다: 이미 소진됐고 PKCE verifier 없이는 교환할 수 없다(소유자, 2026-12-29).
- 등록 이름은 **"Axismundi Client"**(소유자, 2026-12-29). "Axismundi"는 WordPress 서버 소프트웨어(NodeInfo)
  이름이라 겹치지 않게 하고, Store 등록 이름과 맞춘다. 저장된 앱 등록에 이름을 함께 두어, 이름이 다르면 다시 등록한다.
- 취소·새 로그인으로 대체된 시도는 **연결을 받아들이는 잠금 안에서** 거부한다(토큰 교환 중 취소 포함).
  거부된 시도의 토큰은 서버에서 철회한다.

## 3. scope — 승인 시점에 정하고, 늘릴 때는 재승인

- 세 층을 나눈다(2026-12-29 결정).
  - **서버가 아는 scope**: 카탈로그의 47개 전부. Access 탭에 조회용으로 보인다.
  - **앱 등록 = 요청할 수 있는 상한**: `read write push admin:read`. 쓰는 기능이나 붙이기로 정한 기능만 넣는다
    (글쓰기는 붙일 예정, `admin:write`·`follow`·`profile`은 넣지 않음). 등록만으로 권한이 생기지 않는다.
    Doorkeeper `ScopeChecker`는 등록된 문자열과 정확히 같은 scope만 받으므로, `read:statuses` 같은 세부
    scope는 요청할 수 없다. Access 탭에서 고를 수 있는 것은 `write`·`push`·`admin:read`뿐이다.
    등록 범위가 바뀌면 다음 로그인에서 앱을 한 번 다시 등록하므로(`client_for`), 범위는 그게 필요한 릴리스에서만 바꾼다.
  - **토큰에 부여된 scope**: 실제 승인 결과. 체크박스는 다음 승인 요청일 뿐이고, 현재 권한은 브라우저
    재승인이 끝나고 같은 계정임을 확인한 뒤에만 바뀐다.
- 새 연결은 `read write push`를 요청한다(Mastodon 클라이언트 문서 예시와 같음). `admin:read`는 첫 승인
  화면에 넣지 않고, 필요할 때 Access에서 추가로 승인받는다.
- 재로그인 범위: 저장 목록(`saved.rs`의 `scopes`, 키체인 아님 — §4 한도)에 마지막으로 부여된 scope를
  복원·승인 때마다 기록하고, 저장된 연결을 브라우저로 다시 로그인할 때는 그 scope(지금 등록 범위에 있는 것만)를
  요청한다. 기록이 없는 저장 연결(기록 도입 전 저장분)은 무엇을 받았는지 모르므로 `read`만 요청한다.
  기본 `read write push`는 새 연결에만 쓴다(`scopes_to_ask`).
- `admin:read`는 역할을 주지 않는다. 관리 화면 노출 = 역할 권한(`role.permissions` 비트) × 토큰 scope,
  최종 판정은 서버 응답(403). Moderator의 `server_checks`는 403이 아니라 빈 배열이라 "문제 없음"으로 그리면 안 된다.

## 4. 저장

- 키체인 값은 origin·client·token만(`mastodon::Secret`). 인스턴스 정보는 복원 때 다시 읽는다.
  Windows Credential Manager 값 한도 2560바이트(UTF-16) — 처음엔 scope 목록까지 넣어 저장 실패.
- 앱 등록은 origin마다 한 번(`mastodon-app:{origin}`), 토큰은 계정마다. 재사용 전 client_credentials로
  서버가 client를 아는지 확인하고, **`invalid_client`일 때만** 재등록(그 외 4xx·5xx는 재사용). 확인용 앱 토큰은 즉시 철회.
- 토큰은 만료 없음(`expires_in: null`). 재승인이 필요한 경우: 서버에서 철회, Axismundi 로그아웃·Remove,
  키체인 유실. 저장 연결이 "Sign-in required"면 비밀번호 대신 브라우저 버튼, **저장 키에 묶고 같은 계정일 때만** 교체.
- 로그아웃(개별·전체·Remove)은 모두 토큰을 서버에서 철회 시도(오프라인이면 로컬만 지움).

## 5. 읽기 — Home, 스레드

- `/mastodon`의 본질은 마이크로블로깅 경험이고 관리는 그 옆 구역이다(소유자, 2026-12-29). 할 일은
  **Mastodon 웹 UI를 그대로 옮기는 것**이다(소유자, 2026-12-29): 화면 구성과 흐름은 Mastodon 웹을 기준으로 하고,
  여기서 새로 고안하지 않는다. 그래서 `/mastodon`은
  역할과 상관없이 **Home**으로 들어가고, Reports·Accounts는 `/mastodon/admin` 아래 list-detail로 남는다.
- Home은 **단일 피드**(읽기 폭 640px)다. 피드의 글은 그 자체가 읽을 내용이라 list-detail로 나누지 않는다.
  글을 누르면 같은 열이 스레드(`/mastodon/statuses/:id` = `statuses/:id` + `context`)로 바뀌고, 뒤로 가면
  **보던 글이 같은 높이로** 돌아온다(맨 위에 걸린 글 id와 그 오프셋을 스크롤할 때마다 기억). 넓은 창에서도
  두 번째 칸을 채우지 않는다.
- 갱신은 처음 열기·아래로 더 불러오기(`max_id`)·새로고침 버튼뿐이다(스트리밍·Web Push·공개 라이브 피드는 각각
  별도 기능, 나중). 새로고침은 새 글을 **위에 얹고 읽던 글을 움직이지 않는다**. 새 글이 한 페이지보다 많으면
  옛 목록을 아래에 두고 사이에 "Load missing posts" 틈을 남긴다. 틈은 여러 개일 수 있고 각각 따로 메운다.
  새로고침·틈 메우기가 이미 있는 글을 다시 받으면 그 자리에서 내용만 바꾼다(수정·새 경고문·숫자).
  병합은 id 범위로 한다: 받은 페이지는 자기 마지막 글부터 위쪽 끝(첫 페이지는 최신, 틈 메우기는 그 틈)까지
  빠짐없는 구간이라, 그 안의 글은 모두 넣고, 덮인 틈은 닫히거나 페이지 아래로 줄어든다. Mastodon id는 시간순으로
  커지는 숫자 문자열이다(길이 → 자릿값으로 비교). 알림("N new posts"/"No new posts")은
  상단 바에 떠서 흐름을 밀지 않는다.
- REST `Status`는 JSON-LD가 아니다. AP 리더를 거치지 않고 core `mastodon_timeline`이 Mastodon 필드 그대로 읽는다.
  가림도 **Mastodon 규칙**이다(ActivityPub 쪽 가림 정책과 별개, 소유자 2026-12-29):
  - `spoiler_text`가 있으면 경고문만 보이고 글 전체를 접는다(본문·투표·인용·첨부·링크 카드). 접힌 동안 첨부는
    `sensitive`와 상관없이 불러오지 않는다.
  - `sensitive`는 첨부만 가린다. 경고문이 없으면 본문은 펼친 채다. 경고문을 펼친 뒤에도 민감한 첨부는 따로 연다.
    가린 첨부는 **불러오지도 않는다**.
  - 시작 상태는 계정의 `GET /api/v1/preferences` `reading:expand:spoilers`·`reading:expand:media`
    (default/show_all/hide_all)를 따른다. 못 읽으면 Mastodon 기본값.
- 미디어는 피드에서 `preview_url`, 열 때 `url`(연결 서버 사본 또는 미디어 프록시). `remote_url`(원본)은
  기본 경로로 쓰지 않는다. 표시 부품(정화된 HTML 본문, Rust 이미지 로더)은 AP 리더 것을 공유하고, 무엇을
  보일지는 Mastodon 필드로 정한다("코어 의미는 분리, GUI 표현은 공유").
- **프로필**(`/mastodon/accounts/:id` = `accounts/:id` + `accounts/:id/statuses`): 내 계정과 다른 계정이 **같은
  화면**을 쓴다. 내 것은 섹션 메뉴 Profile에서, 남의 것은 카드의 작성자·부스트한 사람·본문 멘션에서 들어간다.
  헤더 이미지·아바타·이름·핸들·소개·필드(인증 표시)·가입일·숫자, 그리고 Posts(고정 글 먼저, 답글 제외) /
  Posts and replies / Media. 계정·탭마다 목록과 보던 자리를 기억해(최근 8개 프로필) 스레드에서 돌아와도 같은
  자리다. Connections › Current user는 연결 진단이고, 이 화면은 사람과 그 글을 보는 화면이다. 편집·팔로우는 나중.
- **카드의 목적지는 나뉜다**: 작성자 아바타·이름 → 프로필, 시각 → 스레드, 미디어 → 미디어, 본문 멘션 → 앱 안
  프로필(다른 링크는 밖으로). 그 밖의 빈 곳은 스레드를 열되, 링크·버튼 위의 클릭과 글자 선택은 열지 않는다.
  나중에 붙일 좋아요·북마크도 버튼이라 스레드로 넘어가지 않는다. Mastodon에서 가져오는 것은 이 탐색 흐름이고
  픽셀 치수 전부가 아니다(폭·아바타 크기는 지금 맞추지 않음).
- **본문은 Mastodon 전용 렌더러**(`mastodon-content.ts`)가 그린다. AP 공유 본문 컴포넌트를 쓰지 않는다: API마다
  HTML 규칙·sensitive·CW·멘션·이모지 해석이 달라서, 해석은 각 API의 어댑터와 렌더러가 맡고 공유 GUI 부품은
  이미 정해진 결과만 그린다(이미지 로더·가림 버튼). Mastodon 규칙은 5.0.4 소스를 따른다: `MASTODON_STRICT`
  태그 집합, 남기는 클래스(microformats·`mention`·`hashtag`·`invisible`·`ellipsis`·`quote-inline`), 줄인 링크는
  `invisible`을 숨기고 `ellipsis` 뒤에 "…", 인용 카드를 실제로 그리는 글만 `quote-inline`("RE:" 줄)을 지운다.
- **인용 상태**: REST의 `quote.state`를 그대로 들고 와 웹의 `useQuoteError`와 같은 문구로 보인다(`quote-model.ts`).
  `pending`은 "Post pending"과 "Learn more", `revoked`는 "Post removed by author", 원문이 없는 나머지는 모두
  "Post unavailable". 승인 판단은 서버가 하고 앱은 결과만 보인다(FEP-044f 승인을 다시 검증하지 않는다). 차단·뮤트한
  계정의 글(`blocked_account`·`blocked_domain`·`muted_account`)은 서버가 **원문과 함께** 보내므로 가리는 것은 앱의
  일이고, "Show anyway"로 본다. NON-STANDARD: "Learn more" 설명은 팝오버가 아니라 줄 아래에 펼친다. 확인용 데이터는
  로컬 서버의 `seed-quote-states.rb`.
- **중첩 인용**(A → B → C): 카드는 한 단계만. REST는 B의 `quote`를 `ShallowQuoteSerializer`로 보내
  (`quoted_status_id`뿐) C의 본문이 없다. Mastodon 웹은 C가 마침 store에 있으면 B 카드 아래에 "Post from
  {작성자} • 시각" 한 줄 링크를 붙이고(B에 CW가 있거나 링크 카드가 있으면 대신 안 붙이거나 카드 URL), 없으면
  아무것도 안 붙인다. 우리는 C를 따로 읽지 않으므로 B 미리보기의 "RE:" 줄을 남겨 C로 가는 길로 쓴다.
- **커스텀 이모지는 그 엔티티가 보낸 것만**: 본문·CW는 `Status.emojis`, 이름·소개·필드는 `Account.emojis`, 투표
  선택지는 `Poll.emojis`. 같은 shortcode도 서버마다 그림이 다르므로 `GET /api/v1/custom_emojis`(작성창 선택기용)로
  기존 글을 그리지 않는다. 정지 이미지(`static_url`)를 쓰고, 받기 전·실패 시엔 `:shortcode:` 글자를 남긴다.
- 이번 범위는 읽기만: 답글·부스트·좋아요 수는 보이기만 하고 누를 수 없다. 커스텀 이모지(`:shortcode:`)는
  아직 글자 그대로 보인다.

## 6. 버전

- **최저 지원 = 5.0.4**(소유자, 2026-12-29). Mastodon은 호환 클라이언트 대상이자 비교 대상이고, Axismundi의
  ActivityPub 동작 기준은 자체 서버·클라이언트다. 그래서 4.3.0 이전(OAuth 메타데이터 없음)용 우회 탐색은 만들지 않는다.
  더 낮은 서버는 막지 않고 "지원 범위 밖"으로만 표시한다(버전 문자열 앞 숫자만 비교, `5.0.4+glitch`=5.0.4).
- 공식 클라이언트 가이드(intro·token·authorized)와 대조함: 앱 등록·code 교환·`verify_credentials` 순서 일치,
  수동 코드 복사 대신 loopback+state+PKCE, `client_credentials`는 등록 재사용 확인에만.

- 연결 서버 버전(`/api/v2/instance.version`), 클라이언트 검증 기준(`VERIFIED_AGAINST` = 5.0.4),
  라우트 카탈로그 버전은 **따로** 표시한다. 카탈로그를 새로 뽑았다고 검증 기준이 올라가지 않는다.
- 카탈로그는 앱에 한 벌(최신 검증 버전)만 넣는다. Mastodon에는 `wp-json` 같은 라우트 인덱스가 없어서,
  실행 중인 해당 버전 서버의 `Rails.application.routes`에서 뽑는다(5.0.4: `/api`·`/oauth`·`/.well-known`·
  `/nodeinfo` 아래 323개, admin 64). 로컬 Docker는 카탈로그 생성·관리 기능 검증용이고 사용자에겐 필요 없다.

## 7. 남은 결정

- 서버 종류(Mastodon/Pixelfed/…)를 NodeInfo로 읽을지, 라우트 레이아웃 프리셋처럼 사용자가 정하게 할지.
  소유자(2026-12-29): Pixelfed는 Mastodon이 쓰지 않는 확장이 있어서, 나중에 **연결 단계에서 선택하거나
  옵트인**하는 장치가 필요할 것. Pixelfed·호환 서버의 라우팅은 **이번 범위에서 보류**(전부 Mastodon 화면에
  넣기로 정한 것이 아니다).
- 검색: `GET /api/v2/search`의 `resolve=true`는 **서버가** WebFinger·원격 조회를 한다(우리 AP 라우트는
  클라이언트가 직접). `/mastodon`은 WebFinger를 직접 부르지 않는다.
