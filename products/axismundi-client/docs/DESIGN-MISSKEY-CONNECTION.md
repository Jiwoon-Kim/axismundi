# Misskey API 연결

Settings › Connections에서 Misskey API에 로그인하고, 그 연결이 무엇을 알고 있는지 보여 주는 화면의 설계.
`/misskey` 라우트(홈·노트·스레드)는 이 연결 위에 따로 선다([DESIGN-PLATFORM-ROUTES.md](DESIGN-PLATFORM-ROUTES.md)).
검증 기준 버전: Misskey 2026.12.1 (`core::misskey::VERIFIED_AGAINST`), 로컬 `https://localhost:18892`.

## 1. API 모양

- 모든 엔드포인트가 `POST /api/<name>` + JSON 본문. 토큰은 `Authorization: Bearer`(OpenAPI의 `bearerAuth`)로 보낸다. 본문 `i`는 쓰지 않는다.
- JMAP과 닮은 점: POST JSON RPC, 서버가 자기 능력을 문서로 알려 줌(`meta`·`endpoints` ↔ Session capabilities), `대상/동작` 이름.
  다른 점: 호출 하나에 요청 하나(배치·back-reference 없음), `state`/`changes` 동기화 없음(스트리밍 채널이 따로 있음).
  그래서 연결 화면은 JMAP Capabilities 탭처럼 **그룹별 표 + 이 앱 사용 표시**로 만들었다. 동기화 모델은 가져오지 않는다.

## 2. 발견

- `POST /api/meta`(공개)에 `version` 문자열이 있으면 Misskey API로 본다. `features.miauth`가 false면 로그인 계획에 넣지 않는다.
- Discovery 체크박스 "Misskey API"는 기본 꺼짐(Mastodon API와 같음). 루프백 밖은 HTTPS만.

## 3. 인증: MiAuth

- 결정: MiAuth. OAuth는 IndieAuth 방식이라 `client_id`가 서버가 가져갈 HTTPS 페이지여야 하는데 데스크톱 앱엔 그게 없다. 앱 비밀번호는 쓰지 않는다.
  사용자가 직접 만든 토큰을 붙여 넣는 수동 경로는 나중에 선택지로 둘 수 있다(미구현).
- 흐름: 시스템 브라우저로 `/miauth/{uuid v4}?name=Axismundi Client&permission=…`(**callback 없음**) → 앱은
  `POST /api/miauth/{session}/check`를 2초마다 물음 → 사용자가 서버 페이지에서 승인하면 check가 토큰을 한 번 줌
  → `/api/i`로 계정 확인 → 저장. 승인 뒤 브라우저는 Misskey의 완료 화면에 머문다(탭은 사용자가 닫음).
  - **callback을 뺀 이유**(2027-01-01 실측): misskey.io 앞단(Cloudflare)은 Referer에 `callback=http://127.0.0.1:…`나
    `localhost`가 든 요청을 차단 페이지(403)로 막는다. 승인 페이지 HTML은 오지만 그 페이지의 CSS·JS 요청이 주소 전체를
    Referer로 싣기 때문에 `APP_IMPORT` 오류와 "you have been blocked"가 난다. callback 없음·`https://example.org`는 200.
    `[::1]`·`127.0.0.2`도 지금은 통과하지만 규칙 피하기라 쓰지 않는다. MiAuth의 callback은 선택 항목이다.
  - check는 2026.12.1에서 엔드포인트 밖의 fastify 라우트라(`ApiServerService.ts`) Misskey 호출 제한이 없다. 그래서
    간격은 앱이 정한다: `{ok:false}` = 승인 대기(2초), 429·응답 없음 = 간격 두 배(최대 30초)로 계속, 그 밖의 거절(차단
    페이지 403, 5xx) = 같은 답이 올 것이므로 멈추고 오류 표시.
  - Mastodon OAuth는 코드 교환에 redirect가 필요하므로 루프백 콜백을 그대로 쓴다.
