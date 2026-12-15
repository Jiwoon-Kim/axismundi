# BRIEF: EventSource 기본 비활성(204) · 슬롯 초과는 200+retry (Codex용)

2026-12-15. 결정 소유자, 작성 Opus. 선행: `b5039c3`(사용자당 1·사이트 4 슬롯). **JMAP 제출 전 작업.**

## 0. 결정과 근거 (다시 묻지 말 것)

- **푸시 지원은 서버 MUST가 아니다.** RFC 8620 §7·§7.2·§7.3 어디에도 서버가 EventSource나 PushSubscription을 지원해야
  한다는 규범 문장이 없다. 규범은 지원할 때의 동작(types·closeafter·ping)뿐이다. StateChange 정보는 `*/changes`와 Session
  `state` 폴링으로 이미 얻는다. 우리 클라이언트도 폴링이 기본이다(메모리 `axismundi-client-sync-polling`).
- **`eventSourceUrl`은 Session에서 빼지도, null로 두지도 않는다.** §2에서 타입이 `String`(`String|null` 아님)이고 optional
  표시가 없으며, URL에 `types`·`closeafter`·`ping` 변수가 MUST다. 생략·null이면 엄격 파싱 클라이언트가 Session 전체를
  못 읽는다.
- **비활성은 그 URL이 `204 No Content`로 답하는 것.** HTML §9.2.1: 204는 EventSource에 재연결하지 말라는 신호다.
  지금의 `501`도 연결을 끊지만, 의도가 표준에 적힌 신호는 204뿐이다.
- **기본값 = 비활성.** PHP 호스팅에서 열린 스트림은 연결마다 워커 하나를 붙잡는다. 관리자가 켤 때만 동작한다.
- **슬롯 초과 응답은 `503 + Retry-After`가 아니라 `200 text/event-stream` + `retry:` + 즉시 종료.** HTML §9.2.2는
  200이 아닌 응답을 모두 "연결 실패"로 처리하고 다시 연결하지 않는다(§9.2.3). `Retry-After`는 SSE 표준에 없어서
  무시된다. 지금은 슬롯이 잠깐 찬 순간 접속한 브라우저 클라이언트의 푸시가 영구히 끊긴다. 정상 종료한 200 스트림은
  `retry:` 시간 뒤에 재연결된다(§9.2.2 step 14).
- PushSubscription은 등록하지 않는다(호출하면 `unknownMethod`). 이번 범위 밖.

## 1. 구현

- **켜고 끄기:** 옵션 하나(예: `ax_jmap_event_source_enabled`, 기본 false)와 필터. UI가 필요하면 Settings 쪽 기존 JMAP 화면에 체크박스
  하나(문구: 켜면 열린 스트림 하나가 PHP 워커 하나를 쓴다는 설명). 화면 위치는 기존 관례대로, 새 메뉴는 만들지 않는다.
- **비활성:** 인증 통과 뒤 `204`, 본문 없음. 익명은 지금처럼 401(권한 판정 먼저). 파라미터 검증(400)과 204 중 무엇을 먼저 할지는
  RFC·HTML 근거로 정하고 보고.
- **활성 + 슬롯 없음:** `200`, `Content-Type: text/event-stream`, 본문 `retry: <ms>\n\n` 한 줄(예: 5000~15000 사이에서 약간의
  무작위 지터)만 보내고 종료. 이벤트 id·state는 보내지 않는다. 로그는 남기되 소음이 되지 않게.
- **스트림 중 예외(`event-source.php:148`의 503):** 헤더를 아직 안 보냈으면 같은 200+`retry:` 방식으로 바꿀지 검토. 이미 스트림이
  열린 뒤면 그냥 종료(정상 재연결)로 충분한지 판단해 보고.
- Session은 비활성이어도 `eventSourceUrl`을 지금과 같은 템플릿으로 계속 광고.

## 2. readme

`readme.txt`의 EventSource 서술(48행 "Push over EventSource", 64행, 129행 FAQ, 190행 changelog)을 맞춘다:
- 기본 꺼짐, 관리자가 켤 수 있음, 켜면 짧은 연결로 동작하며 연결마다 PHP 워커를 쓴다는 점.
- 클라이언트는 `*/changes` 폴링으로 같은 동기화를 할 수 있다는 점.
- 영어, 기존 문체 유지.

## 3. 감사·보고

- 감사: 기본 상태에서 인증 요청 204·익명 401·Session에 `eventSourceUrl` 존재, 켠 상태에서 기존 6개 항목 유지, 슬롯 초과 시
  200 + `text/event-stream` + `retry:` 한 줄 + 이벤트 없음, 같은 사용자 두 번째 스트림도 같은 응답.
- 컨테이너 안 HTTP 감사는 `AX_JMAP_HTTP_ORIGIN=http://wordpress`로 돌린다(`localhost:8884`는 컨테이너 안에서 안 닿음).
- S3 감사는 돌리지 말 것. 로컬 커밋만.
