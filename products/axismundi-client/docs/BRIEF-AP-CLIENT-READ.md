# Brief — ActivityPub 클라이언트 첫 슬라이스 (세션 · 읽기)

> **범위**: 클라이언트(Rust core + Tauri 명령 + GUI)가 보낼 요청과 응답 해석, 그리고 그 요청을 받을 서버 v1 경로의 조건.
> 서버를 어떻게 다시 지을지는 이 문서가 아니라 이 문서의 요청 목록을 입력으로 정한다(아래 "서버 쪽으로 넘기는 것").
> 근거: 서버 [C2S.md](../../wordpress/plugins/axismundi-activities/docs/C2S.md) §15 ·
> [DESIGN-MAIL-ANALOGY.md](../../wordpress/plugins/axismundi-activities/docs/DESIGN-MAIL-ANALOGY.md) ·
> [REMOTE-OBJECTS.md](../../wordpress/plugins/axismundi-object-projections/docs/REMOTE-OBJECTS.md) ·
> Pre-FEP 초안 [UPSTREAM-SOCIALHUB-PRE-FEP-C2S-SESSION.md](../../../docs/UPSTREAM-SOCIALHUB-PRE-FEP-C2S-SESSION.md) ·
> 클라이언트 [DESIGN-CONNECTION-DISCOVERY.md](DESIGN-CONNECTION-DISCOVERY.md).

2026-11-30 초안. "소유자 결정"은 확정, "열린 결정"은 착수 전에 정한다. 측정이 이 문서와 어긋나면 멈추고 보고한다.

## 소유자 결정 (2026-11-30)

```txt
인증      acct(핸들) 인증은 할 수 없다. 자격은 WordPress 사용자 + 앱 비밀번호이고, 그것이 증명하는 것은 사람(principal)이지
          Actor 가 아니다.  그래서 연결은 세션 오브젝트로 한다: 그 사람이 쓸 수 있는 Actor 목록을 받는 JMAP Session 같은 모양
발견      /.well-known/activitypub 확정.  세션 위치는 wp-json/axismundi/activitypub/v1/session 확정
연결      Connections 의 AP 연결은 NodeInfo · WebFinger 를 쓰지 않는다
서버      서버 AP API 는 클라이언트 요청 기준으로 다시 짓는다(axismundi/activitypub → axismundi/activitypub/v1).
          실사용자가 우리뿐이라 이행 기간 없이 옮겨도 된다.  지키는 것은 Actor·객체 id 와 쌓인 데이터(마이그레이션)
```

**바뀌는 기록**: DESIGN-CONNECTION-DISCOVERY.md 의 "AP 는 **기본이 단일 Actor 발견**(WebFinger, 2026-11-29)"은 연결에 대해서는
이 결정으로 바뀐다 — 연결은 세션이 기본이고 WebFinger 경로(ⓦ)는 연결에 쓰지 않는다. 같은 문서의 "② WordPress 인덱스로 AP 로그인 주소를
만드는 경로는 없앤다"는 그대로이고, 이제 ① 이 서버에 생기므로 실제로 없앨 수 있다.

### 세션은 JMAP Session 을 철저히 본뜬다 (소유자, 2026-11-30)

