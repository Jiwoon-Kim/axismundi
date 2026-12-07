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
          실사용자가 우리뿐이라 이행 기간 없이 옮겨도 된다.  지키는 것은 기존 Actor id 와 쌓인 데이터(마이그레이션).
          객체·Activity·컬렉션 id 는 아래 "id 공간"으로 새로 짓는다
```

### id 공간 — 순수한 골격 먼저, 호환은 나중 층 (소유자, 2026-11-30)

```txt
깨달음    id 를 프런트 경로(/objects/{uuid} · /activities/{uuid}/)에 두면 그 요청은 묻는 사람을 모른다 — 코어는 앱 비밀번호를
          REST·XML-RPC 요청에서만 받는다(application_password_is_api_request).  그래서 지금 id 주소는 누구에게나 공개본 하나만
          내고 bto·bcc 를 무조건 지운다(OP activity-read-route.php:38), 저자용 읽기는 따로 local-objects/{uuid} REST 에 있다.
          id 자체를 wp-json 아래에 두면 permission_callback 이 묻는 사람(앱 비밀번호 principal, 원격은 서명 Actor)을 알고,
          같은 id 가 묻는 사람에 따라 다른 본문을 낸다.  플러그인을 끄면 200+홈페이지가 아니라 rest_no_route 404 가 된다
id 공간   영구, 버전 없음.  모델별로 나눈다 — 라우트가 곧 소유 플러그인(WordPress 의 users · posts 처럼)
            axismundi/activitypub/actors/{uuid}         Actors.  멀티 Actor 라 actors/me 는 없다 — me 는 principal(wp/v2/users/me),
                                                        쓸 수 있는 Actor 목록은 세션 accounts
            axismundi/activitypub/actors?type=…         (후속) 로컬 Actor 목록 — AS2 Collection, type 은 AS2 이름(Person·Group·
                                                        Organization·Application·Service).  익명은 공개·discoverable 만,
                                                        principal 은 자기가 쓸 수 있는 것까지, tombstone 제외
            axismundi/activitypub/activities/{uuid}     Activities 원장
            axismundi/activitypub/objects/{uuid}        OP 로컬 객체(C2S 원장)
            axismundi/activitypub/collections/{uuid}    inbox · outbox · followers · following · liked · featured · folder …
                                                        레지스트리·라우트 = Activities(컬렉션은 대부분 Activity 의 부작용).
                                                        멤버십 저장은 그 종류의 주인이 provider 로 등록 — Activities: inbox·outbox·
                                                        liked·followers·following / Actors: featured·moderators / Media Library: folder
API 공간  버전 있음, 깨고 옮긴다.  id 를 여기에 넣지 않는다(v2 로 갈 때 v1 의 id 라우트만 영원히 못 지우게 된다)
            axismundi/activitypub/v1/session
            axismundi/activitypub/v1/types              지금 axismundi/activitystreams/local-objects/types 를 옮긴다
            (후속) v1 메서드 엔드포인트 — 쿼리 · 필터 · changes · 배치.  JMAP apiUrl 자리(AS2MAP), id 와 따로
컬렉션    택소노미 모양: 종류 = taxonomy, collections/{uuid} = term, 멤버십 = term_relationships.
          다른 점 — outbox(원장 질의)·followers·following(관계 테이블)은 파생, featured·folder 는 저장 멤버십.
          레지스트리 한 줄 = uuid → (종류, 소유 Actor, 원천 질의|저장).  원장은 그대로 쓰고 레지스트리는 term_taxonomy 자리만.
          컬렉션 주소는 Actor 의 정체성이 아니라 속성이라 기존 Actor 에도 바꿔 붙이고 Update(Person) 으로 알린다.
          sharedInbox 는 사이트 단위라 이 모델 밖.
          inbox 의 GET(컬렉션 읽기)과 POST(연합 배달)는 다른 계약이다 — 같은 URI 에 둘 수 있어도, 원격이 캐시한 배달 주소는
          Update(Person) 만 믿고 바로 끊지 않는다(운영 designbusan 의 Actor 가 지금 Axismundi inbox 를 광고한다, 2026-11-30 Codex 측정)
bto·bcc   묻는 사람이 달라도 공개 표현과 배달 사본에는 넣지 않는다(ActivityPub 배달 규칙 — 배달 대상 계산에만 쓰고 지운다).
          로그인한 수신자라도 다른 숨은 수신자를 보지 않는다 — 보이는 사람은 발신 Actor 를 쓸 수 있는 principal 뿐이고,
          그것은 공개 AS2 표현이 아니라 발신 메타데이터로 돌려준다(Cache-Control: private, 공유 캐시와 분리)
types     타입의 정체성은 어휘 IRI(as:Note, 우리 확장은 우리 어휘 ns) — types/{uuid} 같은 id 자원은 만들지 않는다.
          v1/types 는 "이 서버가 그 타입을 어떻게 다루나"(만들 수 있나 · 받는 속성)를 답하는 API.  키는 짧은 이름 + @context.
          속성 목록은 OP vocabulary-registry 에서 끌어온다.  세션은 목록을 싣지 않고 가리키기만 한다
id 발급   처음 받은 id 를 저장한다.  Activity(activity_uri·hash)·로컬 객체(object_uri·hash)는 이미 저장한다(Codex 측정) —
          바꿀 것은 읽을 때 uuid 로 URI 를 다시 만드는 코드(axismundi_act_local_uuid_from_uri · axismundi_op_requested_activity_uri ·
          axismundi_op_local_object_route · axismundi_op_activitystreams_local_object, Actor 쪽 route 해석·collection_target_uri)
기존 것   기존 Actor id 도 새 id 공간으로 옮길 수 있다(소유자, 2026-11-30: 감수할 만함).  Actors 모델이 이미 허용한다 —
          불변 기준은 uuid 하나이고 로컬 canonical_uri 는 다시 만들 수 있는 값이다(DATA-MODEL.md §2 "domain move", 나중에 Move 와 짝).
          단 원격에서는 id 가 곧 계정이라, 바꾸면 다른 계정이 되고 팔로워 관계가 끊긴다.
          **결정: 끊는다**(소유자, 2026-11-30 — "도메인 이전과 같은 결과, 감수한다").  Actor 까지 새 id 공간으로 한 번에 옮기고
          designbusan 도 Move 없이 배포한다.  Move 는 쓰지 않으므로 아래는 기록으로만 남긴다.
          **호환 안 되는 업그레이드로 한다**(소유자, 2026-11-30): 로컬 Activity·로컬 객체는 DB 에서 지우고 새 id 공간으로 새로 시작한다 —
          마이그레이션·별칭을 만들지 않는다.  로컬 Actor 는 행을 남기고 id(canonical_uri)만 새 id 공간으로 다시 만든다 —
          uuid · 핸들 · 프로필 · 아바타 · 번역 · managed Actor 와 매니저 관계 · acting Actor 선택은 그대로.
          원격 Actor 와의 관계(팔로워·팔로잉)도 지운다(옛 URI 를 팔로우한 원격에 새 Actor 로 배달하게 되므로).
          로컬끼리의 관계·컬렉션 멤버십은 Codex 조사(원천 표) 뒤에 정한다.
          JMAP 계정은 identity_id 에 묶여 있어('a'+identity_id, blob 경로 a{id}/) Actor 행을 남기면 그대로 산다.
          걸리는 것은 다른 플러그인이 로컬 Actor URI·로컬 Activity URI 를 문자열로 저장한 열 — Calendar RSVP(actor_uri ·
          initiating/current_response_activity_uri), Contacts linked_actor_uri, Notifications recipient/actor/source_activity_uri ·
          muted_actor_uri, Forum submission/announce_activity_uri, Media Library relations subject/object_uri.
          로컬 Actor URI 는 옛→새 대응이 하나로 정해지므로 한 번 고쳐 쓴다(hash 도 다시 계산) — 별칭이 아니라 마이그레이션 한 번.
          지운 로컬 Activity·객체를 가리키는 열은 그대로 둔다 — 고아 참조가 남아도 된다(소유자: 스테이징도 혼자 쓰고 용량 문제 없음).
          단 고아는 "가리키는 것이 없음"으로 읽혀야 하고 오류(500)가 나면 안 된다  원격 쪽(원격 Actor·원격 객체 캐시·인스턴스)은 id 가 바뀌지 않으므로 그대로 둔다.
          원격이 들고 있던 우리 옛 id 를 가리키는 참조(받은 답글의 inReplyTo, 받은 Like 의 object)는 끊긴 채 남는다.
          지우지 않는 것: WordPress 포스트·미디어(?p= 는 공식 플러그인 소유), 공식 플러그인·Bridge 키저장소(런타임 의존)
            리디렉트는 답이 아니다 — 받는 쪽이 가져온 문서의 id 와 요청 URI 를 대조하므로 옛 계정이 새 계정으로 이어지지 않는다
            (사람용 HTML 에는 써도 된다).  팔로워를 데려가려면 옛 URI 가 옛 Actor 문서(movedTo + 키)를 계속 내고,
            새 Actor 는 alsoKnownAs 에 옛 URI 를 두고, 옛 Actor 가 Move 를 보낸다 — 이건 호환성 계층의 일
          (로컬 데이터를 지우기로 해서 필요 없어진 안: 원장 스냅숏의 옛 actor URI 를 identity 별칭으로 잇는 것)
          옛 /objects/{uuid} · /activities/{uuid}/ 는 골격에 넣지 않는다 — 읽기 호환은 아래 호환성 계층에서
