# BRIEF: 핸들은 슬러그, WebFinger는 조회 (Codex용)

2026-12-14. 작성 Opus(설계·검토), 구현 Codex. 소유자 결정을 코드에 맞추는 정리 작업이다.

## 0. 소유자 결정 (다시 묻지 말 것)

1. **정체성은 Actor `id` 하나.** preferredUsername(핸들)은 **선택**이다. 핸들이 없는 로컬 Actor는 정상이다.
   조회는 id·proxyUrl로 한다. WebFinger는 ActivityPub이 아니다.
2. **핸들 = pretty permalink의 슬러그.** `post_name`처럼 Actor에 저장하고 언제든 바꿀 수 있다. 예전 핸들 예약·redirect·
   retire 같은 의미를 얹지 않는다. 삭제 후 재사용 허용(기존 결정 A).
   **unique는 preferredUsername의 성질이 아니다.** AP §4.1은 "no uniqueness guarantees"다. 중복 확인이 필요한 이유는
   이 값을 WebFinger `acct:` 사용자 부분으로 쓰기로 했기 때문뿐이다. 따라서 **unique 제약의 소유자는 WebFinger(acct
   네임스페이스)이고 Actor가 아니다.** 지금 actors 테이블의 `local_handle_key` UNIQUE는 이 제약이 Actor 쪽에 잘못 놓인
   것이다(3절에서 옮길 자리를 조사).
   **같은 preferredUsername의 두 Actor 중 누가 `acct:`로 조회되나?** 답(소유자): acct는 **우리 WebFinger 도메인의 자산**이고
   먼저 확보한 Actor의 것이다. 웹 UI는 Actor 생성·핸들 저장 시 "중복 확인" 버튼이 **WebFinger 조회를 먼저** 한다(이미 조회되면
   그 핸들은 못 씀). 네임스페이스는 Actor 타입과 무관하게 하나(Person·Group 공통). Lemmy가 같은 이름의 Person·Group을
   어떻게 다루는지(그쪽은 Group 우선으로 보임)는 우리 일이 아니다. 즉 preferredUsername 중복 허용(Actor 성질)과 로컬
   `acct:` 고유(도메인 자산 관리)는 **별개 규칙**이다.
3. **WebFinger는 조회다.** 요청 시점의 현재 핸들 → Actor를 찾아 JRD를 돌려줄 뿐, "할당" 사건이 아니다.
   핸들이 없으면 WebFinger로 찾아지지 않을 뿐이다.
4. **tombstone Actor에는 preferredUsername을 저장할 이유가 없다.**
5. **Actor는 비공개로 둘 수 없는 방향**(BRIEF-ACCOUNT-INBOX "SV 어휘 축소: internal 제거, 생성 즉시 public"과 같은 결정).
   이 브리프는 그 구현을 요구하지 않는다. 다만 아래 수정이 "공개" 여부를 핸들·acct 기록의 조건으로 새로 쓰지 않게 한다.
6. JMAP `Account.name` = verified primary acct, 없으면 표시 이름(`axismundi-jmap` `account_label()`) — **그대로 둔다.**
   accountId 폴백으로 바꾸지 말 것.

## 1. 실측한 문제 (wp-env, 2026-12-14)

| # | 현상 | 위치 |
|---|---|---|
| A | a2(tester)에 `address='@localhost:8884'`, acct, **primary·verified** 행이 있다. 13:09:21 생성, 핸들 `tester` 등록은 13:09:40 | `includes/webfinger.php` `axismundi_actors_sync_local_acct_address()`가 빈 핸들 검사 없이 `$handle . '@' . authority`를 기록. `axismundi_actors_record_verified_acct_address()`(`repository.php:2513`)도 user 부분을 검사하지 않음 |
| B | 핸들을 바꾸면 새 `local_handle`·acct 행이 primary로 추가되지만 예전 행이 primary로 남는지 미확인. 남는다면 `axismundi_actors_primary_acct_address()`(첫 primary 반환)가 예전 핸들을 돌려주고, 예전 핸들이 계속 "사용 중"으로 잡힌다 | `repository.php:2654`(새 핸들 기록), `:2410`(사용 중 판정), `:2492` |
| C | tombstone 처리가 `local_handle_key`와 주소 행(acct·local_handle·former_handle)은 지우지만 **actors 테이블 `preferred_username` 컬럼은 남긴다** | `includes/deletion.php:6`, 마이그레이션 `:21` |
| D | 핸들 예약 잔재: `axismundi_actors_reserve_former_handle()`(`repository.php:2465`, 호출부는 테스트뿐), 주소 상태 `reserved`·`redirect`, 타입 `former_handle`. 사용 중 판정(`:2410`)은 아직 `primary','reserved','redirect'`를 센다 | 슬러그 모델(0-2)과 충돌 |

