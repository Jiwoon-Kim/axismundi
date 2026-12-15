# Todo Sharing PoC

이 구현은 RFC 8620 §5.7의 Todo 메서드 예제와 RFC 9670 §4.1의
TodoList 공유 예제를 연결하는 개발용 수직 슬라이스다. 표준 Task 구현이나
RFC 8620·9670 전체 구현을 선언하지 않는다.

## 소유 경계

- Actors는 Account 아이덴티티·개인 귀속·기존 운영 관계를 제공한다.
- JMAP은 별도 opaque Principal ID, WP 사용자/Account 연결, Todo 저장,
  자원별 공유, state와 변경 이력을 소유한다. Actors 테이블에 Todo를 저장하지 않는다.
- 사용자 ↔ Account의 `isPersonal`, Actor ↔ Actor의 `attributedTo`,
  Principal ↔ 목록의 공유 권리는 서로 추론하지 않는다.
- PoC 정책상 Account의 `owner`가 목록을 소유한다. `manager`·`editor` 운영 등급은
  목록 권리로 자동 승격하지 않는다. 공유받은 사용자는 Actor 운영 부여를 얻지 않는다.
  시스템 Account에 한해서는 기존 결정대로 `manage_options`가 소유자 역할을 한다.

Principal 사용자 행과 Account 행은 서로 다른 관계를 명시적으로 연결한다.
클라이언트가 보낸 이메일·Actor URI·WP 사용자 ID를 공유 대상의 증명으로 받지 않는다.
`shareWith`는 서버에 존재하는 WP 사용자 Principal ID만 받는다.

## 사용

`/wp-admin/admin.php?page=axismundi-jmap-todo`에서 Account를 선택한다.
사이트 관리자가 **Enable Todo**를 실행한 Account만 기능을 제공한다.
provider 등록 자체는 기능 할당이 아니다. 활성화는 additive schema 생성,
Principal 디렉터리 준비, 해당 Account의 Todo·Principal 정책 할당을 수행한다.
다른 플러그인의 기능 정책이나 Actors 부여를 바꾸지 않는다.

관리자 UI와 테스트는 동일한 registry·engine·실시간 Account resolver를 사용한다.
UI 저장은 PHP 저장 함수 직접 호출이 아니라 nonce 인증 REST 요청의 JMAP 봉투다.
인증 없는 호출·다른 세션 nonce는 거부하고, 응답은 캐시하지 않는다.

공용 API는 `POST /wp-json/axismundi/jmap/v1`이며 WordPress 통합 계층이 소유한다.
Todo 외 capability도 같은 registry·engine을 사용한다. 기존 `/todo` POST는 호환 alias로
공용 dispatcher에 위임한다. `/todo/context`·`/todo/enable`은 Todo 관리자 기능이다.
공개 Session 은 이후 슬라이스에서 들어왔다 (`docs/HTTP-SESSION.md`). `GET
/wp-json/axismundi/jmap/v1/users/session` 이 `apiUrl`·`uploadUrl`·`downloadUrl` 을 광고하고,
`eventSourceUrl` 은 광고하되 501 problem+json 을 돌려준다 — 구현하지 않은 것을 없는 척하지
않고, 동작하지 않는다고 명시한다. **이 문서가 "Session 은 in-process 조립기뿐" 이라고 하던
것은 낡은 기록이었다** (2026-11-15 실측·정정).

인증된 디렉터리는 활성화 시 준비한 사이트 사용자 이름과 opaque ID를 공유 후보로
제공한다. 다른 사용자의 이메일은 노출하지 않는다. 이는 시스템 Account의
`wp_users` AddressBook 관찰 투영과는 별개인 **PoC 디렉터리 정책**이다.

## 구현 계약

capability는 예제 문자열 `urn:com.example:jmap:todo`다. `TodoPoc` 네임스페이스의
상수 한 곳에서 정의한다.