호환 층   나중에 골격 위에 붙인다: 옛 id 읽기 · proxyUrl · WordPress 코어 타입(포스트·CPT·미디어) 조회.
          포스트·CPT·미디어의 AP id 는 지금처럼 ?p=(공식 ActivityPub 플러그인 소유)이고 wp/v2 를 AP id 로 쓰지 않는다 —
          wp/v2 는 코어가 소유한 응답이고, rest_base 는 바뀔 수 있는 등록 설정이며, 포스트의 "누가 보나"는 wp/v2 가 이미 푼다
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
          클라이언트는 아는 컨텍스트를 앱에 박아 두고 용어를 IRI 로 읽는다(소유자, 2026-12-01) — 이름이 아니라 IRI 에 의존해야
          2.jsonld 로 바뀌어도 안정적이다.  박아 둘 것: AS2(https://www.w3.org/ns/activitystreams)와 세션 1.jsonld(Pages 주소,
          빌드 때 저장소 schemas/ 파일을 그대로 넣어 사본이 어긋나지 않게).  자리: core — AS2 는 core/src/activitypub/context.rs(+출처·날짜·SHA-256
          을 적은 사본), 세션은 core/src/activitypub/pre_fep/session.rs 에서 include_str!(우리 제안이라 NON-STANDARD 인 pre_fep 아래).  응답의 @context 가 박아 둔 URL 이면 그 표로 IRI 를
          구하고, 모르는 @context 는 네트워크로 받지 않는다 — "모르는 버전"으로 표시하고 원문 보존.  범용 JSON-LD 처리기는 넣지 않는다
          (서명 검증·정규화가 필요해지면 이 박아 둔 컨텍스트를 정적 로더로 붙인다).  모르는 멤버는 버리지 않는다(JSON 탭에서 원문)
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
          apiUrl                   (후속)                           v1 메서드 엔드포인트(쿼리·changes·배치, 위 "id 공간").  지금 제출은 Actor 마다 outbox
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
            호환성 계층(옛 id 읽기 · proxyUrl · 포스트·CPT·미디어 조회) — 골격 뒤에 붙인다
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
5 id 는 위 "id 공간"으로 — 새 Actor·객체·Activity·컬렉션은 버전 없는 모델별 경로, 처음 받은 id 를 저장한다.  기존 Actor id 는 유지.
  inbox 처럼 원격 서버가 기억하는 배달 주소는 Actor 문서 속성이라 바꿔 붙이고 Update(Person) 으로 알린다 —
  공식 ActivityPub 플러그인이 광고하는 inbox 와 우리 것 중 실제로 나가는 것을 먼저 확인한다
6 옛 axismundi/activitypub · axismundi/v1/users/me 에는 새 기능을 넣지 않고, v1 이 덮으면 지운다
7 스테이징 outbox 모양 (2026-12-05 측정, 원인 미확인) — designbusan Actor 27267683-… 의 outbox
  collections/ee65b170-… 가 익명·인증 모두 {"type":"OrderedCollection","attributedTo":…,"url":""} 로 온다.
  first·totalItems 가 없어 클라이언트는 "No items" 로만 보이고, 빈 문자열 url 은 IRI 가 아니다(AS2 위반).
  같은 라우트를 지금 소스(wp-env)로 열면 keys = @context·attributedTo·first·id·type, url 없음 — 스테이징 배포 버전과
  소스의 차이로 보인다.  0.2.1 배포 뒤 다시 측정하고, 그래도 나오면 url 을 내는 곳을 찾는다.  빈 값은 생략(§2: 빈 값 ≡ 없음)
  → 해결(2026-12-05, OP·Activities 0.2.1-dev.1 스테이징 배포): url 사라짐(OP cefb005).  first 가 없는 것은
    이 Actor 의 outbound Activity 가 0건이라서다 — actors.php 가 items 가 비면 first 를 생략하는 의도된 동작
```

URL 을 만드는 곳이 흩어져 있다(2026-11-30 측정): OP 의 `activitypub-routes.php` 헬퍼 말고도 Actors·OP·Activities 의 약 15곳이
`rest_url('axismundi/activitypub/…')` 를 직접 쓴다. 먼저 헬퍼 하나로 모으고(동작 그대로), 그다음 네임스페이스를 한 곳에서 바꾼다.

## 후속: ActivitySubmission 조회 (C2S 쓰기 슬라이스, 소유자 2026-12-01)

이번 읽기 슬라이스와 0.2.0 id 전환에는 넣지 않는다. Rust 클라이언트가 첫 C2S 쓰기를 붙일 때 **제출 결과 확인**부터 같이 설계한다.
자리는 이미 정해져 있다 — [DECISION-ACCOUNT-VS-ACTOR-POLICY.md](../../../docs/DECISION-ACCOUNT-VS-ACTOR-POLICY.md) 의
`EmailSubmission → ActivitySubmission`(Activities, wp_ax_activity_submission) · `deliveryStatus → Bridge 배달 기록`.

```txt
소유      ActivitySubmission 객체와 그 GET = Activities.  배달 상태는 Bridge 가 provider 로 보탠다
          (Activities 는 Bridge 를 모른다 — 컬렉션 레지스트리와 같은 방향)
위치      AS2 객체가 아니라 "제출 행위의 기록"이라 id 공간이 아니라 API:  axismundi/activitypub/v1/submissions/{id}
          발신 Actor 를 쓸 수 있는 principal 만 읽는다.  Cache-Control: private
세 사건   outbox 가 제출을 수락함 ≠ 원격 inbox 가 배달을 수락함 ≠ 상대 화면에 표시됨.  화면에 같이 보여도 값은 나눠 둔다
결과 모름 POST 응답을 잃으면 submission id 도 모른다 — 그래서 principal·발신 Actor 범위 안에서
          클라이언트가 이미 가진 멱등 키로도 찾을 수 있어야 한다.  못 찾았다고 실패로 단정하지 않고, 다시 보낼 때도 같은 키
          (메일 GUI 의 "결과 모름 잠금"과 같은 규칙)
배달 상태 처음엔 집계만: 대기 · 원격 수락 · 실패 건수.  수신자별 상세는 필요할 때
노출 금지 조회 API 로 bto·bcc 나 원격 inbox URL 이 새로 드러나면 안 된다
이름      ActivitySubmission 이 Activity 일반을 말하려면 activity_type 이 필요하다(지금 스키마는 Create 만 가정 — 같은 결정 문서)
```

## 후속: 표현 계층 정리 (0.2.0 뒤, 2026-12-01 — 둘 다 확정 아님)

```txt
OP 의 역할  라우팅(프런트 경로 차지·Accept 협상)은 크게 줄어든다 — id 는 wp-json 안에서 모델 주인이 라우트를 갖는다.
            투영은 AS2 가 아닌 원천에만 필요하다: WP 포스트 · 첨부 · CPT · Actor.  C2S 로컬 객체와 Activity 는 처음부터
            AS2 로 저장되는 원본이라 투영이 없다(검증하고 내보내기만).  어휘·컨텍스트 레지스트리 · 렌더러 · 원격 객체 캐시는
            모든 객체가 쓰는 공통 기반으로 남는다
GET 일원화  검토 항목.  먼저 OP 의 JSON-LD 직렬화와 응답 정책(묻는 사람별 bto·bcc 제거, Cache-Control: private,
            Tombstone 410, 컨텍스트)을 공통으로 쓸 수 있는지 본다.  라우트까지 OP 한 곳에 모아야 그 이점을 얻는 건 아니다.
            누가 어떤 객체·컬렉션을 읽을 수 있는지는 모델 주인이 계속 판단한다.
            URL 은 어느 플러그인이 라우트를 등록하든 같으므로 나중에 옮겨도 클라이언트·원격은 모른다.
            같이 볼 것: Activities 스냅숏 읽기가 OP 조립 함수(axismundi_op_resolve_object_assembly)를 빌려 쓰는 의존
Event       결정 보류.  소셜에서 발행하는 이벤트는 C2S 의 AS2 Event 만으로 충분할 수 있다.
            수정·반복·참석 관리가 필요한 캘린더 일정은 Calendar 재구축(JMAP 코어) 때 정본을 정한다 —
            정본이 JSCalendar 면 AP Event 는 그 투영이다.  CPT 를 만들지는 별개 결정
featured·   0.2.0 은 컬렉션 UUID·라우트를 Activities 가 갖고, 멤버십은 Actors 의 기존 저장소를 provider 로 유지한다.
moderators  저장까지 Activities 로 옮길지(featured 는 Add/Remove 의 결과)는 0.2.0 뒤 별도 마이그레이션
0.2.0 확인  레지스트리 행이 있다는 이유만으로 그 Actor 가 지원하지 않는 컬렉션(Person 의 moderators 등)을 광고하지 않는지,
            광고한 주소가 실제로 응답하는지