## 2. 할 일

1. **A 수정.** 핸들이 비면 acct를 기록하지 않는다. `record_verified_acct_address()`는 `user@host[:port]` 형식이 아니면
   거절한다(`primary_acct_address()`의 정규식과 같은 기준을 한 곳에 두고 둘이 같이 쓰게). 기존 빈 사용자부 행을 지우는
   재실행 안전 마이그레이션.
2. **B 확인 후 수정.** 핸들 변경 시 그 Actor의 예전 `local_handle`·로컬 acct 행을 지운다(retire 아님 — 슬러그이므로 기록을
   남길 이유가 없다). 변경 직후 `primary_acct_address()`와 JMAP Session `Account.name`이 새 핸들을 보이는지, 예전 핸들을
   다른 Actor가 바로 쓸 수 있는지 감사로 확인.
3. **C 수정.** tombstone이 될 때 `preferred_username`을 NULL로. 이미 tombstone인 로컬 Actor는 마이그레이션으로 비운다.
   tombstone JSON-LD에 preferredUsername이 나가지 않는지도 확인(나가면 제거).
4. **D 정리.** 예약 함수·`reserved`/`redirect` 상태·`former_handle` 타입의 **쓰기 경로를 걷어 낸다.** 사용 중 판정은
   `primary`만 센다. 기존 그런 행이 있으면 마이그레이션으로 지운다. 지우기 전 bare-token 전역 grep으로 호출부를 확인하고,
   테스트 픽스처(`tests/audit-user-deletion.php:96` 등)는 새 모델에 맞게 고친다. DATA-MODEL §7의 rename redirect 조항은
   "대체됨(2026-12-14, 슬러그 모델)"으로 표시한다(삭제 말고 표시).

## 3. 조사만: WebFinger 원장을 Actor와 분리할지 (구현하지 말 것)

소유자 의견: WebFinger는 Actor와 분리해 **자기 원장**을 두는 편이 나을 수 있다 — acct만 담는 역할이 아니기 때문.
그리고 0-2대로 **핸들 unique 제약은 이 원장의 것**이다. Actor의 preferredUsername 컬럼은 unique 없는 슬러그로 두고,
acct 네임스페이스(로컬 `user@authority`)의 동시 unique를 WebFinger 원장이 갖는 구조가 목표 후보다.
지금 `ax_actors_addresses`(가칭) 한 테이블이 다음을 섞어 담는다:

- 로컬 핸들 unique 레지스트리(`local_handle`, `local_handle_key`)
- 로컬 acct(WebFinger 응답의 subject, 요청 시 기록·복구)
- 원격 Actor의 검증된 acct 캐시(`remote-discovery.php:388`)
- 예약 잔재(D)

조사해서 `docs/`에 짧게 쓸 것(한국어, 결정은 소유자):

1. 위 네 용도별로 읽는 곳·쓰는 곳 목록.
2. WebFinger가 앞으로 답할 수 있는 resource·rel의 범위: `acct:` 외 `https:` Actor URI 역조회, 프로필 페이지, 그리고
   AP 밖 서비스 링크(예: JMAP Session URL 같은 rel — 넣자는 게 아니라 "WebFinger 원장이 Actor 소유가 아니어야 하는 이유"의
   근거 후보로). RFC 7033 기준으로.
3. 분리안 두세 개(예: WebFinger 원장 = resource → subject·aliases·links 투영이고 acct unique를 가짐, Actor는 unique 없는
   preferredUsername만 가짐 / 현행 유지 + 용도별 타입만 정리)와 각각의 마이그레이션 부담. 특히 `local_handle_key`
   UNIQUE를 Actor에서 원장으로 옮길 때: 핸들 저장 API의 중복 확인이 원장을 보게 되는 순서, 원장 쓰기 실패 시 핸들 저장을
   되돌리는 트랜잭션 경계, 멀티사이트에서 WebFinger가 꺼진 경우(`axismundi_actors_webfinger_enabled()` false)에도 중복
   확인이 필요한지.

## 4. 감사

- 빈 핸들 Actor 공개 → acct 행 0개, WebFinger `acct:@host` 404.
- 핸들 `x` → `y` 변경 → `acct:x@host` 404, `acct:y@host` 200, `Account.name = y@host`, 다른 Actor가 `x`를 즉시 등록 가능.
- tombstone → `preferred_username` NULL, 같은 핸들 재사용 가능, tombstone 문서에 preferredUsername 없음.
- 마이그레이션 두 번 실행해도 결과 같음.
- known-positive 먼저: 각 감사가 수정 전 코드에서 실패하는지 확인하고 기록.