```txt
발견      /.well-known/activitypub 은 /.well-known/jmap 처럼 리다이렉트(307 Location: <세션 URL>)
          Pre-FEP 초안 본문은 200 JSON { "session": … } 로 적혀 있다 — 초안 본문을 이 결정에 맞춰 고쳐야 한다
          (초안 Discussion 1번 "리다이렉트면 충분한가?" 에 우리 답이 생긴 셈).  클라이언트는 200 JSON 도 받아 둔다(요청 1)
세션      JSON-LD.  JMAP Session(RFC 8620 §2) 프로퍼티를 **이름 그대로** 우리 네임스페이스의 용어로 옮긴다.
          AS2 컨텍스트와 같은 방식 — @vocab 은 "_:"(모르는 용어를 버리지 않고 흘려보냄), 용어는 하나씩 정의.
          @vocab 을 JMAP 으로 두지 않는다: JMAP 에는 어휘 IRI 가 없고, capability 의 urn:ietf:params:jmap: 은
          IANA 가 관리하는 이름 공간이라 우리 용어를 그 아래에 만들 수 없다
          type 은 클래스 관례대로 대문자 "Session"(AS2 의 Note·Person 과 같은 UpperCamelCase).
          accounts 항목에는 type 을 붙이지 않는다 — 새 Account 객체가 아니라 "이 로그인에서 그 Actor 를 어떻게 쓸 수 있나"이고,
          Actor 가 Person 인지 Group 인지는 Actor 문서에서 읽는다
위치      schemas/ 규칙(schemas/README.md)을 따른다 — Pages 가 저장소 루트 schemas/ 를 /schemas/ 로 발행하고,
          번호 붙은 URL 은 한 번 내면 바꾸지 않는다.  스타일가이드의 하위 경로가 아니다
            컨텍스트 문서  schemas/activitypub/session/1.jsonld
                           → https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session/1.jsonld
            어휘 ns        https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session#
          (AS2 도 컨텍스트 문서 …/activitystreams.jsonld 와 어휘 ns …/activitystreams# 를 나눈다)
          지금 서버의 c2s:Session 은 임시 "c2s": "https://github.com/Jiwoon-Kim/axismundi#c2s-" 를 쓴다
          (axismundi-activities/includes/c2s-session.php:38) — 새 컨텍스트로 갈 때 이 자리를 바꾼다
스키마    이 1 은 출발점이다.  AS2 에디터의 레지스트리 골격이 서면 다시 짜고, 그때는 2.jsonld 를 새로 낸다(1 은 그대로).
          2 에서도 뜻이 같은 용어(Session · accounts …)는 같은 IRI 를 쓴다.  뜻이 바뀌는 용어는 기존 IRI 의 뜻을 바꾸지 않고 새로 정의한다.
          1.jsonld 를 발행하기 전에 위 응답 예시를 JSON-LD 처리기로 확장해, accounts 의 키가 Actor 노드 id 로,
          primaryAccounts 의 값이 Actor 참조로 풀리는지 확인한다
          그래서 클라이언트는 JSON-LD 를 받을 수 있기만 하면 된다 — @context 를 받아 오거나(dereference) 검증하지 않고,
          필요한 멤버만 읽고, 모르는 멤버는 버리지 않고 그대로 둔다(연결 상세의 JSON 탭에서 원문으로 보인다)
```

컨텍스트 1 초안 (`schemas/activitypub/session/1.jsonld`):

```json
{
  "@context": {
    "@vocab": "_:",
    "xsd": "http://www.w3.org/2001/XMLSchema#",
    "as": "https://www.w3.org/ns/activitystreams#",
    "axs": "https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session#",
    "id": "@id",
    "type": "@type",
    "Session": "axs:Session",
    "capabilities":        { "@id": "axs:capabilities",        "@container": "@index" },
    "accounts":            { "@id": "axs:accounts",            "@container": "@id" },
    "primaryAccounts":     { "@id": "axs:primaryAccounts",     "@container": "@index", "@type": "@id" },
    "accountCapabilities": { "@id": "axs:accountCapabilities", "@container": "@index" },
    "name":       "as:name",
    "isPersonal": { "@id": "axs:isPersonal", "@type": "xsd:boolean" },
    "isReadOnly": { "@id": "axs:isReadOnly", "@type": "xsd:boolean" },
    "username":   { "@id": "axs:username",   "@type": "xsd:string" },
    "state":      { "@id": "axs:state",      "@type": "xsd:string" }
  }
}
```

세션 응답 모양 (`GET /wp-json/axismundi/activitypub/v1/session`, 앱 비밀번호):