- 거절 콜백이 없다. 거절하면 취소나 10분 시한까지 기다린다.
- MiAuth 토큰은 서버 페이지에서 **승인하는 순간** 만들어진다. 앱이 기다림을 취소한 뒤에 남은 브라우저 페이지에서
  승인하면, 아무도 가져가지 않는 토큰이 서버에 남는다(세션 id를 버렸으므로 앱이 해지할 수도 없음). 2027-01-01
  리액션 권한 시험에서 실제로 생겼다. 사용자는 Misskey 설정 › 액세스 토큰에서 지울 수 있다. Mastodon OAuth는
  코드를 교환해야 토큰이 생기므로 이 문제가 없다. 그래서 대기 중 버튼은 "Cancel"이 아니라 "Stop waiting"이고,
  승인하지 않을 거면 브라우저 탭도 닫으라고 안내한다.
- 권한의 단위는 버튼이 아니라 **사용자가 하려는 일**이다(2027-01-01 결정). 기능마다 브라우저로 다시 보내지 않도록,
  새 연결 기본값은 **일반 계정이 쓸 수 있는 읽기 전부 + 쓰기 전부**다(`misskey::DEFAULT_PERMISSIONS`, 2027-01-01 결정).
  Misskey는 권한 이름을 잘게 나눴을 뿐 Mastodon의 `read`·`write`와 같은 묶음이고, 앱에 아직 없는 기능(글쓰기·Drive
  등)도 청사진에 있으니 미리 받는다. 목록은 2026.12.1 `/api.json`에서 어떤 엔드포인트가 요구하는 권한만 골랐다:
  읽기 18개(`READ_PERMISSIONS`) + 쓰기 21개(`WRITE_PERMISSIONS`). 뺀 것: 요구하는 엔드포인트가 없는 이름
  (`read:messaging`·`write:messaging`은 misskey-js consts.ts에 deprecated 표시, `read:user-groups`·`write:user-groups`,
  `read:reactions`)과 관리자 권한(`read:admin:*`·`write:admin:*`, 일반 계정은 못 씀). 관리자 기능(서버 미디어 조회
  `admin/drive/files` = `read:admin:drive` 등)에 필요한 권한은 Access의 Administration에서 고른다(화면은 미구현).
  Misskey를 올리면 `/api.json`으로 목록을 다시 잰다(테스트가 개수 18·21을 고정).
- 읽기 전용 선택지는 없다(2027-01-01 만들었다가 같은 날 뺌). 막히는 건 계정이 아니라 그 토큰이고, 승인 한 번이면
  풀리므로 지켜 주는 게 없다. 권한을 좁히거나 넓히는 건 **Access 탭** 하나에서 한다.