wp-env 기준 변경 전 실행에서는 WebFinger 조회의 원장 쓰기, 이름 변경·이전 주소 해제,
JMAP 라벨 갱신, 이전 핸들 재사용, tombstone 슬러그 정리의 다섯 단언이 실패했다.
빈 주소의 경우에는 동일한 DB의 기존 주소와 충돌할 수 있어, 최종 감사에서는
임의의 사용하지 않는 authority를 써서 형식 검증을 독립적으로 검사한다.

## 하지 말 것

- 3절 분리 구현(`local_handle_key` UNIQUE 이동 포함). 2절은 현행 UNIQUE 위에서 한다.
- Actor 공개/비공개 상태 모델 변경(0-5는 별도 브리프).
- `account_label()` 폴백 변경.
- 원격 Actor의 preferredUsername·acct 캐시 의미 변경(원격은 받은 대로 표시용).

## 5. 후속 (2026-12-14, `1d8a901` 검토 뒤)

### 5.1 acct 백필 마이그레이션 (구현)

`1d8a901`이 WebFinger 조회 시 acct 행을 채워 넣던 읽기 복구를 걷어 냈는데, 대신할 백필이 없다. 업그레이드 사이트(스테이징
등)에는 "핸들 있음 + acct 행 없음" 로컬 Actor가 남을 수 있고, 그러면 JMAP `Account.name`이 표시 이름으로 떨어진다. 사이트
authority가 바뀐 경우 예전 acct도 남는다.

- `axismundi_actors_migrate_handle_slugs()`(또는 다음 DB 버전 마이그레이션)에서: WebFinger가 켜져 있으면, 살아 있는 로컬
  Actor 중 `preferred_username`이 있는 것마다 현재 `axismundi_actors_webfinger_authority()`로 acct를 기록하고, 현재
  authority와 다른 **로컬** acct 행은 지운다. 원격 Actor의 acct 행은 건드리지 않는다.
- 재실행 안전. 감사: acct 행을 지운 로컬 Actor → 마이그레이션 → 행 복구·`Account.name` = acct. authority가 다른 로컬 acct 행
  → 마이그레이션 → 삭제. known-positive 먼저(현재 코드에서 실패 확인).

### 5.2 층 결정 기록 (문서만)

`RESEARCH-WEBFINGER-REGISTRY.md`에 "결정됨(소유자, 2026-12-14)" 절로 추가:

| 층 | 규칙 | 소유 |
|---|---|---|
| RFC 7565 acct 레지스트리 | 로컬 `user@host`는 동시에 한 계정만. user 부분 = 그 Actor의 preferredUsername | Actors |
| RFC 7033 WebFinger JRD | 레지스트리가 준 subject·aliases에 각 플러그인이 링크를 보탬 | 사이트 WebFinger 모듈(지금은 Actors 안) |
| AP self 링크 | acct 하나당 `rel=self` `type=application/activity+json` 최대 하나 | ActivityPub 쪽이 링크를 보탤 때 보장 |

- 2단: acct(subject) unique가 레지스트리 규칙, AP self 최대 하나는 그 위의 상호운용 규칙. Actor 없는 계정이 acct를 가질 수
  있고(링크만 없음), acct 없는 Actor는 id로만 조회된다(핸들 선택).
- RFC 7565: acct는 프로토콜과 무관하게 "서비스 제공자의 계정"을 가리킨다. 그래서 Actor와 JMAP Account가 같은 acct로 묶인다.
- 조회 경로: proxyUrl은 WebFinger용이 아니다. AP 클라이언트는 WebFinger를 하지 않는다(IRI만). 원격 WebFinger 조회는 당분간
  서버측 WordPress 웹 UI에서만. 로컬 중복 확인은 표준 `GET /.well-known/webfinger`. 새 REST 경로를 만들지 않는다.
- **결정:** JMAP `Account.name`은 현행대로 전체 `user@host`를 표시하고, 검증된 주소가 없으면 Actor 표시 이름을 쓴다. `account_label()`은 변경하지 않는다.

### 하지 말 것 (5절)

- WebFinger 모듈을 Actors 밖으로 옮기는 구현, `local_handle_key` UNIQUE 이동, `account_label()` 변경.

## 6. 핸들 없는 Actor의 표시 점검 (2026-12-14, 소유자)

로컬 Actor에는 세 가지가 있다. Actor `id`(JSON-LD)는 늘 있다. 나머지 둘 — 프로필 HTML URL(`/@handle`, Group은
`/group/@handle`)과 WebFinger `acct:` — 은 preferredUsername이 있을 때만 있다. 모델은 이미 맞다:
`Axismundi_Actor::get_profile_url()`은 핸들이 없으면 `''`(`repository.php:885`), WebFinger는 핸들로만 찾는다.