```json
{
  "@context": "https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session/1.jsonld",
  "type": "Session",
  "capabilities": { "<capability>": {} },
  "accounts": {
    "https://example.org/actors/alice": {
      "name": "Alice", "isPersonal": true, "isReadOnly": false,
      "accountCapabilities": { "<capability>": {} }
    }
  },
  "primaryAccounts": { "<capability>": "https://example.org/actors/alice" },
  "username": "alice",
  "state": "<정규화한 세션의 해시>"
}
```

```txt
대응      JMAP                     AP 세션                          비고
          capabilities             capabilities                     capability 문자열 → 그 capability 의 설정 객체
          accounts                 accounts                         키 = Actor URI(@container @id).  지금 서버의 actors[].id 배열이 이 맵이 된다
            name · isPersonal      name · isPersonal                 isPersonal: 그 사람 자신의 Actor 인가(Group·조직 Actor 면 false)
            isReadOnly             isReadOnly                        이 Actor 의 outbox 에 쓸 수 있는가 — 경로 A 로는 못 알던 계정 단위 권한
            accountCapabilities    accountCapabilities               그 Actor 로 할 수 있는 것.  컬렉션 단위 권한(myRights)은 후속
          primaryAccounts          primaryAccounts                  capability 별 기본 Actor URI
          username                 username                         로그인한 사람
          state                    state                            JMAP 처럼 정규화한 세션의 해시
          apiUrl                   (없음)                           AP 에는 배치 API 가 없다 — 제출은 Actor 마다 outbox
          uploadUrl·downloadUrl    (없음)                           Actor 문서의 endpoints.uploadMedia 를 따른다 — 세션에 복제하지 않는다
          eventSourceUrl           (후속)                           푸시
capability 이름은 서버 작업에서 정한다(JMAP 의 urn:ietf:params:jmap:core 자리).  JMAP Account 와 AP Actor 를 짝짓지 않는다(C2S.md §15)
```

## 열린 결정

```txt
1 (닫힘) /.well-known/activitypub 의 모양 → 리다이렉트, 위 "세션은 JMAP Session 을 철저히 본뜬다"
2 원격 Actor 를 핸들(@user@host)로 찾는 일(Social 화면)에 WebFinger 를 쓸지
  연결에는 쓰지 않기로 했다.  로그인 없이 다른 서버 Actor 를 찾아보는 화면은 핸들을 받으면 WebFinger 가 필요하다.
  이번 슬라이스는 Actor URI 를 직접 받는 것까지로 두고, 핸들 입력은 이 결정 뒤로 미룬다.
```

## 범위 — 읽기만

```txt
A 연결      앱 비밀번호로 세션을 열어 쓸 수 있는 Actor 를 받는다
B 내 Actor  세션이 준 Actor 문서와 그 컬렉션(outbox · inbox · followers · following · liked · featured)을 인증해서 읽는다
C 다른 Actor Actor URI 로 공개 문서와 공개 컬렉션을 익명으로 읽는다(원격 서버 포함)
하지 않음   C2S 쓰기 · uploadMedia · changes · myRights · proxyUrl · Create(Person) · 컴포저 · NodeInfo/WebFinger(연결)
```

## 요청 목록 — 클라이언트가 보내는 것

모든 AP 요청은 `Accept: application/ld+json; profile="https://www.w3.org/ns/activitystreams"` 를 보낸다(C2S.md §15 와 같다).
"보는 주체(viewer)"는 `anonymous` 또는 연결의 `saved_key` 다.

