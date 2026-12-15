# BRIEF: Session URL을 `/users/session`으로 (Codex용)

2026-12-15. 결정 소유자(Codex 안 채택), 작성 Opus. 권한 슬라이스 1(`BRIEF-ACCOUNT-ENTITLEMENTS-SLICE1.md`)보다
**먼저** 들어간다 — 감사 스크립트를 두 번 고치지 않기 위해.

## 0. 결정

- **프로토콜 경로와 CMS 경로를 겹친다**(AP의 "같은 경로, `?context=`로 CMS"와 같은 원칙).
  JMAP Session은 "현재 자격 증명으로 무엇을 쓸 수 있는가"의 문서이므로 사람 리소스가 아니라 `session` 명사를 쓴다.

```txt
/.well-known/jmap                                   → 302 /axismundi/jmap/v1/users/session
GET /axismundi/jmap/v1/users/session                = RFC 8620 Session (현재 인증 주체, 표준 JSON 그대로)
GET /axismundi/jmap/v1/users/session?context=edit   = 같은 Session의 관리용 표현         ← 권한 슬라이스 2
GET /axismundi/jmap/v1/users/{id}/session?context=edit = 관리자의 다른 User preview        ← 권한 슬라이스 2
                                                      (그 User로 인증·세션 발급 경로 아님)
```

- 접근 부여(G) 편집은 `accounts/{accountId}`에만 둔다(슬라이스 2). Session 경로는 기본 Account 선택 외엔 쓰지 않는다.
- **이번에는 Session URL만 옮긴다.** apiUrl·upload·download·eventsource는 그대로.
- `HTTP-SESSION.md`의 "관리·설정은 이 namespace 밖"과 2026-12-11 "`users/me/session` 제거" 기록은 이 결정으로
  바뀐다 — 문서에 번복 사유(프로토콜·CMS 경로 겹침)와 날짜를 남길 것.

## 1. 범위

1. `SESSION_ROUTE`를 `/users/session`으로. `/.well-known/jmap` 302 대상도 같이(같은 상수를 쓰므로 자동).
2. `context` 파라미터: 이번엔 `view`(기본)만 받고, `edit`는 **`rest_forbidden_context`류 401/403**으로 막아 둔다
   (구현은 슬라이스 2). `view`와 파라미터 없음의 응답 바이트가 같을 것 — 표준 Session에 필드를 섞지 않는다.
3. `/users/{id}/session` 라우트는 이번에 등록하지 않는다(슬라이스 2).
4. 옛 `/session`: §3대로 308 리다이렉트로 남긴다.
5. 감사: `audit-session-http`(새 경로 200·옛 경로 기대값·well-known Location), `audit-blobs`·`audit-event-source`의
   Session URL, 그 밖에 경로를 하드코딩한 감사 전부(`rg "SESSION_ROUTE|jmap/v1/session"`).
6. 문서: `HTTP-SESSION.md` 표, readme.txt(경로가 있으면), `products/axismundi-client/README.md`의 CLI 예시
   (`--session-url …/jmap/v1/session` 다섯 줄). 클라이언트 코드는 `/.well-known/jmap`만 따라가므로 변경 없음 — 확인만.
7. FileNode 플러그인과 그 감사에 Session 경로 하드코딩이 없는지 확인.

## 2. 지켜야 할 것

- 0.1.1 심사 ZIP(`eff6358`)은 건드리지 않는다. 이 작업은 0.1.2-dev.
- 새 `phpcs:ignore` 금지, Plugin Check ERROR 7 유지.
- Session 응답의 `Cache-Control: private, no-store`·`Vary`가 새 경로에도 붙는지(namespace 전체 필터라 자동 — 감사로 확인).

## 3. 옛 `/session` — 정리됨(소유자 2026-12-15)

- **wp.org 심사에서 수정 요청이 와 재제출하면, 그 재제출에 이 변경을 넣는다.** 공개 버전부터 새 Session URL이 되게.
  (재제출 기준은 `eff6358` + 이 변경 + 심사 수정. 권한 슬라이스는 섞지 않는다.)
- **그래도 옛 `/session`은 리다이렉트로 남긴다**: GET/HEAD → **308** `/users/session`(쿼리 보존).
  다른 메서드는 지금과 같이 라우트 없음으로 둔다. 감사가 Location·상태 코드를 단정한다.
- `/.well-known/jmap`은 `/users/session`으로 직접 302(옛 경로를 거치지 않는다).
- `HTTP-SESSION.md`의 "호환 alias 남기지 않음"(2026-12-11)은 이 항목으로 바뀐다고 적을 것.

## 4. 보고

감사 결과(새·옛 경로, well-known), Plugin Check ERROR 수, 바뀐 파일 목록. 로컬 커밋만.