**이 이름 그대로 출시한다**(소유자 결정 2026-12-12: WordPress.org 제출본과 MS Store 클라이언트 모두).
이 capability는 RFC 8620·9670 예제가 정의한 Todo를 **문자 그대로** 지원한다는 뜻이다.
그래서 예제에 없는 속성·메서드·동작을 이 URI 아래에 더하지 않는다. 확장이 필요해지면 확장분을
Axismundi 소유 capability로 옮기고, 예제 capability는 예제 범위로 남긴다. `TodoList`는 `name`, `isSubscribed`, `myRights`, `shareWith`를,
`Todo`는 `todoListId`, `title`, `keywords`를 가진다. 완료 UI는 `keywords.done`을 쓴다.
RFC 8620 예제의 가상 속성 `neuralNetworkTimeEstimation`(server-set, 단위 초)은 구현하지 않는다.

- `TodoList/get,set,changes`, `Todo/get,set,changes`를 구현한다.
- 목록 권리는 RFC 9670 예제의 `mayRead`, `mayWrite`, `mayAdmin`이다.
- 읽기 공유자는 항목을 읽고 자신의 구독 여부만 바꾼다. 쓰기는 이름·항목을,
  관리는 공유 설정·목록 삭제를 허용한다. `myRights`는 서버가 계산한다.
- `Principal/get,changes`는 서버 관리 디렉터리를 읽는다. 변경된 디렉터리에는
  `cannotCalculateChanges`로 전체 재조회를 요구한다. Principal 쓰기·query·
  ShareNotification은 아직 구현하지 않는다.
- 미구독 공유 Account는 Principal/관리 UI에서 발견 가능하지만 Session의
  공유 Account 목록에는 구독 후 들어간다. 접근 인가는 Session 캐시를 사용하지 않는다.
- 상태는 사용자·Account·타입·소유 자격에 묶인 서명 토큰이다. 쓰기와 이력은
  같은 InnoDB 트랜잭션으로 커밋한다. 목록 공유/구독·목록 사이 항목 이동은 ACL epoch를
  바꾸므로 이전 토큰은 재조회가 필요하다. 읽기 공유자의 삭제 이력도 안전하게
  계산할 수 없으면 `cannotCalculateChanges`다.
- capability 정책 변경과 Todo 읽기/쓰기는 JMAP Account 행 잠금을 공유한다.
  동일 요청 배치에서도 매 호출마다 권리를 다시 확인한다.
- Todo는 `/query`, `/queryChanges`, `/copy`를 지원한다. 알 수 없는 메서드는 오류다.
- `subTodoIds`는 같은 목록의 항목만 가리킨다. 목록의 공유 경계를 넘어 ID가 노출되지
  않도록 한다. 생성 참조를 해석하고 순환을 거부하며, 하위 항목 삭제 시 부모 참조도 정리한다.
- `/queryChanges`는 사용자·Account별 최근 쿼리 스냅샷 8개(결과당 최대 500개)를
  1시간 만료 캐시에 둔다. 상태가 만료됐거나 지워졌으면 `cannotCalculateChanges`로 재조회를 요청한다.

## 수동 동기화

창 포커스 복귀·타이머는 네트워크 갱신을 일으키지 않는다. 사용자의 Refresh 명령은
저장한 타입별 state로 `/changes`를 호출한다. 변경이 없으면 전체 `/get`이나 DOM
재생성을 하지 않아 편집 중인 입력과 포커스가 유지된다. 변경된 ID만 `/get`으로
받고 삭제 ID를 제거한다. `cannotCalculateChanges`·`tooManyChanges`에는 해당 타입을
재조회한다. 변경 ID는 한 번에 256개 이하로 나누며 서버가 더 작은 한도를 요구하면
배치를 줄인다. Account가 바뀌면 캐시와 state를 분리해서 초기화한다.

변경 적용이 편집 중인 입력을 버리게 되는 경우 확인을 받는다. 취소하면 화면의
이전 state를 유지하고, 저장은 `ifInState`로 충돌을 검출한다. 데이터 동기화 뒤
context 요청이 실패한 경우에도 미적용 데이터를 pending으로 유지한다. 저장 실패는
입력 초안을 지우지 않는다. 갱신·저장 요청에서 권한 회수를 확인하면 오래된
편집 화면을 비운다. idle 화면에 서버 변경을 알리는 push는 아직 없다.
향후 push 수신도 같은 동기화 함수를 깨우는 입력으로 붙이며
별도 데이터 저장 경로를 만들지 않는다.

## 푸시 경계