```txt
1 발견     GET https://<host>/.well-known/activitypub          인증 없음, 리다이렉트 자동 추적 안 함
           3xx 면 Location 을 세션 URL 로 쓴다(서버가 내는 모양, JMAP 과 같다).  200 JSON 이면 .session(Pre-FEP 초안의 옛 모양)
           세션 URL 은 발견 문서와 같은 오리진이어야 한다(Pre-FEP MUST) — 다르면 거절
           404 = 이 서버는 AP 세션을 광고하지 않음.  NodeInfo 로 대신 추측하지 않는다
           JMAP 에서 배운 함정: 자격증명을 붙여 리다이렉트를 따라가면 헤더가 떨어진다(BRIEF-DISCOVER) — 발견은 익명으로
2 세션     GET <세션 URL>                                      앱 비밀번호(Basic)
           JSON-LD 세션(위 대응표) — 이번에는 accounts 의 키(정규 Actor URI)·name·isReadOnly, username, state 만 쓴다.
           빈 accounts = 로그인은 됐고 쓸 수 있는 Actor 가 없음(오류 아님).  application/ld+json · application/json 둘 다 받는다
           비공개·캐시 금지 응답이다(C2S.md §15).  클라이언트도 디스크에 남기지 않고 연결이 살아 있는 동안만 들고 있는다
3 Actor    GET <Actor id>                                      내 Actor 는 앱 비밀번호, 다른 Actor 는 익명
           inbox · outbox · followers · following · liked · featured · endpoints 를 읽는다.  endpoints 는 광고된 것만 따른다
4 컬렉션   GET <컬렉션 URL> → first/next 를 따라간다             주체는 요청 3 과 같다
           클라이언트는 서버가 준 first · next · prev URL 을 그대로 따른다.  커서를 해석·조립하지 않는다
           items / orderedItems 둘 다 받는다.  totalItems 는 없을 수 있고, 없으면 "모름"(0 아님)
           페이지 사이 중복은 항목 id 로 걸러 낸다.  새 항목은 first 부터 다시 읽어 위에 붙인다(changes 는 후속)
5 객체     GET <객체 id>                                        주체는 그 객체를 연 문맥과 같다
           Tombstone(410 또는 type Tombstone)은 "지워짐"으로 표시하고 원장에 지워짐을 남긴다
```

### 실패 구분 (요청 1~5 공통)

```txt
401·403   인증 필요 / 이 주체에게 허용 안 됨.  익명 요청이면 "로그인하면 보일 수 있음", 원격이면 "서명 필요(proxyUrl 후속)"
404       없음.  410 은 지워짐(Tombstone)
429       politely 와 같은 규칙: 1.5 s · 3 s 쉬었다 두 번까지 (WordPress.com 에서 실측한 규칙, gui/src/app/wordpress/politely.ts)
네트워크  연결 실패는 결과 모름이 아니라 "못 읽음" — 읽기만 하는 슬라이스라 결과 모름 잠금은 아직 없다(쓰기 슬라이스에서)
```

## 원장과 캐시

```txt
Actor 원장   Actor URI 하나에 레코드 하나.  내가 로그인한 Actor 도, 조회한 Actor 도 같은 원장(소유자 방향, 2026-11-30)
            크리덴셜은 원장에 두지 않는다 — 지금처럼 OS 자격 증명 저장소(saved_key)
응답 캐시    키 = (URI, viewer).  같은 Actor 의 컬렉션이라도 익명 응답과 인증 응답을 덮어쓰지 않는다
            연결을 끊거나 바꾸면 그 viewer 의 응답은 화면에 남기지 않는다
서버 캐시    서버의 원격 객체 캐시(OP wp_ax_remote_objects + lease)와는 다른 층이다.  같은 URI 를 키로 쓸 뿐 섞지 않는다
```

## 첫 측정 — 인증이 응답을 바꾸는가

착수 전에 wp-env 에서 잰다(운영은 읽기만). 같은 로컬 Actor 의 `following`·`followers`·`outbox`·`inbox` 를 세 주체로 읽는다.

```txt
① 익명
② 그 Actor 를 쓸 수 있는 WP 계정(앱 비밀번호)
③ 그 Actor 를 쓸 수 없는 WP 계정(앱 비밀번호)
기록   주체별 status · totalItems · 항목 수 · first/next 모양.  Actor 문서의 endpoints 에 무엇이 광고되는지도
판단   ①②③ 이 같으면 응답 캐시 키에서 viewer 를 빼도 된다.  다르면 위 규칙대로 나눈다.
       앱 비밀번호가 증명하는 것은 사람이므로, ②와 ③의 차이는 "그 사람이 Actor 를 쓸 수 있는가"로만 생길 수 있다.
       "어느 Actor 로서 읽는가"를 서버가 알려면 Actor 키 서명이 필요하다 — 클라이언트에는 Actor 키가 없다(후속:
       provideClientKey · RFC 9421, 메모리 axismundi-client-ap-auth-direction)
```