```

## 후속: 어휘와 RDF 층 (소유자 2026-12-01)

```txt
층을 나눠 넣는다 — 아래층 데이터가 위층 입력이 되게 짜서, 나중에 다시 만들 게 없도록.
①  컨텍스트  지금.  core/src/activitypub/context/ — manifest(IRI → 파일 · 원본 URL · 받은 날짜 · SHA-256, IRI 정확 일치,
              별칭은 명시 등록), 파일 경로는 IRI 그대로(www.w3.org/ns/activitystreams.jsonld).  세션 1.jsonld 는 schemas/ 를 include_str!
②  어휘     다음.  AS2 OWL 원본을 출처·SHA-256 과 함께 고정하고, 생성기가 표만 뽑아 커밋(타입 → 상위 타입, 속성 정의역·치역·functional).
              생성기에 --check.  서버 OP 어휘 레지스트리(vocabulary-registry.php)와 같은 원천에서 뽑아 어긋나지 않게 — 쓰기 전에 그쪽부터 확인
              두 겹이다(2026-12-01): 기본 = 정적 AS2 어휘(OP data/activitystreams-vocabulary.json 을 include_str!, 사본 없음) /
              서버별 = 그 연결의 v1/types(플러그인들이 런타임에 레지스트리에 등록한 결과).  정적 파일을 "전체 어휘"로 착각하지 않는다
              — 박아 둔 건 기준선이고 진실은 서버가 그 연결에서 알려 주는 것.  OP 파일에는 functional 표시가 없다(필요하면 보탬)
              세션 컨텍스트를 다시 짜면 2.jsonld 로 낸다(번호 붙은 URL 불변).  클라이언트는 1·2 둘 다 박아 두고 IRI 로 읽는다
지원 판단  (나중, 소유자 2026-12-01) 클라이언트가 아는 컨텍스트·FEP·플랫폼 확장(각자 IRI 로 등록)과, 서버가 세션 capabilities
          (키 = IRI)·v1/types 로 광고하는 것의 교집합만 쓴다.  우리 서버는 광고로, 원격 서버는 받은 문서의 @context·용어를 관찰해서
          — 같은 IRI 레지스트리, 원천만 다름.  교집합 밖이라도 데이터는 버리지 않고 화면만 줄인다(업데이트하면 다시 보여 줄 수 있게)
③  RDF      FEP 개발 · AS2 블록 에디터 · 객체 서명 검증(FEP-8b32, RDFC 정규화)을 시작할 때.  core 의 선택 기능(cargo feature)으로
              JSON-LD 확장·압축 · RDF 파싱 · 정규화.  문서 로더는 ① 의 박아 둔 컨텍스트만, 네트워크 금지.
              읽기 경로(매번 도는 화면)는 ①·② 만 써서 가볍게.  에디터가 GUI 쪽이면 ③ 을 JS 로 할지 core 로 할지는 그때 — ①·② 데이터는 공유
```

## 리소스 저장 계약 (2026-12-02 — 계약만, 첫 구현은 Blob 까지 가지 않는다)

위 "원장과 캐시" 를 proxyUrl(서버 0.2.1, 클라이언트 `proxy_document`) 이 생긴 뒤의 모양으로 구체화한다.
레이아웃은 갈아엎어도 이 계약과 읽기 경로는 남는다.

```txt
AS2 문서    id 는 리소스 식별자이고, 캐시의 권한 범위는 따로 기록한다
            프록시 응답은 기본적으로 (연결, 읽은 Actor) 에 묶는다.  no-store 응답은 영속 캐시에 넣지 않는다
            한 Actor 로 읽었다는 사실만으로 공개 문서로 승격하지 않는다
            출처(직접 GET / 어느 Actor 명의 프록시 / 로컬 fixture·Draft)를 함께 남긴다
미디어      바이트 저장소는 하나(내용 해시).  아이콘·배너·첨부·이모지·본문 img 는 바이트가 아니라
            문서의 참조에 역할을 둔다: (참조 문서 id, 속성 경로, 역할, 읽은 Actor)
            URL 조회 키에 인증 범위를 넣는다 — 같은 URL 이 사용자마다 다른 바이트를 줄 수 있고,
            내용 해시가 같다는 사실이 열람 권한을 주지 않는다
            sensitive 는 참조의 속성이다(같은 바이트가 한 Note 에선 민감, 다른 데선 아닐 수 있다)
            바이너리는 proxyUrl 로 가져오지 않는다 — 원본 직접, 메일과 같은 원격 콘텐츠 정책
            정책 세분화(나중): 연결 서버와 같은 미디어 호스트인지, 현재 Actor 가 팔로우한 상대인지.
            팔로우는 Actor 단위라 판정 입력에 현재 Actor 가 들어간다.  미디어 호스트가 문서 오리진과
            다른 구현이 흔하다(Mastodon 의 별도 미디어 호스트) — 오리진 일치만으로 판정하지 않는다
HTML        AS2 `url` 이 가리키는 HTML 은 Blob 과 같은 취급이다.  자동으로 가져오거나 실행하지 않는다.
            바이트를 보관하는 것과 앱 안에서 렌더하는 것은 별개 결정
컨텍스트    core 에 박아 둔 컨텍스트로만 용어를 IRI 로 푼다.  모르는 용어는 Raw 에 보존하되 Visual 이나
            검증 로직의 근거로 쓰지 않는다.  `publicKey`(security 어휘)도 신뢰하는 어휘 매핑을 등록하기
            전에는 해석하지 않는다.  Draft 에서도 같다 — 클라이언트가 외우고 있는 context IRI 로 풀리지 않는
            용어는 Visual(Single·Card)·전용 블록이 렌더하지 않는다.  (소유자 명확화, 2026-12-07) 렌더 규칙이지
            보존·제출 규칙이 아니다: 그런 용어도 원문에 보존하고 범용 속성 블록·Tree·Raw 로 쓰고 고칠 수 있으며,
            제출하면 쓴 그대로 나간다.  `@context` 에 정의되지 않은 짧은 term 은 JSON-LD 처리기가 버리므로
            범용 블록이 그 상태(context 로 풀림 / 전체 IRI / 정의 안 됨)를 알린다 — 막지는 않는다
```

### 저장소는 모델별로 나눈다 (소유자, 2026-12-02)

나누는 기준은 쓰기 방식과 수명이다. 저장소를 잇는 키는 어디서나 id URI 하나다.

```txt
Actor 원장          가끔 갱신, URI 당 하나
문서 캐시           덮어쓰기, (id, 읽은 Actor) 범위, no-store 제외
Activity 스트림     빠르게 쌓이는 추가 전용(sharedInbox·웹소켓·페이지 읽기) — 보존·잘라내기 정책이 따로
컬렉션 멤버십       서버 순서 보존, 관계 색인과 섞지 않는다
관계/RDF 색인       파생 — 원본에서 다시 만들 수 있는 색인이지 원본이 아니다
Draft              전용 테이블(편집·리비전, urn:uuid, 불변 내부 PK) — 어떤 타입이든 될 수 있는 원본
```

### sharedInbox 를 공개 검색의 첫 표면으로 (소유자, 2026-12-02 — 미구현)

- sharedInbox GET = `Public` 으로 **주소 지정된** 리소스의 로컬 투영. 항목이 Activity 로 한정되는 건
  명세가 아니라 지금의 투영 정책이다. 주소 지정 없는 Actor 는 익명 GET 이 돼도 항목이 아니다.
  Public 으로 주소 지정된 Object 는 그 객체 자체의 주소 지정과 멤버십 근거가 있으면 독립 항목이 될 수
  있다. 공개 Create·Announce 안에 들어 있었다는 이유로 자동 승격하지 않는다.
- `Add(target=sharedInbox)` 같은 외부 편집은 받지 않는다(AP 7.8 의 수신자 재량).
- 필터는 멤버십을 좁힐 뿐 넓히지 않는다. 첫 단계는 `GET collections/{uuid}?type=…`(서버 순서 유지,
  first·next 가 필터를 유지). 관련도 정렬·복합 조건이 필요해지면 JMAP 처럼 나눈다:
  `query` 는 id 와 커서만, 원하는 속성은 `get(ids, properties)`(기존 `objects?ids=&actor=` 에
  properties 추가), 발췌(searchSnippets)는 요청할 때만. properties 는 클라이언트가 아는 컨텍스트의 용어만.
- 속성이 잘린 결과를 같은 id 의 원본 문서로 캐시하지 않는다. 본문은 열 때 proxyUrl 로 원문을 받는다.
- 주소 지정 없는 Actor 디렉터리·수신한 적 없는 원격 데이터 검색은 필요해질 때 별도 범위로.

## 클라이언트 작업 순서

```txt
1 Rust   발견(요청 1) — 두 모양 · 같은 오리진 · 리다이렉트 비추적.  지금 connection.rs 의 WordPress 인덱스 경로(②)는 ① 이 서버에 생기면 지운다
2 Rust   세션(요청 2) → 연결의 actors(accounts 의 키).  기존 다중 Actor 연결 구조, JMAP Session 파서·기본 계정 고르기의 틀을 그대로 쓴다
3 Rust   Actor · 컬렉션 · 객체 GET(요청 3~5), viewer 를 인자로 — 경로는 받은 URL 만, 조립 금지
4 GUI    /activitypub: 내 Actor 선택(앱 바 계정 팝오버, 지금 구조) → 프로필 · outbox · inbox · followers · following 탭 · 페이지 넘기기
         타입별 화면 고르기는 WordPress 와 같은 생각(Note · Article · Question …), 행 계약은 PostRow 처럼 AS2 행 하나