**결정: 핸들 없는 Actor가 정상적인 생성 방식이다.** User가 가입하면 핸들 없는 Person이 자동으로 만들어지고, 클라이언트는
그 Actor를 그대로 쓴다(id로 동작). 핸들이 없으면 외부 서버가 WebFinger로 발견하기 어려울 뿐이다. 핸들 등록은 온보딩에서
**권하는** 단계이지 필수 단계가 아니다. 따라서 핸들 없는 공개 Actor는 예외 경로가 아니라 기본 상태로 다뤄야 하고, 6.1의
점검은 그 기본 상태가 깨끗하게 보이게 하는 일이다.

**결정: 핸들은 등록 후 변경은 가능하지만 제거는 불가.** 한 번 주소를 가진 Actor가 주소 없는 상태로 돌아가지 않는다.
tombstone만 예외(3절에서 이미 비움).
현행 동작(`axismundi_actors_register_handle()`의 빈 값 거절, wp-admin 편집 칸 `required`)이 이 결정과 같다 — **유지하고,
그 사실을 감사로 고정한다.** 제거 경로를 만들지 말 것.

### 6.1 구현: `''` 소비자 점검

핸들 없는 **공개** Actor에서 빈 링크나 깨진 표시가 나오는 곳을 고친다. 최소:

- `admin.php` "View public profile" 링크(287행 근처, 829행 근처): `is_public_profile`만 보고 `href=""`를 낸다 → URL이
  빈 문자열이면 링크를 숨긴다.
- `acting-actor.php:214` `href`, `cms-directory.php:51` `url`, `routing.php:675`의 뷰 모델 `url`.
- **ActivityPub JSON-LD 투영**(object-projections 쪽 Actor 투영): 핸들이 없으면 `preferredUsername`과 `url`을 **생략**한다
  (빈 문자열·null로 내보내지 않음). `id`·inbox·outbox 등은 그대로.
- profile field rel=me 검증은 이미 프로필 URL이 비면 멈춘다(`profile-fields.php:326`) — 확인만.

### 6.2 감사 (known-positive 먼저)

- 핸들 없는 공개 Person(새로 만든 것) → `/@…` 페이지 없음, WebFinger 해당 없음, Actor JSON-LD에 `id`는 있고
  `preferredUsername`·`url` 키 없음, JMAP `Account.name` = 표시 이름, 관리 화면에 빈 "View public profile" 링크 없음.
- 같은 Actor에 핸들 `x` 등록 → `/@x` 200, WebFinger 200, JSON-LD에 `preferredUsername: x`·`url` 생김.
- 핸들 있는 Actor에 빈 값 저장 → 거절, 핸들·주소 행 그대로(제거 불가 고정). 변경 `x`→`y`는 기존 감사대로 성공.
- Group도 같은 시나리오(`/group/@x`).

변경 전 wp-env에서 핸들 없는 Person의 JSON-LD가 두 필드를 빈 문자열로 내보내는 것을 재현했다.
수정 후 Person·Group 각각 Apache의 HTML/WebFinger 404→200, 동일한 Actor ID·inbox·outbox,
JMAP 표시 이름 폴백, 빈 값 저장 거절을 검사한다(`tests/audit-handleless-profile.php`).

### 하지 말 것 (6절)

- 핸들 제거 경로(빈 값 저장 허용, "Remove handle" 버튼 등).
- 예전 `/@x`·`acct:x`를 redirect하거나 예약하는 것(슬러그 모델, 0-2).
- Actor 상태(공개/비활성) 모델 변경.

## 7. 후속 방향: 클라이언트의 핸들 등록은 C2S `Update(Person)` (구현하지 말 것)

소유자 결정(2026-12-14): 클라이언트 온보딩의 핸들 등록은 별도 REST 경로를 만들지 않고 **C2S outbox에 `Update(Person)`으로
`preferredUsername`을 보내는** 구조로 간다. 원칙: 서버가 처리해야 하는 일이라도 AP 스펙으로 달성할 수 있으면 C2S 프로토콜을
존중한다.

- AP §6.3.1: C2S Update는 부분 갱신이고, `null` 값은 그 프로퍼티 제거다. 6절 결정(제거 불가)에 따라 핸들이 있는 Actor에
  `preferredUsername: null`은 거절한다. 핸들 없는 Actor에 `null`/생략은 변화 없음.
- 검증은 `axismundi_actors_register_handle()`과 같은 규칙(형식·예약어·로컬 acct 동시 unique). 충돌은 outbox POST 오류로
  돌려준다. 사용 가능 여부 확인은 표준 `GET /.well-known/webfinger`.
- 지금 outbox의 `Update`는 로컬 Object 쪽(`axismundi-activities/includes/c2s-local-object.php`)만 다룬다. Actor 자신에 대한
  `Update(Person|Group)`은 아직 없다 — 그때 별도 브리프로 범위를 정한다(다른 프로퍼티: name·summary·icon 등 포함 여부).
