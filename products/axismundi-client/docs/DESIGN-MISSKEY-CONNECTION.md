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
- 흐름: 루프백 리스너를 먼저 연다 → 시스템 브라우저로 `/miauth/{uuid v4}?name=Axismundi Client&callback=http://127.0.0.1:{port}/callback&permission=…`
  → 사용자가 서버 페이지에서 승인 → 브라우저가 `callback?session=`으로 옴 → 세션 id가 이 로그인의 것일 때만 받음(다른 값은 400, 대기 계속)
  → `POST /api/miauth/{session}/check`로 토큰 받기(서버가 한 번만 줌) → `/api/i`로 계정 확인 → 저장.
- 거절 콜백이 없다. 거절하면 취소나 10분 시한까지 기다린다.
- 요청 권한은 첫 화면이 쓰는 읽기만: `read:account`(`i`, 타임라인의 kind). 리액션 쓰기(`write:reactions`)는 그 기능을 넣을 때 추가한다.
- MiAuth 페이지는 권한을 빼는 선택지가 없으므로 "요청한 권한 = 토큰 권한"으로 저장한다(`/api/i`는 알려 주지 않음).

## 4. 저장과 해지

- `saved::MISSKEY_MIAUTH = "misskey-miauth"`. 비밀값은 `{base, token, permissions}` JSON, OS 자격 증명 저장소에만.
- 재시작하면 저장된 토큰으로 `/api/meta` + `/api/i`를 다시 읽어 복원. 401/403이면 "Sign-in required" → 브라우저로 다시 승인.
- 다시 승인한 계정이 저장된 것과 다르면 거절하고 새 토큰은 해지한다. 같으면 새 토큰으로 바꾸고 이전 토큰을 해지한다.
- 로그아웃·삭제 시 `i/revoke-token {token}`(토큰 스스로 해지 가능; 핸들러 안에서 인증 확인)을 백그라운드로 보낸다. 오프라인이면 실패해도 로컬 비밀값은 지운다.

## 5. 연결 화면

- Overview: 서버(이름·주소·버전·MiAuth), 이 로그인(핸들·플래그와 역할·요청한 권한).
- Account: `isAdmin`/`isModerator` 플래그, 할당된 `roles`, 합쳐진 `policies`를 **따로** 보여 준다.
  관찰(2026.12.1, 역할 없는 계정): admin과 alice의 `policies`가 같았다(39개 키). 플래그와 정책은 다른 사실이다.
  역할 차이 비교는 리액션 단계(역할 제한 커스텀 이모지)에서 한다.
- Routes: 서버의 `POST /api/endpoints`(2026.12.1: 437개). 세 상태를 섞지 않는다:
  - **서버에 있음** = 목록에 있음.
  - **이 앱에서 씀** = `core::misskey::USED_ENDPOINTS`.
  - **이 토큰으로 응답을 봄** = 이 앱이 실제로 본 것만: `i`(로그인 때 토큰으로), `meta`·`endpoints`(토큰 없이). 나머지는 "Unconfirmed".
    목록에 있거나 관리자 플래그가 있다고 "호출 가능"으로 표시하지 않는다. 알아내려고 쓰기 API를 부르지 않는다.
  - 엔드포인트별 권한 종류(`kind`)는 `/api.json`(OpenAPI 3.1) 설명문에 있다. 필요해지면 그때 붙인다(미구현).
- JSON: `/api/meta`와 `/api/i`를 지금 다시 가져와 보여 준다.