커밋 후 `axismundi_jmap_todo_poc_committed`를 발생시킨다. observer 오류는 이미
커밋된 저장을 실패로 바꾸지 않는다. 전달된 state는 **호출자 기준**이므로 선택적
전송기는 반드시 수신자별 현재 권리와 state를 다시 계산해야 한다.

PushSubscription·SSE·blob 전송은 이 슬라이스에 없다. 동작하지 않는 Session URL을 만들어
광고하지 않는다. Notifications/PWA를 비활성화해도 Todo 메서드와 `/changes`는 동작한다.

공개 Session discovery 는 더 이상 빠진 항목이 아니다. 그리고 **외부 비브라우저
클라이언트가 지금 붙는다** — `permission()` 이 `rest_get_authenticated_app_password()` 를
받으므로 WordPress Application Password + HTTP Basic 으로 nonce 없이 인증된다.
`tests/audit-session-http.php` 가 일회용 Application Password 를 만들어 실제 HTTP 로
그 경로를 재고 정리한다. 측정(2026-11-15):

```txt
PASS  Real Application Password invokes API without nonce
PASS  Revoked Application Password is denied
PASS  35 real HTTP Session checks        AX_JMAP_HTTP_ORIGIN=http://wordpress 필요
```

`AX_JMAP_HTTP_ORIGIN` 없이 wp-env 안에서 돌리면 `home_url()` 의 `localhost:8884` 로 나가
cURL 7 로 죽는다. 제품 실패가 아니다.

기존 PWA sender의 payload는 Notifications의 delivery/category 전용이며 worker는
사용자 알림을 표시한다. 이를 JMAP StateChange에 그대로 쓰지 않는다. 후속 푸시
슬라이스는 RFC 8620 §7.2의 credential 수명·수신 URL 검증·키 암호화·재시도/429
정책을 검증하고, 필요할 때 PWA 어댑터를 별도로 추가한다.

## 검증

```sh
python tools/wp-env/run_audits.py run --plugin axismundi-jmap
```

`tests/audit-todo-poc.php`는 임시 사용자·Actor·공유 데이터를 만들고 `finally`에서
정리한다. 기존 테이블 행을 전후 비교한다. 운영 DB에서 실행하지 않는다.

다른 플러그인 없이도 같은 계약이 성립하는지 별도 프로세스에서 검증한다.
개발 사이트의 활성 플러그인 옵션은 변경하지 않는다.

```sh
wp --skip-plugins --skip-themes eval-file wp-content/plugins/axismundi-jmap/tests/todo-two-plugin-fixture.php
```

음성 대조군은 제품 파일을 수정하지 않고 프로세스 안의 SQL 필터 또는 registry
복사본으로 권리·state·Account-bound 등록을 깨뜨린다. 기본 스윕에서는 제외하지만,
정확한 파일명으로 실행하면 예상 단언을 잡았을 때만 **CAUGHT + PASS**다.
변이가 적용되지 않거나 살아남으면 **MISSED + 실패**이고, 다른 예외는 성공으로
바꾸지 않는다. 따라서 핀의 탐지력이 사라졌을 때 성공으로 보고되지 않는다.

```sh
python tools/wp-env/run_audits.py run --audit audit-todo-poc-rights-mutations.php --audit audit-todo-poc-state-mutations.php --audit audit-todo-poc-registration-mutations.php
```

브라우저 왕복은 Playwright와 로컬 wp-env가 있는 환경에서 실행한다.

```sh
node products/wordpress/plugins/axismundi-jmap/tests/todo-browser.cjs
node --test products/wordpress/plugins/axismundi-jmap/tests/todo-sync.test.cjs
php products/wordpress/plugins/axismundi-jmap/tests/todo-mutation-harness.php
```

`AX_TODO_BROWSER_CHANNEL=chrome`으로 설치된 Chrome을 사용할 수 있다.
`AX_TODO_HTTP_ORIGIN`과 `AX_TODO_CLI_CONTAINER`는 같은 개발 환경을 가리켜야 한다.
테스트는 임시 로그인으로 UI를 조작하고 종료 시 fixture를 정리한다.

### PatchObject 왕복

