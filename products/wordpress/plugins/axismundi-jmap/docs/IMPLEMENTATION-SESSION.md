# Session Account Projection

2026-10-28 후속: [코어 런타임](IMPLEMENTATION-CORE-RUNTIME.md)에서 관리자 정책
저장소와 공유 서비스를 연결했다. 실제 권한은 등록된 provider, 활성 Account 정책,
현재 principal 및 provider 권한의 교집합이다. WordPress 전환 UI는 Actors로 이전했다.
아래 초기 API 기록과 달리 production 엔진은 `authorize(accountId,user,capability,writes)`를
메서드마다 호출하며 전체 Account의 `isReadOnly`만으로 개별 기능 쓰기를 허용하지 않는다.

작성일: 2026-10-22. 상태: in-process 구현, HTTP 공개 없음.

## 공식 명세와 제품 정책

근거는 [RFC 8620 §1.6.2](https://www.rfc-editor.org/rfc/rfc8620.html#section-1.6.2),
[§2](https://www.rfc-editor.org/rfc/rfc8620.html#section-2),
[§3.4](https://www.rfc-editor.org/rfc/rfc8620.html#section-3.4)다.

| 항목 | 명세 계약 / 이번 제품 정책 |
|---|---|
| Account | User가 접근 가능한 데이터 경계. 로컬 Actor와 1:1인 것은 Axismundi 정책 |
| accountId | Actor의 불변 UUID에서 파생한 불투명 ID. 클라이언트는 형식을 파싱하지 않고 Session에서 받은 값을 그대로 사용 |
| name | Actor의 검증된 primary acct 주소(`alice@example.com`, `acct:` 없음), 없으면 Actor 표시 이름. 인증 username과 독립. 라벨일 뿐 식별자 아님 (2026-11-21 변경, 아래) |
| actorUri | **제거됨**(2026-11-21). `NON-STANDARD` 확장이었다. 소유자 결정: ActivityPub 과 JMAP 은 인증을 공유하는 별개 세션이고, 클라이언트는 JMAP Account 를 ActivityPub Actor 와 잇지 않는다. Account 에는 Actor 링크가 없다(아래) |
| isPersonal | 현재 User에게 개인 귀속된 Account인지. 운영 owner 역할만으로 true가 되지 않음 |
| isReadOnly | 전체 Account가 읽기 전용인지. 이번 투영에서는 허용된 provider 중 하나라도 writable이면 false |
| accountCapabilities | 등록된 Account-bound 메서드와 provider가 현재 User/Actor에 허용한 기능만 포함 |
| primaryAccounts | 접근 가능한 capability별 저장 기본값을 사용하고, 없으면 접근 가능한 개인 Account로 폴백 |
| state | Session의 다른 필드 변경을 감지하는 값. 현재 선택한 Actor 자체는 표준 Session 필드가 아님 |

Account 스키마 v2는 저장된 Todo·FileNode Account 키와 primary 선택을 한 번 이전한다.
정책·위임·Blob 권한·Principal 연결의 내부 Actor 키는 그대로 둔다. 예전 숫자 ID는 API 별칭으로 제공하지 않는다.
이미 Actor가 삭제된 FileNode 행은 삭제하거나 다른 Actor에 귀속하지 않고 접근 불가 키로 보존한다.

### 2026-11-21 — `name`을 표시 이름에서 핸들로

원래 결정은 "name = 표시 이름, 핸들과 독립"이었다. 소유자 결정으로 바꿨다.

- 근거: RFC 8620 §2의 Account.name 예시가 소유자의 이메일 주소다. 전체 핸들은 그 모양이고,
  범용 클라이언트도 계정 선택기에서 표시 이름이 같은 두 Actor를 구분한다.
- 값: `axismundi_actors_primary_acct_address()` — Actors 주소 원장의 primary acct. WebFinger가
  공개 프로필에 대해 기록하는 바로 그 주소다. `preferredUsername`만 쓰지 않는다(서버 간 충돌).
  기록된 주소가 없으면(핸들 없음·비공개라 기록된 적 없음) 표시 이름으로 떨어진다.
- 헬퍼 `Axismundi\Jmap\account_label()` 하나를 Account.name과 Todo PoC Principal.name이 같이 쓴다.
- 유일성: 로컬 핸들은 타입을 가리지 않고 하나다 — `axismundi_actors_register_handle_locked()`가
  `local_handle_key`를 Actor 타입 조건 없이 검사한다. acct 주소 원장이 kind별로 잡힌 건 **원격**
  (Lemmy처럼 Person과 Community가 같은 이름을 쓰는 서버) 때문이고, JMAP Account는 로컬 Actor만이라
  한 서버 Session 안의 핸들 라벨은 겹치지 않는다. 핸들 없는 Account의 표시 이름은 겹칠 수 있다.
- 지킬 것: **그래도 라벨이지 키가 아니다.** 클라이언트 키는 (인증 프로필, 서비스, accountId),
  클라이언트는 이 라벨로 ActivityPub Actor 와 짝짓지 않는다(위 actorUri 행). Mail `Identity.email`과 같다고 가정하지 않는다.
- 감사: `tests/audit-session.php` — 핸들 등록 시 `handle@authority`, 핸들 없는 Account는 표시 이름 유지,
  라벨 변경이 Session state를 바꿈, 표시 이름 변경이 핸들 라벨을 대체하지 않음. 헬퍼를 표시 이름으로
  되돌리는 변이에서 실패함을 확인했다.

### 2026-11-21 — `actorUri` 제거

Account 투영에서 `NON-STANDARD` `actorUri`를 뗐다. ActivityPub 세션과 JMAP 세션은 인증만
공유하고 선택·식별은 따로다. 이 필드가 있으면 클라이언트가 Account↔Actor 를 짝짓게 되고, 그것이
소유자가 막은 바로 그 결합이다. 대체 필드는 두지 않는다 — 짝지을 다른 길(`name`, 이메일)도 없다.

- 순서: GUI 짝짓기(`app.component.ts`) → 코어 `lib.rs`·Tauri `connection.rs` 역직렬화 → 이 서버.
  역순이면 연결 확인 화면이 경고 없이 짝을 잃는다.
- `tests/audit-session.php`: Account 키가 RFC 8620 네 개(`name`·`isPersonal`·`isReadOnly`·
  `accountCapabilities`)뿐이고 Accounts JSON 에 Actor URI 문자열이 없음을 확인한다.
- `tests/audit-todo-poc.php`: 원래 단언이 증명하던 것은 "Todo 공유로 생긴 Account 가 B 에게
  보여도 B 의 C2S 세션에는 그 Actor 가 나오지 않는다"(리소스 공유가 AP 제출권을 만들지 않음)였다.
  `actorUri` 비교는 그 증명에 필요 없었다. Session 에 Account 가 있음 + AP 세션에 Actor 없음으로 바꿨다.
- 남은 연결: `axismundi_jmap_account_projection` 필터로 다른 플러그인이 필드를 다시 붙일 수는
  있다. 막지 않는다 — 다만 이 플러그인의 클라이언트는 그런 필드를 읽지 않는다.

명시적 기본값이 없거나 접근·capability 검사를 통과하지 못하면 primary 항목을 생략한다.
목록 첫 Account나 현재 선택한 Actor를 대신 사용하지 않는다. Core는 Account capability나
primary로 넣지 않는다. 동명 capability를 지원하는 개인 Account가 여러 개여도 임의 선택하지 않는다.

## 구현 API

`modules/rfc8620/session.php`:

- `AccountCapability(properties, writable)`: provider의 현재 Account grant 값.
- `SessionProjector(registry)`: Core 등록 확인 후 레지스트리를 freeze.
- `accounts(user_id)`: `accounts`, `primaryAccounts` 두 객체를 반환. 완전한 Session이 아닌 부분 투영.
- `account(account_id, user_id)`: 단건 접근·provider 권한을 매번 재검사. 요청 엔진 resolver로 사용 가능.
- `build(user_id, transport, core)`: 명시적 전송 계약을 받은 경우에만 전체 필드와 state 조립.

현재 인증 WP User 본인의 정보만 투영한다. 관리자에게 타인의 Session을 조회할 권한을
자동 부여하지 않는다. Actors 서비스가 없거나 관계 마이그레이션이 미완료면 예외로 차단한다.
Actors만 목록과 접근 관계를 소유하며 JMAP에 별도 ACL이나 Account 테이블은 없다.
읽기 과정에서 User preference를 저장하거나 보정하지 않는다.

## Provider 등록

기존 메서드 레지스트리에 `register_account_provider(capability, server_properties,
provider, purpose)`를 추가했다. capability와 그 Account-bound 메서드를 먼저 등록해야 한다.
중복·freeze 이후 등록·Core 등록은 거부한다. 반환한 metadata는 복사해서 외부 변경을 격리한다.

provider는 `(actor, user_id) -> AccountCapability|null` 계약이다. 다음 세 조건을 직접 확인해야 한다.

1. Actors의 해당 기능 할당·활성화 정책.
2. 실제 백엔드와 프로토콜 구현 가용성.
3. 현재 User가 이 Account에서 사용할 수 있는 기능과 제한.

`null`은 비노출이다. 잘못된 반환 타입이나 provider 예외는 전체 조립 실패로 처리한다.
플러그인 설치 여부·owner 역할·핸들 등록만으로 capability를 만들지 않는다.
**현재 실제 데이터 provider는 등록하지 않았다.** Actors 기능 할당 저장과 Contacts provider는
후속 슬라이스이며, 테스트의 `https://example.test/jmap/test`는 합성 fixture일 뿐이다.
따라서 기본 레지스트리에서는 Account capability가 `{}`, isReadOnly가 true다.

`isReadOnly`는 전체 Account 수준 요약이다. 한 capability의 쓰기가 가능하다고 다른
capability의 쓰기도 허용된 것은 아니다. 각 실제 메서드/백엔드는 기능별·레코드별 권한을
다시 검사해야 한다. Session snapshot은 인가 증명이 아니며 `account()`도 이를 대체하지 않는다.

## 전송 계약과 state

필수 URL은 기본값을 발명하지 않는다. `apiUrl`, `downloadUrl`, `uploadUrl`,
`eventSourceUrl`과 Core 제한값 전체를 호출자가 제공해야 한다. HTTPS, 자격증명·fragment 금지,
필수 template 변수를 검사한다. 이번 구현은 각 변수를 `{name}`으로 개별 표기하는 제한된
level-1 template만 허용한다. 범용 URI Template 엔진은 아니다.

Core 필드는 본문의 `maxConcurrentRequests`를 따른다. RFC 예시의 단수 표기는 사용하지 않는다.
정수는 JMAP UnsignedInt 범위를 검사한다. 이 검사는 선언의 형식만 검증하며 endpoint의
실제 존재나 동시 요청 제한 구현을 보증하지 않는다. 실제 HTTP 계층은 동일한 설정으로
Engine의 `max_size`, `max_calls`를 구성하고 나머지 제한을 실제로 강제해야 한다.

URL·제한값·User·Account·권한·기본값·표시 이름을 포함한 반환 객체를 정규화해 SHA-256
state를 만든다. 객체 key 순서 차이는 무시하고 배열 순서는 보존한다. DB state 테이블은 없다.
HTTP 통합 시 최신 조립 결과의 state를 Engine `execute()`의 `session_state`에 전달해야 한다.
Account의 데이터 변경 토큰(`/changes`)과 Session state는 별개다.

아직 발견 URL, Cookie/Nonce/App Password 인증 경계, 캐시 헤더, API·업로드·다운로드·SSE
라우트를 구현하거나 광고하지 않았다. 공개 시 인증을 모든 경로에 적용하고 Session의
HTTP 캐시를 막아야 한다. 테스트 URL과 제한값은 공개 지원 선언이 아니다.

## 검증과 다음 슬라이스

```sh
php products/wordpress/plugins/axismundi-jmap/tests/engine.php
wp eval-file wp-content/plugins/axismundi-jmap/tests/audit-session.php
wp eval-file wp-content/plugins/axismundi-jmap/tests/audit-accounts.php
```

WP audit는 개발 사이트 전용이다. 임시 User·Actor를 만들고 fixture만 정리한다.
Session 테스트는 다중 개인 Account, User 격리, 합성 provider의 읽기/쓰기, 권한 회수,
기능 비활성, 기본값 필터링, state, JSON 객체 형태, URL·제한 검사를 포함한다.
이 테스트들은 CI에 연결하지 않았으며 전체 RFC 준수나 실제 HTTP 동작을 증명하지 않는다.
이번 실행 결과: Session 45개, 기존 Account 23개, 요청 엔진 64개로 총 132개 통과.

다음은 Actors의 기능 할당 계약을 확정하고 RFC 9610 provider 및 AddressBook/ContactCard
읽기 메서드를 연결하는 작업이다. Contacts 저장 형식·기존 편집 권한·변경 추적을 함께
검토해야 하며, 이번 코드만으로 Contacts capability를 활성화하면 안 된다.