5 GUI    Actor URI 를 붙여 넣어 익명으로 보기(C)
```

**2026-12-02 갱신 — 4 를 범용 컬렉션 뷰어로 좁힌다.** 레이아웃을 공들이지 않는다.

```txt
4a Rust+GUI  범용 컬렉션 뷰어 하나: Actor 문서 → inbox · outbox · liked(광고된 것만) → 서버가 준
             first · next 를 proxy_document 로 따라간다 → 항목을 열어 Raw(원문 그대로, 실행 불가 텍스트)와
             최소 Visual.  410 + Tombstone 은 "삭제됨" 으로.  주소 조립 금지, 받은 id 만
4b GUI       같은 뷰어에 로컬 JSON-LD fixture 를 같은 입력으로 꽂는다 — 서버 문서와 Draft 가 같은
             뷰어를 쓸 수 있는지를 Draft 시스템 전에 검증
4c           Draft 는 그다음: 로컬 저장 · 다시 열기부터
             Blob 저장소는 이 순서에 없다 — 미디어는 참조만 보이고 바이트는 아직 가져오지 않는다
4d Rust+GUI  AS2 소비자 적합성 (아래 절) — Note 작성 슬라이스보다 먼저.  작성기도 같은 규칙으로 쓴다
4e Rust+GUI  미디어 참조 읽기(역할·Link 힌트 보존, 고르기는 표시 슬롯) + 4d 후속 1~4
4f Rust      Draft 봉투(media_type · 내부 id 분리) — 4e 와 독립, 순서 무관
4g Rust      TLS 하이브리드 PQ 키 교환(rustls → aws-lc-rs) — Composer 뒤, 화면 작업과 독립 (아래 절)
5  Rust+GUI  리더 첫 슬라이스 — 별도 문서 BRIEF-AP-READER.md (R = Codex, G = Opus)
```

### 4d — AS2 소비자 적합성 (소유자, 2026-12-04)

근거는 원문 대조(AS2 Core 2·2.1·2.2·2.3·4.2·4.7·4.7.1·4.7.2, Vocabulary `mediaType`·`rel`, 부록 F)와
`core/src/activitypub/view.rs` 코드 읽기. 결함 1·2 는 코드로 확인했고 테스트로는 아직 재현하지 않았다 —
**고치기 전에 실패하는 테스트부터** 쓴다.

**결함 (지금 문서를 못 읽는다)**

```txt
1  @context 배열의 객체 항목에 "@language" 가 있으면 safe=false → terms=None → 아무것도 안 보인다.
   4.7.1 은 @language 로 기본 언어를 정하는 것을 MAY 로 허용(예제 24 가 그 모양).
   고칠 것: @language 는 받아 기본 언어로 기록.  @vocab · @base · 그 밖의 @키 는 지금처럼 거부
2  @context 가 없으면 Null → safe=false.  2.1: 참조가 없어도 normative context 가 적용된다고 가정 MUST.
   고칠 것: 없으면 AS2 로 간주.  (별칭 http://…/activitystreams 는 manifest 에 이미 있다.
   normative 용어 재정의 거부(protected)는 2.1 MUST NOT 과 맞으니 유지)
3  (2026-12-05 추가) 모르는 문자열 context IRI 가 하나라도 있으면 safe=false → 문서 전체를 버린다.
   Core §5: 모르는 확장을 만나도 처리를 멈추면 안 되고(MUST NOT) 그 속성이 없는 것처럼 계속 처리해야 한다(MUST).
   2.1 이 normative context 재정의를 금지(MUST NOT)하므로 AS2 용어 해석은 유지된다고 보고, 모르는 context 의
   용어만 불투명하게 Raw 에 남긴다.  object 항목의 protected 재정의 거부는 그대로(그건 2.1 위반 문서)
```

**core 가 새로 아는 것**

```txt
자연어 값   name/summary/content 와 nameMap/summaryMap/contentMap 를 둘 다 읽는다.
            Map 키는 well-formed BCP47 MUST, 값은 문자열 MUST — 어긋난 항목은 버린다.  "und" = 언어 모름.
            원문에 스칼라·Map·@language 사이 우선순위 규칙이 없다 → 우리 정책(조정 가능):
            보는 사람 locale 과 가장 잘 맞는 Map 항목 → 스칼라(언어 = @language 있으면 그것, 없으면 모름) → und.
            뷰 모델은 값마다 (text, lang|null) 로 넘긴다.
            값 객체 `"content": {"@value": "…", "@language": "ko"}` 도 받는다(소유자, 2026-12-04).
            JSON-LD 로는 contentMap 과 같은 트리플이지만, AS2 context 로 컴팩션하면 contentMap 이 나오므로
            2.1 MUST(컴팩션 결과와 일치) 기준으론 발행자 쪽 비표준 — NON-STANDARD 로 주석, 읽기만 관대하게,
            작성기는 내보내지 않는다.  @value 가 문자열이 아니거나 @type 이 같이 있으면 버린다