RFC 8620 §5.3에 따라 update의 서버 설정 속성은 패치 전 값과 동일할 때만
허용한다. Todo의 `id`, TodoList의 `id`·`myRights`가 대상이며, 다른 값이나
미등록 속성은 `invalidProperties`와 `properties` 경로로 거부한다. create에
서버 설정 속성을 넣는 것은 여전히 허용하지 않는다. 객체 멤버 순서는 비교에
영향을 주지 않고, JSON 타입과 배열 순서는 보존한다. 기존 공유 인가는 유지한다.

실제 요청 감사는 두 타입의 전체 객체 왕복 및 최소 keywords 패치와 전체 객체
패치의 결과 일치를 확인한다. 다만 관측 가능한 속성이 하나도
바뀌지 않는 에코도 state를 올린다. 프로브 측정값은 `oldState` `10.1.…` →
`newState` `11.1.…`이고, 같은 호출에서 저장된 공유 맵은 불변이었다. 실제로
바뀌는 것은 `revision` 컬럼뿐이며, 저장 경로가 `read_clock($account) + 1`을
조건 없이 넣기 때문이다. 즉 왕복 한 번이 다른 클라이언트에게 `/get`으로
관측할 수 없는 변경을 통지한다. 이 판정에 `updated[id]`를 쓰면 안 된다.
§5.3에서 그 값이 `null`인 것은 변경이 없다는 뜻이 아니라, 클라이언트가
요청하지 않은 추가 변경을 서버가 돌려줄 것이 없다는 뜻이다. §5.2·§5.3이 금지하는 동작은
아니지만, 변경이 없으면 화면을 유지하는 `/changes` 설계와는 어긋난다. 저장
직전에 patch 결과가 기존 행과 동일한지 보고 쓰기와 `touch()`를 건너뛰는 것이
해결 방향이며, 아직 구현하지 않았다. §5.7의 `neuralNetworkTimeEstimation`은 구현하지
않는다(2026-12-12 결정). 예제 값 3600·5400·18000은 오탈자가 아니라 초 단위(1시간·1시간 30분·5시간)지만,
server-set 속성의 모양을 보이려는 가상 속성이라 실제 추정기 없이 구현하면 지어낸 값만 남는다.
`properties`로 명시해 요청하면 모르는 속성이므로 `invalidArguments`(§5.1).
변이는 디스크 파일 대신 현재 patch 함수의 프로세스 내 복사본만 변경한다.

```sh
python tools/wp-env/run_audits.py run --audit audit-todo-patch.php --audit audit-todo-poc.php --audit audit-todo-patch-mutations.php
```

TodoList의 권한 검사는 필드 포함 여부가 아니라 패치 전후 변경 여부를 본다.
`mayWrite=true`, `mayAdmin=false`인 사용자도 자신에게 보이는 `shareWith:null`을
전체 객체로 돌려보낼 수 있다. 이 에코는 저장된 공유 맵을 삭제하지 않으며,
다른 공유 값을 보내면 여전히 `forbidden`이다. 다음 변이는 존재 기준 게이트로
되돌리기와 숨겨진 공유 맵 보존 제거를 실제 JMAP 요청으로 각각 검출한다.

```sh
python tools/wp-env/run_audits.py run --audit audit-todo-writer-mutations.php
```

## 현재 상태와 재개 지점

Contacts(RFC 9610)는 Todo 가 궤도에 오른 뒤에 착수한다. 그 판단 근거가 되도록
여기에 현재 상태를 남긴다. 아래는 전부 실측값이다.

### 되는 것