## 서버 쪽으로 넘기는 것 (v1 이 받아야 하는 요청)

```txt
1 /.well-known/activitypub — 307 Location: 세션 URL(JMAP 과 같게).  인증 없이 응답하고, 어떤 Actor·권한도 드러내지 않는다
2 axismundi/activitypub/v1/session — 지금 axismundi/v1/users/me 의 c2s:Session 을 옮기고, 위 응답 모양(JMAP 이름 그대로)으로.
  컨텍스트 1 은 schemas/activitypub/session/1.jsonld 로 저장소에 두어 Pages 로 발행한다.  Pre-FEP 초안 본문의 발견 모양도 리다이렉트로 고친다
3 v1 컬렉션 — first/next 가 안정적인 불투명 커서.  페이지 중간에 새 항목이 들어와도 next 가 중복·누락 없이 이어진다
  (이 요구가 저장 구조 결정의 입력이다 — 인덱스로 될지, 조회용 테이블이 필요할지, 스키마 교체가 필요할지)
4 인증 여부에 따라 응답이 다르면 그 규칙을 문서로 — 첫 측정 결과로 채운다
5 Actor·객체 id 는 바꾸지 않는다.  inbox 처럼 원격 서버가 기억하는 배달 주소의 이전은 일반 API 경로와 따로 정한다
6 옛 axismundi/activitypub · axismundi/v1/users/me 에는 새 기능을 넣지 않고, v1 이 덮으면 지운다
```

URL 을 만드는 곳이 흩어져 있다(2026-11-30 측정): OP 의 `activitypub-routes.php` 헬퍼 말고도 Actors·OP·Activities 의 약 15곳이
`rest_url('axismundi/activitypub/…')` 를 직접 쓴다. 먼저 헬퍼 하나로 모으고(동작 그대로), 그다음 네임스페이스를 한 곳에서 바꾼다.

## 클라이언트 작업 순서

```txt
1 Rust   발견(요청 1) — 두 모양 · 같은 오리진 · 리다이렉트 비추적.  지금 connection.rs 의 WordPress 인덱스 경로(②)는 ① 이 서버에 생기면 지운다
2 Rust   세션(요청 2) → 연결의 actors(accounts 의 키).  기존 다중 Actor 연결 구조, JMAP Session 파서·기본 계정 고르기의 틀을 그대로 쓴다
3 Rust   Actor · 컬렉션 · 객체 GET(요청 3~5), viewer 를 인자로 — 경로는 받은 URL 만, 조립 금지
4 GUI    /social: 내 Actor 선택(앱 바 계정 팝오버, 지금 구조) → 프로필 · outbox · inbox · followers · following 탭 · 페이지 넘기기
         타입별 화면 고르기는 WordPress 와 같은 생각(Note · Article · Question …), 행 계약은 PostRow 처럼 AS2 행 하나
5 GUI    Actor URI 를 붙여 넣어 익명으로 보기(C)
```

## 검증

```txt
cargo test (core · src-tauri) · node --test "gui/src/**/*.spec.ts"
실창   wp-env: 세션 → Actor 목록 → 내 Actor outbox·followers 페이지 넘기기 · 익명 보기와 차이(첫 측정과 같은지)
       designbusan: 읽기만.  원격 Actor(Mastodon 등) URI 하나 익명 읽기 — 401/403 이면 "서명 필요"로 보이는지
       개발 창은 소유자 창이다 — 닫거나 재시작하지 않고, 재빌드가 필요하면 먼저 묻는다
```