mediaType   Object 위 = content 의 형식, 없으면 text/html.  Link 위 = 가리키는 대상의 형식, 기본값 없음.
            content 는 (본문, mediaType) 쌍으로 넘긴다.  text/html 아닌 것을 HTML 로 렌더하지 않는다
            (text/plain → 텍스트, 그 밖 → Raw 만).  Link 의 image/* 는 이미지 판별 근거로 쓸 수 있다
rel         Link 의 rel 은 토큰 배열(Functional 아님).  공백·탭·LF·FF·CR·쉼표가 든 토큰은 무효로 버린다
            (HTML5 와 RFC 5988 교집합 — 확장 rel URI 라도 쉼표가 있으면 무효).  비교는 ASCII 대소문자 무시.
            지금 reference() 는 rel·mediaType 을 안 보고 href 를 집는다 — Link 고르기에 rel·mediaType 을 쓴다
날짜        AS2 date-time 전용 파서: RFC 3339 date-time 이되 초 생략 가능, "T"·"Z" 대문자 MUST.
            일반 RFC 3339 파서는 초 생략을 거부하고 소문자 t/z 를 받으므로 그대로 쓰지 않는다.
            무효 값은 Raw 에만, 화면에 시각으로 안 보인다.  오프셋은 시간대가 아니다 — 작성자 시간대로
            추정해 표시하지 않고 보는 사람 시간대로 바꿔 보인다
IRI         id 는 원문 문자열 그대로 비교·저장 키(2.2 MUST NOT map).  역참조할 때만 RFC 3987 §3.1 로
            URI 변환 — url crate 정규화가 §3.1 과 같은지 측정해서 보고.  상대 IRI 는 base 로 풀지 않고
            버린다(SHOULD NOT, 지금 동작 유지)
직렬화      빈 배열 ≡ null ≡ 부재(2 MUST).  읽을 때 셋을 같게 다룬다.  UTF-8 MUST
```

**작성기도 같은 규칙** — 빈 to/cc 는 `[]` 대신 생략, 날짜는 대문자 `Z`, mediaType 은 text/html 이면 생략,
언어를 알면 contentMap 또는 @language 로 표시(4.8 SHOULD).

**GUI — iframe 을 쓰지 않는다 (소유자, 2026-12-04)**

메일 HTML 본문(`BRIEF-MAIL-HTML.md`)은 srcdoc iframe 으로 격리하지만 ActivityPub 본문은 iframe 에 넣지 않는다.
정화한 조각을 앱 DOM 에 바로 넣는다.  격리가 없으므로 허용 목록이 격리를 대신한다:

```txt
정화       DOMPurify(렌더러와 같은 파서), 허용 목록은 좁게 — 문단·줄바꿈·링크·강조·목록·인용·코드 정도.
           style · class · id · 이벤트 속성 · script · iframe · form 제거.  lang · dir 속성은 남긴다
           (한 content 안에 다른 언어 구간이 섞일 수 있다).
           링크는 http(s) 만, 클릭은 가로채 시스템 브라우저로.  지금 {{ }} 이스케이프 출력을 이것으로 바꾼다
본문 img   허용한다(소유자, 2026-12-04 — Article 등이 쓰고 Note 도 못 쓸 이유 없다).  정화 단계에서 src 를
           비우고 alt 가 있는 자리표시로 바꾼다 — 정화는 비활성 문서(DOMParser)에서만, 살아 있는 DOM 에 먼저 넣어
           원격 요청이 나가게 하지 않는다.  srcset · style 제거
이미지 로더  인라인 img 와 attachment/icon 이미지는 같은 로더 하나(Codex 제안, 2026-12-04 채택).
           이유: iframe 을 빼면 지금의 인증 격리(<iframe credentialless> 안에서 Authorization·Cookie 미전송 — 메일에서
           실측)가 앱 DOM 의 <img src> 에는 보장되지 않는다.  crossorigin="anonymous" 는 ACAO 없는 CDN 이미지를
           깨뜨린다(BRIEF-MAIL-HTML 2026-11-25 실측) — 대안이 아니다.
           Rust 명령 하나: 문서별 허용 정책(원격 기본 차단·문서별 허용, 자기 사이트 decideImage 만 자동)을 통과한
           https URL 만, 앱 비밀번호·쿠키 없이, 리다이렉트·크기·래스터 타입 상한(SVG 제외 — 메일 cid 경로와 같은 상한)
           으로 받아 바이트를 넘긴다.  범용 인증 fetch 가 아니다(gui/AGENTS.md).  GUI 는 임시 blob: URL 로 표시하고
           문서를 닫으면 revoke.  영속 캐시 없음(바이트 원장은 Blob 순서 때).
           지금 attachment/icon 을 그리는 safe-html-frame 경로는 이 로더로 옮긴다.  메일 렌더러(iframe+문서 CSP)는 그대로
양방향     자연어 값을 담는 요소마다 dir="auto"(4.7.2 MUST — Unicode bidi 로 렌더), 언어를 알면 lang.
           lang 은 문서나 카드 전체가 아니라 속성 단위로 — name·summary·content 가 서로 다른 언어일 수 있다
미리보기   Draft 미리보기도 같은 정화 경로 — "보낼 것 = 보이는 것"
```

**완료 기준** — 결함 1·2 회귀 테스트(고치기 전 실패 확인) · Map/und/무효 BCP47 · mediaType 분기 ·
rel 무효 토큰 · 날짜 경계(초 생략 통과, 소문자 t/z 거부, 오프셋 유지) · 빈 배열≡부재 · 정화 후 금지 요소 0
을 각각 테스트로.  이미지 로더: 허용 전 웹뷰·Rust 어느 쪽에서도 요청 0(CDP Network + 로더 로그), 허용 후 요청에
Authorization·Cookie 없음(테스트 서버로 헤더 확인), SVG·상한 초과 거부, 문서 닫으면 blob: revoke.  wp-env 실창에서 한국어 본문과 아랍어/히브리어 섞인 본문 하나씩 보고 스크린샷.

**검수 (Opus, 2026-12-05)** — 테스트 core 141 · Tauri 34 · GUI 161 통과.  실창(CDP)에서 혼합 언어 Draft 로:
본문 `lang="ko" dir="auto"`, 본문 안 `<span lang="he">` 보존, 아랍어 summary 오른쪽 정렬, 허용 전 img 0 ·
허용 후 blob: 2장(naturalWidth 64), 화면 이탈 후 두 blob: 모두 revoke.  테스트 Draft 는 DB 에서 지웠다.
남은 것 → 4d 후속(아래).

### 4d 후속 — 검수에서 나온 것

```txt
1  리다이렉트 0 — github.com/github.png(302)·w3.org(301) 실패.  3홉까지, 홉마다 https·무자격증명 재확인
2  Map 폴백이 키 정렬 순(serde_json Map) — locale ko, summaryMap{en,ar} 에서 ar 이 나왔다.  JSON 객체 순서는
   의미가 없으므로(RFC 8259) 문서 순서로 바꾸지 않는다.  정책: navigator.languages 전체를 차례로 →
   "und" → 태그 정렬 첫 번째.  locale 하나가 아니라 목록을 넘긴다
3  white-space: pre-wrap 이 text/html 본문에도 걸린다 — text/plain 에만(추론, 화면 미측정)
4  결함 3(모르는 context IRI → 문서 전체 버림) — 이 브리프에 늦게 추가돼 빠졌다
```

점검 (2026-12-07, 코드 대조 + 개발 창 측정)

```txt
1  완료 — images.rs fetch_image: 3홉, 홉마다 공개 주소·https 재확인, 무자격증명(테스트 있음).  탐색 화면은
   전부 followRedirects=true.  빠졌던 곳: Draft 에디터 Preview 본문 → 이번에 맞춤(Preview = 읽는 사람이
   받는 것).  Composer 미리보기는 이미지 자체를 막으므로 해당 없음
2  완료 — view.rs natural_text: locales 목록 전체를 차례로(부모 태그까지) → 스칼라 → "und" → 태그 정렬 첫 번째.
   테스트 language_fallback_checks_all_preferences
3  남아 있었음 → 고침.  페이지의 section.content { white-space: pre-wrap } 이 HTML 본문으로 상속돼
   계산값 pre-wrap(측정).  activitypub-body 가 .content 에 normal, .content.plain 에만 pre-wrap 을 직접 둔다.
   측정: text/html "<p>one</p>\n\n<p>two</p>" → normal, text/plain → pre-wrap
4  완료 — view.rs: 문자열 context 는 IRI 로 파싱되기만 하면 받고 AS2 용어로 읽는다(모르는 context 의 용어는
   해석 안 됨 = Raw 에 남음).  객체 항목은 @language 만 받고 그 밖의 @키·protected 재정의는 거부
```

### 4e — 미디어 참조 읽기 (2026-12-05, Draft 봉투와 별도 작업)

근거: AS2 Core §4.2 Link, Vocabulary `Link`·`href`·`icon`·`image`·`url`·`preview`·`width`.

```txt
원문     값 모양 = IRI 문자열 | Link(href 필수, mediaType·rel·width·height·name·hreflang·preview) | 둘이 섞인 배열.
         Link 의 속성은 대상의 속성이 아니라 참조의 렌더링 힌트(width·height = 원하는 표시 크기).
         Link 와 Object 는 서로소.  배열 순서는 의미 없음.  rel 의 범위 = 그 Link 를 직접 담은 객체.
         icon = 1:1·작은 크기용.  image = 비율·크기 제약 없음
지금     view.rs 의 images 가 역할 없는 URL 목록 — icon·image·attachment 를 GUI 가 구분 못 한다.
         Actor icon 이 mediaType 없는 {"type":"Link","href":…} 면 버린다(예제 12 모양).
         Image 객체의 url 배열(해상도별 Link)을 별개 이미지 여러 장으로 넣는다.  width·rel 을 안 본다
core     역할과 힌트를 보존해서 넘긴다 — 고르지 않는다:
           MediaRef { role: icon|image|attachment|preview, form: iri|link|object,
                      candidates: [{ href, mediaType?, width?, height?, rel[], name?, hreflang? }] }
         객체 하나 = MediaRef 하나, 그 객체의 표현 후보들이 candidates
GUI      어느 후보를 쓸지는 표시 슬롯이 정한다(로더가 받는 래스터 · 슬롯 크기에 가까운 width · 동점은 href 정렬,
         배열 순서 안 씀).  icon → 아바타, image → 상세의 대표·헤더, attachment → 본문 아래, name → alt.
         작은 Actor 행에서 icon 이 없을 때 image 후보를 대체로 쓰는 것은 UI 정책으로 허용 — 문서의 icon 으로
         재해석하지 않는다(뷰 모델의 role 은 image 그대로)
Link 의  mediaType 은 대상 형식의 힌트.  profile 없는 application/ld+json · application/json 만 보고 AS2 로
힌트     확정하지 않고, 힌트가 없다고 참조를 버리지도 않는다.  문서 형식은 실제 받은 응답으로 판정(proxy 판정표)
```

### 4f — Draft 봉투 (2026-12-05, 4e 와 별도 작업)

근거: AS2 Core §8.1(`application/activity+json`, profile 파라미터 = 따옴표 필수 · 공백 구분 URI 목록,
`application/ld+json; profile="https://www.w3.org/ns/activitystreams"` 를 같게 보기 SHOULD),
ActivityPub §6(outbox POST 의 Content-Type 은 ld+json+profile MUST).

```txt
media_type   봉투에 문서 전체의 형식.  AS2 는 application/activity+json 으로 정규화해 저장.
             type(Note…)·속성 mediaType(content 형식)과 다른 층이다.  가져온 응답의 profile 파라미터는 JSON 원문이
             아니라 미디어 타입의 일부 — 필요하면 봉투 메타데이터로 보존, 지어내지 않는다
제출         저장 형식과 별개로 outbox POST 는 Content-Type: application/ld+json; profile="https://www.w3.org/ns/activitystreams"
Draft id     봉투의 내부 식별자(urn:uuid).  문서에 id 를 자동 삽입하지 않는다 — 지금 drafts.rs 는 새 Draft 에
             id 를 넣고 resource_uri UNIQUE 로 쓴다.  가져온 문서에 원래 있던 id 는 보존(기존 객체 편집 = Update 후보).
             기존 행 이관: 2026-12-05 소유자 기기 ap_drafts 는 0행(측정) — 이관 없이 스키마를 바꿔도 된다.
             다른 기기에 행이 있으면 앱이 넣은 값임을 확인할 수 있는 것만 옮긴다
나머지 열     목업(design-refs 15)의 actor_uri · revision · sync_state · editor_state 는 지금 필요한 것만.
             서버 Draft API 는 범위 밖
```

### 화면 설계 — 첫 화면 (소유자 확정, 2026-12-05)

참고 목업: `docs/design-refs/2026-12-05-as2-editor/`(README 의 "읽는 법" 먼저).  AS2 Editor(문서) ⊥ C2S Composer(실행),
JSON 값이 원본이고 Visual·Tree·JSON 은 같은 Draft 의 투영, 모르는 속성은 편집 중에도 유실하지 않는다.

```txt
첫 범위   Quick Composer(dialog) + JSON 모드 + 읽기 전용 Tree — 셋 다 같은 Draft 를 연다.
          흐름: Note 작성 → 로컬 저장 → 미리보기 → outbox 제출 → Location 을 proxy 로 다시 읽기.
          JSON 이 문법상 깨진 동안 텍스트는 보존하고 Visual 전환·제출만 막는다.
          블록 inserter · 패턴 · 값 표현 전환 UI · Full editor route · 서버 Draft 동기화는 다음
Full editor (2026-12-07 첫 조각) `activitypub/editor/:key`(새 문서는 `new`).  Actor 가드 밖 — 로컬 Draft 는 Actor·연결
          없이 연다.  Drafts 목록의 "Editor"·"New in editor" 에서 들어가고, Quick Composer 와 같은 Draft 를 연다.
          Raw(JSON 원문, 친 그대로) | Visual(Single = 단건 기본 레이아웃 · Card = 컬렉션 카드, 브라우징과 같은 렌더러).
          JSON 이 깨진 동안 마지막으로 읽힌 미리보기를 유지하고 저장만 막는다.  미리보기는 원문을 바꾸지 않고
          제출은 여기서 하지 않는다.  다음: Edit as draft(선택 Actor 자격으로 원본 import, 대상 Object IRI 따로 저장) →
          Update 변경 필드 미리보기(§6.3.1) → Tree · Block
블록      (2026-12-07) 블록은 GUI 편집 단위이고 저장 구조가 아니다.  키를 이름·위치가 아니라 의미(IRI, Rust
          `ap_draft_terms` 가 core 의 context 로 해석)로 가져간다 — JSON 키 순서는 의미가 없다.  모든 키는 정확히
          한 블록에 속하고, 전용 블록이 안 가져간 키는 범용 속성 블록(키 + JSON 값)이 된다.  편집은 원문의 그 키
          자리에서만(jsonc modify), 새 키는 끝에.  Visual = 편집 폼(탐색에 안 나오는 속성도 편집),
          Preview = 브라우징 렌더러(Single · Card).  List View = 블록 구조, Tree = 실제 JSON-LD 구조
문맥      (소유자, 2026-12-07) 새 Object 의 기본 @context 는 AS2 하나.  context 선택기·확장 어휘는 기본 구조가
          잡힌 뒤에 넓힌다.  이건 새 문서의 생성 기본값이지 정규화 규칙이 아니다 — import·Edit as draft 로 받은
          @context 와 확장 속성은 그대로 보존하고, 전용 블록이 모르는 값은 범용 블록·Tree·Raw 로 다룬다.
언어      (소유자 교정, 2026-12-07) 에디터는 @context 에 기본 언어(@language)를 넣지 않는다.  문맥의 @language 는
          모든 일반 문자열 리터럴에 걸려서 preferredUsername 같은 언어 없는 값까지 언어 태그가 붙는다.  언어는
          그 속성에서: nameMap · summaryMap · contentMap(언어 맵).  처음 설계한 "기본 언어 = [AS2, {"@language"}]"는
          철회(구현했다가 커밋 전에 되돌림).  받은 문서의 @context 에 @language 가 있으면 그대로 보존한다
언어 전환  (소유자, 2026-12-07 구현) 기본은 자동(navigator.languages 순서, 지금의 core 폴백).  Actor 이름도 Object 와
          같은 규칙 — name 이 원본이라는 보장이 없고 식별은 id·핸들이 맡는다.  핸들은 언어와 무관.
          메뉴는 단건 상세(Object)·내 프로필·방문 프로필에 하나씩: 자동 · 기본값(맵 없는 값, "원문"이라 부르지
          않음) · 맵에 실제로 있는 태그들.  선택지가 둘 이상일 때만 보인다.  카드는 자동만.  선택은 그 화면에만,
          다른 문서를 열면 자동으로 돌아간다.  폴백은 속성마다: 고른 언어가 없는 속성은 자동 규칙으로 내려가고,
          메뉴 옆에 "Not in X: Summary shown in Y" 로 실제 언어를 알린다.  lang 속성은 실제 값의 언어, 언어를 모르면
          붙이지 않는다(추측 금지).  언어 이름은 UI 언어로(태그도 같이).
          전환은 재조회하지 않는다: 단건 응답의 raw 를 ap_localize 가 같은 core 규칙(LanguageChoice)으로 다시 읽는다.
          내 Actor 문서는 연결별로 메모리에 있으므로 collection_resource 의 language 인자로 다시 읽는다.
          core: view::Languages { tags, default, fallback } 가 ResourceView·ItemView 에 붙는다.
          아직: 속성 옆 표시(지금은 메뉴 옆 한 줄) · 속성별 개별 전환 · 언어 설정 화면 · 중첩 객체 상속.
          방문 프로필은 상세와 같은 코드지만 다국어 원격 Actor 로 실측하지 못함(미검증).  전환 도중 다른 문서로
          가도 이전 결과가 붙지 않는 것은 applyLocalized 테스트로 고정
캐시      (소유자, 2026-12-07 결정) 첫 클라이언트 디스크 캐시는 Actor 문서만.
          · 키 = Actor IRI 하나(위 "Actor 원장", 2026-11-30 결정 그대로).  로그인·조회 Actor 를 가리지 않고 자기
            Actor 도 저장한다.  처음 구현(f09ff29)은 로그인+조회 Actor 를 키에 넣어 이 결정과 어긋났고 2026-12-07
            고침(테이블 ap_actor_cache → ap_actors, 옛 행은 버리고 다시 읽음).  특정 Actor 만 거절당하는 경우는 그
            Actor 로 갱신할 때 거절을 받아 행을 지우는 것으로 처리.  "문서 캐시 (id, 읽은 Actor)" 는 Actor 가 아닌
            문서의 규칙이다.  실측: Proxy test 로 보면서 김지운 자격으로 읽은 mastodon 사본·김지운 자신 재사용(각 30ms,
            fetched_at 그대로).  고른 이름 하나가 아니라 문서(name·nameMap 등)를 보존 — 언어를
            다시 고를 수 있게.
          · 캐시 먼저, 갱신 기준은 기기 현지 시각 오전 4시(소유자, 24시간안 대체): 4시 이전에 읽은 사본은 4시가
            지나면 만료.  4시에 일괄 조회하지 않고, 그 뒤 그 Actor 가 처음 필요할 때만 다시 읽는다(같은 Actor 동시
            요청은 하나로 — 기존 메모리 single-flight).  핵심은 "캐시에 있으면 요청을 안 보낸다".
            Inbox 의 Update(Person) 에 기대지 않는다 — 오프라인이었거나 수신자가 아니면 놓친다.
          · 구현 1단계(2026-12-07): core activitypub::actor_cache(SQLite activitypub-actor-cache.sqlite) +
            ap_resolve_identities 앞단.  Following·Followers 멤버와 Liked 의 attributedTo 가 이 한 명령을 지나므로
            같은 캐시를 공유한다.  만료 사본은 지금은 "먼저 그리고 뒤에서 갱신"이 아니라 다시 읽고, 읽기가 오프라인·
            5xx 로 실패하면 같은 조회 Actor 의 옛 사본을 쓴다.  (아래 "실패 분기"로 고침: 처음엔 4xx 전체를 지웠다)
            측정(개발 창, 김지운 자격 Following 3명): 첫 조회 2684ms·3행 저장 → 65초 뒤(메모리 재사용 60초 지난 뒤)
            두 번째 36ms·fetched_at 그대로(요청 0) · 다른 Actor 자격은 사본을 안 쓰고 새로 읽음 · fresh=true 는
            fetched_at 갱신.  아직(2단계 뒤에도): 만료 사본 먼저 그리고 뒤에서 갱신 ·
            보존 우선순위(Following > Followers)에 따른 정리 — 지금은 지우는 일이 없다
          · 프로필의 "Refresh profile" 버튼은 TTL 무시하고 현재 Actor 자격으로 proxyUrl 직접 요청("동기화"라 부르지
            않음 — Inbox·컬렉션은 안 건드림).  오프라인이면 같은 조회 Actor 의 사본 유지.  명시적 거절·삭제 응답을
            받으면 옛 사본으로 되돌리지 않는다.
          · 실패 분기(2026-12-07, connection.rs copy_after_failure 테스트로 고정).  "대상 서버의 대답"은 우리 proxy 가
            ax_op_proxy_refused 로 중계한 것만 — proxy 자신의 403(actor_forbidden)·404(rest_no_route)는 대상의 대답이 아님.
              대상의 403·404·410, 200 Tombstone·비 Actor   사본 지움, 화면의 옛 프로필도 내림(404 를 "삭제됨"이라 하진 않음)
              401(어느 쪽이든)·proxy 자신의 403          사본은 두되 그리지 않음 — 우리 쪽이 지금 못 읽는 것
              408·429·5xx·연결 실패·proxy 의 그 밖 오류  사본 유지, 그 사본을 "갱신 못 함, 언제 읽은 사본"으로 표시
          · 구현 2단계(2026-12-07): collection_resource(id 로 문서 열기)가 같은 캐시를 먼저 본다 — 방문 프로필과
            본문 영역에서 연 Actor 문서.  Actor 가 아닌 문서는 저장하지 않고 매번 읽는다.  응답에 cached{fetchedAt,
            stale} 이 붙고 방문 프로필이 "Saved copy, read …" / "Could not refresh. Showing the copy read …" 로 밝힌다.
            ⋮ 메뉴 Refresh profile = fresh(방문한 Actor 가 바뀌면 0 으로 되돌아감).
            측정(개발 창, 김지운 자격): Following 에서 캐시된 2명이 Liked 작성자 7명 중에 있었고 둘의 fetched_at 그대로
            (proxy 0건) · 방문 프로필 캐시 적중 51ms + Saved copy 표시 · Refresh profile 1572ms, fetched_at 갱신, 표시
            사라짐 · mastodon.social 에 없는 IRI 로 가짜 사본을 넣어 그린 뒤 Refresh → 원격 404 → 이름·소개·icon
            내려가고 오류 문구, 디스크 행 0.  미검증: 오프라인에서 stale 표시(분기는 단위 테스트만).
            새로고침 중에는 resource 가 값을 비워 잠깐 IRI 만 보인다(옛 프로필을 갱신된 것처럼 두지 않는 쪽).
            후속: 같은 프로필 갱신 중엔 기존 내용을 "갱신 중"으로 두어 깜빡임을 줄이되, 거절·삭제 확인 시엔 지금처럼 내림.
            icon·banner 이미지 바이트는 캐시 범위 밖(read_ap_image 가 매번 읽음).
          · 컬렉션은 영속 캐시 금지(동적).  같은 화면에서 이미 읽은 페이지를 들고 있는 것은 탐색 상태이지 캐시가 아님.
          · Activity·Object 캐시는 보류.  나중에 개별 문서를 캐시해도 "어느 컬렉션의 현재 멤버인가"는 캐시로
            판단하지 않는다(Undo 된 Like 를 Likes 목록에 되살리면 안 됨).
          · 원격 Object 서버 캐시: Inbox 로 실제 배달받은 사본(길게 보관, 권한 확인된 Update·Delete 반영)과
            proxyUrl 로 열어 본 브라우징(영속 캐시 안 함, 다른 Actor 에게 재사용 금지)을 나눈다.  분류 기준은
            "팔로우 중인가"가 아니라 "실제로 배달받았는가".  지금 proxyUrl 계약엔 캐시 건너뛰기 요청이 없으므로,
            서버 캐시는 서버가 알린 refresh 옵션(객체 IRI 에 쿼리 붙이기 아님) 계약을 정한 뒤에.  재확인 실패 시
            저장 사본을 보여도 "갱신됨"으로 표시하지 않는다.
          · 어느 컬렉션에서 읽었든 저장(소유자, 2026-12-07): 내 Followers → 다른 Actor → 그 Actor 의 Followers 처럼
            건너가며 보는 일이 흔하고, Actor 문서는 Activity·Object 와 달리 넉넉히 캐시해도 된다.  그래서 "내 컬렉션 /
            둘러본 컬렉션" 출처를 나누지 않는다(kept_for 같은 열 없음).  정리 규칙은 용량이 실제 문제가 될 때.
          · 무엇을 담나 (소유자, 2026-12-07): 현재 로그인한 Actor 는 연결이 이미 메모리에 들고 있으므로 디스크에
            중복 저장하지 않는다.  보존 우선순위는 "얼마나 자주 다시 그리나": Following(Inbox 의 actor 대부분이
            여기서 나옴) > Followers > 그 밖.  같은 서버의 Actor 도 로컬이라는 이유만으로 빼지 않는다.
          · Following 컬렉션 자체는 캐시하지 않는다 — 내가 보낸 Follow 의 Accept 를 Inbox 로 받아 로컬 목록을 고칠
            방법이 아직 없어서, 목록 캐시는 팔로우 관계를 틀리게 보여 줄 수 있다.  캐시하는 것은 그 목록에서 실제로
            읽은 멤버 Actor 문서(item IRI 별).  목록 전체를 미리 가져오지 않는다.  Follow 를 보냈다고 로컬 목록에
            먼저 넣지 않는다.
          · 관계는 보존 우선순위에만 쓰고 신선도·권한·"팔로우 중" 판단의 근거로 쓰지 않는다.  언팔로우돼도 Actor
            캐시를 즉시 지우지 않는다.  임베드된 이름·icon 은 칩에 바로 쓰되 그 축약본으로 캐시된 전체 문서를 덮지
            않는다.  Following 새로고침 = 누구를 팔로우 중인가, Refresh profile = 그 Actor 가 지금 어떻게 보이는가
          첫 검증: Liked 를 다시 열면 컬렉션은 새로 읽되 같은 작성자 Actor 조회가 줄고, Refresh profile 로 바뀐
          이름·icon 이 반영되고, 언어 전환·Actor 전환 각각에서 맞는 이름이 나온다
입력 힌트  (2026-12-07 방향, 미구현) 입력창의 기본값은 번들 activitystreams.jsonld(키의 IRI·@type:@id·언어 맵·
          @list)와 OWL(domain·range → 추천)에서 core 가 뽑아 주고, GUI 는 그 힌트를 칩·날짜·수치·참조 입력에
          잇는다 — GUI 가 OWL·JSON-LD 를 다시 해석하지 않는다.  domain·range 는 닫힌 폼 스키마가 아니라 추천:
          다른 속성을 막지 않고, 전용 입력과 안 맞는 기존 값은 범용 블록으로 연다.  값 개수는 OWL range 가 아니라
          JSON-LD 키워드 규칙(id=@id 문자열 하나, type=@type 문자열 또는 배열)과 AS2 명세(next·prev 하나)에서;
          context 의 @type:@id 는 "IRI 로 해석"이지 "하나만"이 아니다(to 는 여러 값).  새 Draft 는 id 없이 둔다
          (로컬 키는 저장 봉투에).
Type      (방향, 미구현) 드롭다운이 아니라 선택된 타입 칩 + "+ 타입 추가" 검색 메뉴(후보 = 번들 AS2 타입).
          하나면 "type": "Article", 둘째를 더하면 배열.  가져온 문자열·배열 표현은 정규화하지 않고 모르는 타입도
          원문 칩으로.  첫 칩을 주 타입으로 보지 않고, 타입을 빼도 이미 쓴 속성은 지우지 않는다
수신 칩    (방향, 미구현) 칩 라벨은 확인된 관계에서, URI/Object 는 저장할 값의 형태에서 — 두 선택은 독립.
          Public = 표준 IRI(조회 없음) · 현재 Actor 문서의 followers 값 = "내 팔로워" · 읽은 Actor 의 followers =
          "Alice 의 팔로워" · 읽은 Person = 이름 · 타입만 확인 = 타입/이름 · 그 밖 = 줄인 IRI(/followers 경로로
          추측 금지).  컬렉션 id 만으로는 역할을 모른다 — 역할은 Actor→Collection 속성 관계에서만.  URI↔Object
          전환은 Inspector 에서, 기본 URI, Object 로 바꿔도 같은 id 이고 확인 못 한 type 을 지어내지 않는다.
          라벨용 name 을 JSON-LD 에 자동으로 쓰지 않는다.  첫 구현: Public / 내 팔로워 / Actor 선택 / IRI 붙여넣기.
          outbox 로 확인된 컬렉션은 추천에 안 섞되 Raw 에 넣은 참조는 지우지 않는다.  칩은 무엇을 가리키는지이지
          배달 보증이 아니다.  범용 관계 인덱스(as_object_relations)는 필요해질 때
Update    Draft 편집은 제한하지 않는다.  제출만 확인된 범위로: 연결이 C2S 를 받고 그 타입·변경 필드의 쓰기
          지원을 확인한 경우에만 보낸다.  모르면 변경 필드 미리보기까지만 열고, 사용자가 고친 확장 필드를
          몰래 빼고 제출하지 않는다.  원본·Actor 문서에 어떤 context 가 쓰였다는 것은 읽기 응답일 뿐 C2S 쓰기
          지원의 근거가 아니다 — 서버 쓰기 지원은 확인 수단이 생기기 전까지 "미확인".  제출 후 대상 Object 를
          다시 읽어 반영 여부를 확인한다.  순서: Edit as draft → 변경 필드 미리보기 → 확인된 타입·필드 하나로 첫 제출
순서      (소유자, 2026-12-07) 에디터 쓰기는 Raw · 범용 블록 · Content · Preview 에서 멈추고 읽기를 먼저 채운다
          (4d 후속 점검 → 언어 맵 표시·전환 → Actor 속성으로 연 컬렉션의 관계 유지).  에디터는 Raw → Preview
          검증 도구로 쓴다.  가르는 기준은 읽기/쓰기가 아니라 "문서 편집이 필요한가": Follow · Like 는 보고 있는
          대상에 현재 Actor 로 하는 행동이라 에디터 없이 붙인다(Follow 는 Accept 전 "요청 대기", Likes 수 버튼은
          읽기로 두고 Like 는 별도 액션, 취소는 내가 보낸 Like 를 Undo).  에디터는 Create · Update 쪽에서 잇는다
참조/임베드  참조가 Composer 의 기본값일 뿐 제출 형식의 제약이 아니다(소유자 교정 — AS2 Core 예제 2).
          기존 리소스를 가리키는 자리(actor · Like.object): IRI 문자열 · 임베드 Object 의 id · Link 의 href 를 받는다.
          새 문서를 받는 자리(Create.object): 임베드 문서를 그대로 검증, Link 를 새 Note 로 읽거나 id 가 있다고
          참조로 줄이지 않는다.  서버가 지금 actor 를 문자열로만 받는 것(c2s-outbox.php:85·122,
          c2s-local-object.php:18)은 Note 왕복 다음에 고친다
멘션      (소유자, 2026-12-05) Mention 은 Link 를 확장한 타입이고 name 은 참조의 라벨이지 Actor 의 이름이 아니다
          (Core §4.2, Vocabulary Mention · name — 평문 MUST, nameMap 가능).  신원은 href 로만 판단한다.
          tag 의 Mention 은 배송이 아니다 — 배송하려면 to/cc 에 따로 넣는다(Composer 가 따로 보여 준다).
  저장     content 는 쓴 그대로.  받은 문서든 우리 문서든 저장 단계에서 링크를 박지 않는다
  렌더     텍스트 노드 안의 토큰 중 "@"로 시작하고 어떤 Mention name 과 정확히 같은 것만 링크(경계 확인).
          "@" 없는 name 은 본문에서 찾지 않는다("Joe Joe Joe" 문제) — 본문 밖 멘션 칩으로.
          이미 <a> 안인 텍스트는 건드리지 않는다.  같은 name 의 Mention 이 둘 이상이면 본문 링크 없이 칩으로 구분.
          링크 대상은 href(proxy 로 읽기)
  작성     강제하지 않고 유도한다: "@" 입력 시 자동완성이 "@handle"(리모트는 "@handle@host", 핸들 없으면
          "@표시이름")과 Mention tag 를 함께 넣는다.  사용자가 name 을 바꾸거나 "@" 없이 써도 막지 않고,
          "본문에서 링크되지 않고 칩으로만 보인다" 는 툴팁으로 알린다
```

### 4g — TLS 하이브리드 PQ 키 교환 (소유자, 2026-12-05)

왜: 지금 저장해 두고 나중에 해독하는 공격이 실제로 닿는 곳은 서명이 아니라 TLS 키 교환이다. 서버는 이미
준비돼 있다 — 2026-12-05 실측, `openssl s_client -groups X25519MLKEM768` 로 designbusan.ai.kr:443 에 붙으면
`Negotiated TLS1.3 group: X25519MLKEM768`. 빈틈은 클라이언트가 제안하지 않는 것이다.

지금(의존성 기준 추정, 실측 아님):

```txt
core/Cargo.toml   rustls 0.23 default-features=false, features=["ring", …]  →  ML-KEM 없음
                  ureq 3.5.2(platform-verifier) — 어느 provider 를 타는지 확인할 것
                  tungstenite 0.28 "__rustls-tls"
core/src/jmap/websocket.rs:199   rustls::crypto::ring::default_provider() 를 명시
WebView 요청(WebView2 = Chromium)은 이 작업 범위 밖
```

할 일:

```txt
1  rustls provider 를 aws-lc-rs 로 — 코어 안의 TLS 경로를 하나도 빠짐없이: ureq(JMAP · WordPress REST · AP 읽기 ·
   이미지 로더), tungstenite(JMAP push), websocket.rs 의 명시 provider.  provider 를 한 곳에서 만들어 쓴다
   (경로마다 따로 고르면 하나가 ring 으로 남는다).  기본 키 교환 그룹 목록에 X25519MLKEM768 이 먼저 오게
2  고전 그룹으로 떨어지는 것은 허용 — 상대 서버가 PQ 를 모르면 X25519 로 붙어야 한다(강제 아님)
3  ring 직접 의존(drafts.rs 난수 등)은 TLS 가 아니므로 이 작업에서 옮기지 않아도 된다.  남기면 남긴 이유를 보고
4  빌드: aws-lc-rs 는 Windows 에서 CMake/NASM 이 필요할 수 있다 — 필요 도구와 빌드 시간 변화를 보고.
   막히면 우회하지 말고 멈춰서 보고
```

완료 기준:

```txt
- 실측: 클라이언트 코어가 designbusan.ai.kr 에 붙을 때 협상된 그룹이 X25519MLKEM768
  (rustls 의 협상 결과를 테스트·로그로 확인 — 추정 말고 값으로)
- 같은 코어가 PQ 를 모르는 서버(X25519 만 제시)에도 붙는다
- JMAP(Stalwart) · WordPress REST · AP 읽기 · push 가 회귀 없음
- 인증서 검증은 그대로 platform-verifier — provider 교체가 검증기를 바꾸지 않음을 확인
```

## Like 버튼 (2026-12-07, 첫 쓰기 버튼)

상태는 CMS 원장에 묻고, 행위는 Outbox로 보낸다. AP에는 "다른 기기에서 누른 내 Like가 아직 유효한가,
어느 IRI로 취소하나"를 묻는 경로가 없어서, WordPress REST 보조 설계가 여기서 결정적이다.

```txt
상태   ap_like_state → GET {wp-json}/axismundi/activitypub/activities?context=edit&origin=local&type=Like
       &status=active&object=<IRI>  → actor.id 가 내 Actor 인 plain Like(reaction 없음)의 id
       Actor 필터(actor=UUID)는 안 씀: IRI에서 UUID를 추측하지 않는다.
       Actor IRI origin ≠ 이 연결의 WordPress origin 이면 묻지 않는다(다른 서버의 "없음"이
       Actor별 공유 기록을 덮어쓴 버그를 실창에서 잡음).
       물을 수 없으면(WP 없음·namespace 없음·실패) 이 클라이언트 기록 = "unknown"(안 누름 아님).
행위   ap_like → Actor outbox 에 Like / Undo(Like IRI), Idempotency-Key 는 결과 모름 동안 유지
       제출 뒤 원장을 다시 묻는다: 재시도의 200 + Location 은 "처음 돌려준 Activity"라 다른 기기가
       이미 Undo 했을 수 있다.
숫자   likes.totalItems 를 다시 읽어 교체(더하지 않음)
서버   같은 Actor+type+object 유효 기록 재사용(웹 Like API와 같은 lock), 재사용 응답도 키 기억(DB v18)
```

실측(designbusan, 김지운, dev.5 배포 후): 웹에서 누른 `77c65504…` Like 가 클라 기록 없이 Liked+IRI 로 표시,
로컬 글 `8f749a30…` Like → 웹 경로 Like 가 같은 Activity 반환(행 1개) → 클라 Unlike → Like undone·Undo 1개.
배치(2026-12-08): 카드·단건 상세 공용 `app-ap-object-reactions` — `12 replies · 20 likes · 3 shares` 는 목록
다이얼로그를 여는 텍스트 버튼(숫자 모르면 이름만, 0 으로 안 씀), `♡ Like / ♥ Liked` 는 토글. 하트 옆에 숫자를 두지
않는 이유: 버튼은 내 서버 원장, 숫자는 글 서버의 totalItems 라 원격은 늦게 바뀌거나 안 바뀐다.
실창(Proxy test, Note B 상세 클릭): Likes 숫자 클릭 → 다이얼로그만 열림(원장 행 변화 없음) → Like → ♥ Liked·"1 like"
(fresh 재조회) → Unlike → Like·"0 likes", 원장 Like undone + Undo 1. wp_posts 글의 likes 경로는 별건(서버 호환 계층).

## 검증

```txt
cargo test (core · src-tauri) · node --test "gui/src/**/*.spec.ts"
실창   wp-env: 세션 → Actor 목록 → 내 Actor outbox·followers 페이지 넘기기 · 익명 보기와 차이(첫 측정과 같은지)
       designbusan: 읽기만.  원격 Actor(Mastodon 등) URI 하나 익명 읽기 — 401/403 이면 "서명 필요"로 보이는지
       개발 창은 소유자 창이다 — 닫거나 재시작하지 않고, 재빌드가 필요하면 먼저 묻는다
```