```txt
전송        /axismundi/jmap/v1          공용 JMAP 엔드포인트 (Todo 밖에서도 쓴다)
            /axismundi/jmap/v1/todo     PoC 관리자 화면 전용 프록시
            클라이언트가 using + methodCalls 봉투를 실제로 보낸다

메서드      TodoList/get · set · changes
            Todo/get · set · changes
            Principal/get · changes      RFC 9670 디렉터리

공유        TodoList.shareWith · myRights(mayRead/mayWrite/mayAdmin)
            권리 없는 쓰기는 forbidden
            **접근과 구독은 다르다.** 공유를 받으면 그 TodoList 에 접근할 수
            있고, 그것과 별개로 isSubscribed 가 그 Account 를 Session 의
            accounts 에 올릴지를 정한다. 구독하지 않은 공유는 접근 가능하지만
            Session 목록에는 뜨지 않는다

동기화      state + /changes + sinceState + hasMoreChanges 페이징
            수동 Refresh 만 있고 포커스 핸들러도 타이머도 없다
            변경이 없으면 화면과 초안을 유지한다

적합성      RFC 8620 §5.3 PatchObject
            서버설정·계산 속성이 현재 값과 동일하면 수락, 다르면 invalidProperties
            /get 으로 받은 객체를 그대로 /set update 로 되돌릴 수 있다 (두 타입 모두)
            mayAdmin 없는 writer 도 자기에게 보이는 투영을 그대로 되돌릴 수 있다

검증        engine 71 · patch 계약 12 · Todo 통합 120 · 변이 5종 7 mutant
            변이 픽스처 자체를 깨뜨리는 하니스 4 케이스
```

### 안 되는 것 — 우선순위 순

```txt
①  .well-known/jmap 이 없다
    RFC 8620 §2.2 의 Session 자동발견 경로. 우리 코드에 0 건이다.
    PoC 는 관리자 페이지가 주소를 알고 있어서 동작했고, 바깥 클라이언트는
    우리를 찾을 방법이 없다. §8.1 이 이 경로를 SHOULD 로 요구한다.
    WebFinger CORS 와 같은 모양의 누락이다 — 문서는 서빙하는데 발견 경로가 비어 있다.

②  Session 이 광고하는 주소에 핸들러가 없다
    uploadUrl · downloadUrl · eventSourceUrl  모두 광고만 되고 구현이 없다.
    eventSource 가 없으므로 부분 갱신은 수동 Refresh 가 전부다.
    Blob/ 메서드도 없다.

③  RFC 8620 §5.7 예제 지원 (구현)
    /query · hasKeyword 필터 · sort · position/limit
    /queryChanges
    /copy + onSuccessDestroyOriginal
    subTodoIds
    같은 /set 안의 생성 id(#k15) 참조 — §5.3 errata 6607(Reported) 이 명시 허용

④  no-op 에코가 state 를 올린다
    관측 가능한 속성이 하나도 안 바뀌어도 revision 이 올라가 /changes 에 실린다.
    "변경 없으면 화면 유지" 설계와 어긋난다. 해결 방향은 저장 직전에 기존 행과
    비교해 쓰기와 touch() 를 건너뛰는 것.

⑤  Quota
    보류한다. 워드프레스 미디어 렌디션 때문에 무엇을 용량으로 셀지가
    호스팅 정책마다 다르다 — 렌디션마다 셀지 대표본만 셀지. 코어 기능이
    자리잡은 뒤에 본다.

⑥  PushSubscription
    ③ 의 /queryChanges 와 ② 의 eventSource 뒤에 온다.
```

### Todo 를 다시 집을 때의 내부 순서

**이것은 Todo 안에서의 순서이지, Todo 를 다음에 한다는 결정이 아니다.**
`.well-known/jmap` 과 전송 표면은 중요한 후속 항목이지만 Follow 보다 먼저
한다고 정해진 바 없다. 재개를 결정한 뒤에 이 순서를 쓴다.

```txt
①  →  ②(eventSource)  →  ③  →  ④
```

①이 먼저인 이유는 범위가 가장 작고(경로 하나 + CORS), 바깥 클라이언트가 우리를
JMAP 서버로 인식하는 최소 조건이기 때문이다. ②의 eventSource 는 ① 과 같은
전송 계층 작업이라 묶으면 싸다. ③ 은 "core 가 온전히 구현됐다" 는 주장을 위한
작업이고 아무것도 막고 있지 않다.

### Account 개수 제한 — 표준에 없다

RFC 8620 에 사용자당 Account 수를 제한하는 필드나 규칙이 없다. Session 은
`accounts` 맵을 돌려줄 뿐이고 생성·개수에 대한 표준 설정이 없다. 그러므로
제한은 **서버 정책**이다. 우리 경우 Account 생성은 Actors 의 Add Local Actor
경로이므로, 제한을 둔다면 그 지점이다. 지금은 제한이 없고, 둘 이유도 아직 없다.
