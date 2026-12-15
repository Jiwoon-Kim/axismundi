# Session HTTP 노출

## 표면과 인증

`/.well-known/jmap`의 GET/HEAD는 아래 Session으로 302한다.
POST는 405이고 본문·자격증명을 다른 경로로 재전송하도록 유도하지 않는다.

| 경로 | 메서드 | 동작 |
| --- | --- | --- |
| /wp-json/axismundi/jmap/v1/users/session | GET, HEAD | 현재 인증 주체의 JMAP Session. 기본과 `context=view`는 같은 표준 JSON |
| /wp-json/axismundi/jmap/v1/session | GET, HEAD | 새 Session URL로 308, 쿼리 유지 |
| /wp-json/axismundi/jmap/v1 | POST | apiUrl. 단일 JMAP 메서드 배치.  GET 은 코어 네임스페이스 인덱스 |
| /wp-json/axismundi/jmap/v1/upload/{accountId} | POST | uploadUrl |
| /wp-json/axismundi/jmap/v1/download/{accountId}/{blobId}?name={name}&type={type} | GET | downloadUrl (파일 확장자가 경로 끝에 오지 않음) |
| /wp-json/axismundi/jmap/v1/download/{accountId}/{blobId}/{name} | GET | 기존 다운로드 URL 호환 |
| /wp-json/axismundi/jmap/v1/eventsource | GET | eventSourceUrl. 기본 비활성이면 인증 후 204 |

JMAP 전송 URL 은 전부 `axismundi/jmap/v1` 한 namespace 아래에 둔다. Stalwart 가
`/jmap/`(apiUrl) 옆에 `/jmap/session`·upload·download·eventsource 를 두는 모양과 같다.
namespace 루트에 POST 배치를 얹는 것은 코어 `POST /wp-json/batch/v1` 과 같은 형태다.
2026-12-15 결정: Session의 프로토콜 표현과 향후 CMS 표현을 같은 리소스에 둔다.
Session은 사용자 프로필이 아니라 현재 자격 증명으로 접근 가능한 기능의 투영이므로
`/users/session`을 사용한다. 지금은 `context=edit`를 403으로 예약하고,
다른 사용자에 대한 Session 미리보기와 관리 REST는 후속 작업이다.

2026-12-11 에 `axismundi/v1/users/me/session`(AP Session 옆에 두었던 것)과
`axismundi/jmap/session`·`axismundi/jmap`(버전 없는 namespace)을 지웠다. 호환 alias 를
남기지 않는다 — 클라이언트는 `/.well-known/jmap` 을 따라오므로 새 경로로 바로 간다.
감사(`audit-session-http`·`audit-http-transport`)가 옛 경로의 404 를 단정한다.

이보다 최근의 버전 붙은 `/axismundi/jmap/v1/session`은 예외다. 0.1.1을 대상으로
저장된 URL도 계속 사용할 수 있도록 GET/HEAD에 한해 새 경로로 308한다.
`/.well-known/jmap`은 이전 URL을 거치지 않고 새 경로로 직접 302한다.

브라우저는 WP 쿠키 + 정화한 X-WP-Nonce를 사용한다.
일반 다운로드 링크는 Core 표준 `_wpnonce` 쿼리도 검증한다. 쿼리 nonce만으로
인증을 대신하지 않으며 로그인 쿠키가 없거나 nonce가 틀리면 거부한다.
외부 클라이언트는 WordPress가 실제 인증한 Application Password를 사용하며 nonce는
요구하지 않는다. Authorization 헤더가 있다는 이유만으로 허용하지 않는다.
Bearer는 구현하지 않았다. Account 접근·capability·쓰기 권한은 기존 authorize가
요청마다 재검사한다. 로그인이나 앱 비밀번호가 모든 Account 권한을 주지는 않는다.

Session과 API는 같은 SessionProjector 및 transport 계약을 사용한다.
API sessionState가 Session GET의 state와 일치한다.
성공·permission 오류·프로토콜 오류에 private, no-store와
Vary: Authorization, Cookie를 설정한다.

## 부분 구현의 한계

RFC 8620의 Session URL 필드를 모두 낸다. upload/download는
[blob 저장소](BLOB-STORE.md)에 연결한다. EventSource는 기본 비활성이며 활성화 시
짧고 제한된 스트림을 제공한다. Core Blob/copy는 Account 간 업로드 바인딩을 만든다.
RFC 9404의 Blob/upload·get·lookup과 blobext-04의 Blob/set·get·lookup을 제공한다.
Blob/get의 범위 읽기는 인증 다운로드 URL에서 HTTP Range를 지원한다는 뜻이 아니다.
HTTP 업로드 상한은 Core maxSizeUpload(기본 10 MiB와 WP 상한 중 작은 값),
maxConcurrentUpload는 사용자당 1이다.

계약 근거: [RFC 8620 Session](https://www.rfc-editor.org/rfc/rfc8620.html#section-2),
[Discovery](https://www.rfc-editor.org/rfc/rfc8620.html#section-2.2).
과거 BRIEF-TRANSPORT-SCOPE.md의 업로드·공개 attachment 설계는 이번 구현 지시가 아니다.
비공개 blob, 불변성, Account·업로더·참조 객체별 접근과 수명은 BLOB-STORE.md에 분리했다.
Todo의 `urn:com.example:jmap:todo`는 교체하지 않고 그대로 출시한다(소유자 결정 2026-12-12, TODO-POC.md).

HTTPS 검증은 유지한다. 개발용 wp-env를 위해 WP 환경이 local/development이고
호스트가 localhost·127.0.0.1·::1인 경우만 HTTP를 허용하는 NON-STANDARD 예외를
명시했다. production HTTP나 임의 개발 호스트는 이 예외에 들지 않는다.

## 검증

별도 WordPress 7.1.4 + local 환경, 자동 cron 비활성 상태에서 확인했다.

- audit-session-http.php: 실제 HTTP 35개. discovery, 쿠키 nonce 누락·오류,
  Session, Core/echo, 구 POST 무리다이렉트, state 일치, malformed JSON,
  잘못된 blob 경로 거부, EventSource 501, 실제 앱 비밀번호 생성·호출·폐기 후 거부.
- audit-http-transport.php: 18개.
- audit-session.php: 50개. Account 부여·회수·read-only 및 재검사 포함.
- audit-runtime.php: 34개.

신규 기능을 스테이징에 배포하거나 배포 ZIP·공개 버전을 바꾸지 않았다.