- **Access 탭**(Mastodon Access와 같은 흐름): 승인 때 요청한 권한 → Change access에서 목록 고르기 → "Authorize in browser"로
  MiAuth 한 번. 보내는 목록은 **고른 그대로**라 빼기도 된다(`misskey_sign_in`의 `permissions`, `permissions_to_ask(.., chosen)`).
  앱이 모르는 이름은 버리지 않고 거절한다. 저장된 연결만, 같은 계정이어야 하고, 승인되면 새 토큰이 같은 연결 id를 이어받은
  뒤 옛 토큰을 해지한다. 취소·실패면 그대로.
  - 고른 목록과 오류는 **고른 연결 id에 묶는다**. 라우트는 `:id`만 바뀌면 페이지를 재사용하므로, 안 묶으면 alice에서 고른
    목록이 admin 연결의 승인에 실릴 수 있다(Codex 리뷰 P2, 2027-01-01).
  - 같은 계정 확인이 필요한 이유: Misskey 웹은 여러 계정에 동시에 로그인할 수 있고, MiAuth 페이지는 승인 전에 **계정
    선택**을 띄운다(그 브라우저에서 현재 보고 있는 계정과 무관). 다른 계정을 고르면 앱은 그 새 토큰을 바로 해지하고
    "You approved as …"를 띄우며 연결은 그대로 둔다(2027-01-01 실측: alice 연결에 admin으로 승인 → admin 쪽 새 토큰 0개).
  - General(기본값 39개)과 Administration(42개) 두 묶음, 묶음마다 **Read 열과 Write 열**(Mastodon Access처럼 나란히),
    열마다 전체 선택 체크박스(일부면 중간 상태)와 개별 체크박스. General = 읽기 18·쓰기 21, Administration = 읽기 18·쓰기 24.
    열은 접두사(`read:`/`write:`)로 나눈다(core 테스트가 모든 이름이 한쪽에 든다는 걸 고정).
  - **NON-STANDARD(Misskey 쪽)**: Misskey에는 Mastodon의 `read`/`write` 같은 묶음 권한이 없다. 토큰 목록에 엔드포인트의
    `kind`와 **같은 문자열**이 있어야 통과한다(`ApiCallService.ts` `token.permission.some(p => p === ep.meta.kind)`). 그래서 열의
    전체 선택은 화면에서 여러 개를 한 번에 고르는 것일 뿐, 보내는 건 늘 개별 이름 목록이다. 새 권한이 생기면 앱이 목록을 알아야 한다.
  - 같은 줄의 다른 조건: `kind`가 없는데 로그인이 필요한 엔드포인트는 어떤 제3자 토큰도 못 부른다(웹 전용). 권한 부족과는 다른
    제약이라 Routes에서 따로 구분할 일(미구현).
    Misskey 자체의 "액세스 토큰 생성" 창(`MkTokenGenerateWindow.vue`)도 일반/관리자로 나누고 관리자 칸은 `iAmAdmin`일 때만 보인다.
  - `read:account`(`REQUIRED_PERMISSION`)는 고정: 복원과 타임라인이 `i`를 읽는다.
  - Administration은 관리자·모더레이터 계정에게, 또는 토큰에 이미 관리자 권한이 있으면(뺄 수 있게) 보인다. 기본값엔 없다.
    목록은 misskey-js consts.ts의 관리자 권한 42개(`ADMIN_PERMISSIONS`). **NON-STANDARD(Misskey 쪽)**: 2026.12.1
    엔드포인트는 4개를 더 요구하지만(`read/write:admin:system-webhook`, `read/write:admin:abuse-report:notification-recipient`)
    승인 페이지(`miauth.vue`)가 misskey-js 목록에 없는 이름을 버리므로 어떤 MiAuth 토큰도 가질 수 없다.
  - Overview는 "General n/39 · Administration n/42" 요약만(바로 옆이 Access 탭이라 링크 버튼은 뺌). 리액션 권한이 없으면 리액션 버튼이 Access로 보낸다.
- 새 연결은 기본값, **다시 로그인(Sign in again)은 마지막으로 승인한 목록**을 요청한다(Access에서 뺀 게 기본값으로
  되돌아가지 않음). 기본값·관리자 목록 밖의 저장된 권한은 빼고, 순서는 늘 기본값→관리자 순.
- 저장하는 건 **승인 때 요청한 목록**이다. MiAuth 페이지는 권한을 빼는 선택지가 없지만, 자기 버전 misskey-js 목록에 없는
  이름은 버린다(`miauth.vue` `_permissions`). 실제 토큰 권한은 `/api/i`도 안 알려 주고 `i/apps`는 `secure`라 제3자 토큰이
  못 부른다. 그래서 검증한 버전(2026.12.1)에서만 "요청 = 토큰"이고, 다른 버전·포크에선 체크된 권한이 거절될 수 있다.
  화면도 "Permissions asked at approval"로 부른다(Codex 리뷰 P3, 2027-01-01).

## 4. 저장과 해지

- `saved::MISSKEY_MIAUTH = "misskey-miauth"`. 비밀값은 `{base, token, permissions}` JSON, OS 자격 증명 저장소에만.
- 재시작하면 저장된 토큰으로 `/api/meta` + `/api/i`를 다시 읽어 복원. 401/403이면 "Sign-in required" → 브라우저로 다시 승인.
- 다시 승인한 계정이 저장된 것과 다르면 거절하고 새 토큰은 해지한다. 같으면 새 토큰으로 바꾸고 이전 토큰을 해지한다.
- 로그아웃·삭제 시 `i/revoke-token {token}`(토큰 스스로 해지 가능; 핸들러 안에서 인증 확인)을 백그라운드로 보낸다. 오프라인이면 실패해도 로컬 비밀값은 지운다.

