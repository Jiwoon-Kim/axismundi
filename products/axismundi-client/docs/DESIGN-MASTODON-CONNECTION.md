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
  브라우저 페이지는 토큰 교환 전이므로 "Approval received"까지만 말한다.
- 취소·새 로그인으로 대체된 시도는 **연결을 받아들이는 잠금 안에서** 거부한다(토큰 교환 중 취소 포함).
  거부된 시도의 토큰은 서버에서 철회한다.

## 3. scope — 승인 시점에 정하고, 늘릴 때는 재승인

- 앱 등록은 `read admin:read`, 새 연결은 `read`만 요청. 관리 권한은 나중에 Connections → Access의
  "관리 권한 추가"로 **재승인 후 토큰 교환**(같은 계정인지 확인). (미구현)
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

## 5. 버전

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

## 6. 남은 결정

- 서버 종류(Mastodon/Pixelfed/…)를 NodeInfo로 읽을지, 라우트 레이아웃 프리셋처럼 사용자가 정하게 할지.
  소유자(2026-12-29): Pixelfed는 Mastodon이 쓰지 않는 확장이 있어서, 나중에 **연결 단계에서 선택하거나
  옵트인**하는 장치가 필요할 것. Pixelfed·호환 서버의 라우팅은 **이번 범위에서 보류**(전부 Mastodon 화면에
  넣기로 정한 것이 아니다).
- 검색: `GET /api/v2/search`의 `resolve=true`는 **서버가** WebFinger·원격 조회를 한다(우리 AP 라우트는
  클라이언트가 직접). `/mastodon`은 WebFinger를 직접 부르지 않는다.