## 5. 연결 화면

- Overview: 서버(이름·주소·버전·MiAuth), 이 로그인(핸들·플래그와 역할·요청한 권한).
- Account: `isAdmin`/`isModerator` 플래그, 할당된 `roles`, 합쳐진 `policies`를 **따로** 보여 준다.
  관찰(2026.12.1, 역할 없는 계정): admin과 alice의 `policies`가 같았다(39개 키). 플래그와 정책은 다른 사실이다.
  역할 제한 커스텀 이모지는 리액션 피커에서 `roles`의 id로 거른다(`checkReactionPermissions`).
- Routes: 서버의 `POST /api/endpoints`(2026.12.1: 437개). 세 상태를 섞지 않는다:
  - **서버에 있음** = 목록에 있음.
  - **이 앱에서 씀** = `core::misskey::USED_ENDPOINTS`.
  - **이 토큰으로 응답을 봄** = 이 앱이 실제로 본 것만: `i`(로그인 때 토큰으로), `meta`·`endpoints`(토큰 없이). 나머지는 "Unconfirmed".
    목록에 있거나 관리자 플래그가 있다고 "호출 가능"으로 표시하지 않는다. 알아내려고 쓰기 API를 부르지 않는다.
  - **Documented** 열: 서버 `/api.json`이 적은 권한과 로그인 필요 여부. 이 토큰이 부를 수 있다는 뜻이 아니다.
- Permissions: 서버 `/api.json`(OpenAPI 3.1, 2026.12.1에서 약 1.3 MB)을 탭을 열 때 읽어 **권한 → 엔드포인트**로 묶는다. misskey-js의 86개 목록은 번들하지 않는다.
  - NON-STANDARD 읽기: OpenAPI엔 작업별 권한 필드가 없고, Misskey는 생성된 설명문에만 적는다(`**Permission**: *kind*`, `**Internal Endpoint**`, `gen-spec.ts`). 로그인 필요는 `security`(bearerAuth)로 읽는다.
  - 2026.12.1 실측: 437개 중 권한 있음 298(85종, 내부 제외 81종), Internal 51(권한 있음 12 + 없음 39), 로그인 불필요·권한 없음 100. "로그인 필요·권한 없음"인 39개는 전부 Internal이다.
  - 권한은 평면 문자열이다(`ApiCallService`가 그대로 비교). 상위 권한·와일드카드가 없다. 권한 추가 = 전체 목록으로 브라우저 재승인 → 새 토큰.
  - "Token scope (source rule)" 열은 2026.12.1 소스 규칙(`ApiCallService.checkAccess`)을 문서에 적용한 것이다. 앱이 호출해 본 결과가 아니다. 서버 버전이 2026.12.1이 아니면(다른 버전·포크) "Unconfirmed on this version"으로 두고 판정하지 않는다.
    - Internal → 앱 토큰 거절(`secure`: 웹 클라이언트 자체 세션만).
    - 권한 있음 → 토큰에 그 권한이 있어야 한다("Scope check passes"는 스코프 조건만 충족, 역할 검사는 따로). 로그인이 필요 없는 엔드포인트도 토큰을 보내면 검사한다(`clips/show` 등).
    - 로그인 필요·권한 없음 → 앱 토큰 거절.
    - 로그인 불필요·권한 없음 → 권한 검사 없음. 이것을 "토큰 없이 호출 가능"으로 표시하지 않는다.
  - 역할 요구(`requireAdmin`·`requireModerator`·`requiredRolePolicy`)는 문서에 없다. 루트 사용자(초기 설정 계정)는 역할 없이 관리자다.
  - "Seen answering"은 Routes와 같은 증거 규칙을 쓴다.
- JSON: `/api/meta`와 `/api/i`를 지금 다시 가져와 보여 준다.
