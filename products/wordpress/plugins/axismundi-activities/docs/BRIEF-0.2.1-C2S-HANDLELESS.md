# Brief — 0.2.1-dev: C2S 읽기 · handle 없는 Actor · proxyUrl

2026-12-01. 대상 플러그인: Activities · Object Projections(0.2.1-dev 로 올림) · Actors · Bridge,
그리고 클라이언트(`products/axismundi-client`). 구현은 Codex, 검토·검증은 Opus.
**스테이징은 이 브리프의 로컬 검증이 끝날 때까지 건드리지 않는다.**

## 왜

스테이징 0.2.0 에서 C2S 로 Note · Create(Note) · Like 를 보냈다(2026-12-01, 서버 안
`rest_do_request`). 제출은 모두 201 이었고 원격 배달은 0 이었다. 그런데 작성자가 자기 Activity·Object
를 읽지 못했고(404), 소유자가 `liked` 를 읽지 못했다(403). 같은 결과를 새로 만든 wp-env 에서
재현했다. 같은 날 소유자가 User↔Actor 를 느슨하게 결합하기로 정했고, handle 은 발견용일 뿐이라고
정했다.

결정의 기록:

- Actors `docs/DESIGN-MULTI-ACCOUNT-OWNERSHIP.md` — "소유자 결정 (2026-12-01)"
- 이 디렉터리 `BRIEF-REMOTE-OBJECT-FETCH.md` — "0.2.1 개정" (proxyUrl 반환 모양)

## 묶음

### 1. C2S 읽기와 재제출

- 작성자·권한자의 비공개 Activity · Object · `liked` 읽기는 **proxyUrl 의 로컬 id 경로**로 연다
  (묶음 5). id URL 의 공개 GET 은 그대로 둔다. 익명·무권한은 지금처럼 막힌다.
- 지금 `objects?ids=&actor=` 는 Object 만 내주고 Activity 는 0 건이다(실측). proxyUrl 로컬 경로가
  Activity 와 컬렉션까지 덮는지 확인한다. 기존 batch 경로는 지우지 않는다.
- 같은 `Idempotency-Key` 재제출은 **200 과 같은 `Location`**. 지금 로컬 Object 제출
  (`axismundi_act_submit_local_object`)은 재전송 여부를 넘기지 않아 201 을 낸다. 행이 늘지 않는 것은
  이미 맞다.

### 2. 기본 프로필

- 기본 생성 Actor 의 `name` · `icon` · `summary` 를 WP 사용자명·표시 이름·Gravatar 에서 끌어오지
  않는다. 비어 있으면 속성 자체를 내보내지 않는다(`summary: ""` 도 내지 않는다).
- 사용자가 직접 설정한 `name` · `icon` · `summary` 는 유지한다.
- 근거: AVATAR-IDENTITY-BOUNDARY.md 는 이미 Gravatar 폴백 금지를 말하는데 Actor 문서에는 남아 있다
  (wp-env 실측, handle 유무와 무관).

### 3. 보내는 쪽 handle 게이트

`axismundi_actors_can_act_as()` 가 `is_handle_locked()` 를 요구해서(Actors `includes/acting-actor.php`)
handle 없는 Actor 는 Session accounts · outbox 권한 · 기본 acting Actor 에서 빠진다.
`is_handle_locked()` 호출은 테스트 제외 19 개 파일 29 곳이다.

1. **먼저 분류표를 낸다.** 곳마다 "발견용(유지)" / "활성화·권한 게이트(상태 검사로 교체)" /
   "판단 보류" 중 하나와 근거 한 줄. 교체는 표를 검토한 뒤에 한다.
2. handle 조건은 WebFinger 와 `/@handle`(그리고 그 `url`)에만 남긴다.
3. C2S 권한은 principal 과 Actor 의 관계와 Actor 상태로 판단한다. Actor 정체성은 `id` 다.

Calendar · Contacts · Forum · Note 의 호출처도 표에 넣는다. wp-env 에는 남아 있는 플러그인이다.

### 4. 받는 쪽 handle 필수 해제

`axismundi_actors_normalize_remote_actor_payload()`(Actors `includes/remote-discovery.php`)가
`preferredUsername` 이 없으면 `ax_actors_remote_username` 으로 거절한다. URI 조회 · 수신
Update(Actor) · 원격 moderators 읽기가 이 함수를 쓴다.

- `preferredUsername` 은 선택 값으로 저장한다. `id` · `type` · `inbox` · `outbox` 검증은 유지한다.
- **서명과 키 소유권 검증은 그대로다.** Actor 문서를 받아들이는 조건과 S2S 요청을 인증하는 조건은
  별개다.
- 다른 구현(Mastodon 등)이 handle 없는 Actor 를 받는지는 완료 기준이 아니다.

### 5. proxyUrl

`BRIEF-REMOTE-OBJECT-FETCH.md` "0.2.1 개정" 이 계약이다. 요약:

- `POST /wp-json/axismundi/activitypub/v1/proxy/{actor-uuid}`, form `id=` 하나. Actor 문서
  `endpoints.proxyUrl` 로 광고.
- 대상은 Actor · Activity · Object · Collection · CollectionPage. 로컬 id 는 네트워크 없이 로컬 판정.
- 본문은 받은 바이트 그대로(래핑·정화·재직렬화 없음). 헤더는 `Content-Type` 과
  `Cache-Control: private, no-store` 두 개로 시작한다. 출처 구분 헤더는 두지 않는다.
- 첫 구현은 아무것도 저장하지 않는다. Actor·Object 도 캐시에서 꺼내 주지 않는다.
  컬렉션은 요청한 Collection·Page 한 건만 반환한다.
- 판정은 상태와 본문을 함께 본다(BRIEF-REMOTE-OBJECT-FETCH.md 판정표): `2xx`+유효 AS2+`id` 일치는
  리소스, `410`+유효 `Tombstone`+`id` 일치는 삭제됨(문서), 그 밖의 401·403·404·410 은 상태 보존한 거부,
  `2xx` 인데 본문 불량·`id` 불일치는 `502`. 로컬 id 도 열람 권한을 먼저 확인하고, 권한 없는 요청에는
  삭제 사실을 알리지 않는다.
- 소유: 읽기 동작 OP, 서명 GET 전송 Bridge.

클라이언트 쪽: 연결된 Actor 문서의 `endpoints.proxyUrl` 을 읽어 Tauri 명령 하나로 호출한다
(경로 조립 금지, 받은 주소만). 클라이언트도 응답 `id` 를 따로 대조한다. Raw 보기는 받은 본문을
실행 불가능한 텍스트로, Visual 보기는 파싱 후 HTML 을 정화해 보인다. 외부 이미지 자동 로딩은
별개 정책이다. 직접 GET 이든 프록시든 같은 문서가 같은 뷰어에 들어간다. 일반 HTTP 오류 처리에
넘기기 전에 `410 + Tombstone` 만 따로 확인해 "삭제됨"으로 렌더한다.

### 6. sharedInbox 를 컬렉션 id 공간으로 (2026-12-02 소유자 결정)

- 광고 주소 `endpoints.sharedInbox` = `/wp-json/axismundi/activitypub/collections/{site-uuid}`. UUID 는 옵션
  `ax_ap_shared_inbox_uuid` 하나로 고정한다. 주인이 없는 사이트 컬렉션이라 `attributedTo` 를 넣지 않고,
  Actor 별 레지스트리 표(`ax_ap_collections`)에도 넣지 않는다.
- **POST 는 수신 경로다.** Bridge 가 서명을 검증하고 주소 지정과 팔로우 관계를 풀어 실제 로컬 수신
  Actor 의 inbox 멤버십을 기록한다. `Public + followers` 를 수신 조건으로 강제하지 않는다(발신 측이
  배달을 묶는 기준이지 수신 측 기준이 아니다. Mastodon 은 개별 수신자에게도 sharedInbox 를 쓴다고 알려져 있다 — 미실측).
- **GET 은 사이트 단위 공개 투영이다.** 공개 대상이고 로컬 inbox 멤버십이 하나 이상인 Activity 를
  Activity 당 한 번. 어느 경로로 들어왔는지(shared·Actor inbox POST·HTTP 없는 로컬 전달)는 포함 여부를
  정하지 않는다. 임베디드 객체는 URI 로 바꾸고 blind 필드는 어느 깊이에서도 내지 않는다.
- Actor inbox GET 은 그 Actor 의 멤버십이다. 비공개 로컬→로컬 Activity 는 수신자 inbox 에 나오고
  sharedInbox GET 에는 나오지 않는다.
- 옛 `/wp-json/axismundi/activitypub/inbox` 는 POST·GET 모두 같은 처리기로 남긴다(별칭). 리다이렉트하지
  않는다 — 서명 대상 경로가 바뀐다. 제거 시점은 별도 결정이며, 옛 주소로 오는 POST 가 실측으로
  끊긴 뒤를 권한다.

### 7. 참조 자리의 임베드 해석 (소유자 교정 2026-12-05, 0.2.1-dev.1 배포 전)

C2S 로 `actor`·`object`·`target` 을 임베드 객체로 보내는 것은 허용된다(AS2 Core 예제 2). 서버는 **거부하지
않고 해석한다** — 참조 자리에서 IRI 하나를 꺼내 판정에 쓰고, 나머지 속성은 저장할 때 버려도 된다.
클라이언트 Composer 는 참조를 기본으로 보내지만 임베드를 막지 않으므로, 서버가 이걸 이해하는지 확인한 뒤
한 번만 배포한다.

참조 자리에서 IRI 를 꺼내는 규칙(헬퍼 하나로, 자리마다 따로 쓰지 않는다):

```txt
문자열          → 그 값
객체 + id       → id          (Object 임베드)
객체 + href     → href        (Link — Link 와 Object 는 서로소, §4.2)
그 밖(배열·빈 값·둘 다 없음) → 지금과 같은 오류
```

- **권위는 꺼낸 IRI 뿐이다.** 임베드된 Actor 의 `inbox`·`publicKey`·`name` 등은 권한 근거로 쓰지 않는다.
- `actor` 는 꺼낸 IRI 를 outbox Actor 와 `hash_equals` 로 대조 — 다르면 지금처럼 403.
- **새 문서 자리는 축소하지 않는다.** `Create.object` 가 임베드 객체면 새로 만들 문서이므로 그대로 검증한다
  (지금 `axismundi_act_submit_local_object` 경로). 디스패처(`c2s-outbox.php` 의 `is_string( $payload['object'] )`
  분기)가 "참조형 Create" 와 "새 문서 Create" 를 가르는 기준은 바꾸지 않는다.

손볼 곳(2026-12-05 코드 기준):

```txt
includes/c2s-outbox.php     Like/Undo 경로   actor 문자열 강제(:85), object 문자열 강제(:88) — Like.object, Undo.object(임베드 Like 의 id)
includes/c2s-outbox.php     axismundi_act_submit_referenced_create   actor 문자열 강제(:122)
includes/c2s-local-object.php  axismundi_act_submit_local_object     actor 비교(:18) — Create·Update·Delete 의 actor
```

같은 패턴이 `featured.php`·`moderators.php`(Add/Remove 의 `target`·`object`)에도 있다. 이번 범위에 넣을지는
구현자가 판단해 보고한다 — 넣지 않으면 이유를 적는다.

저장되는 Activity 는 지금과 같은 모양(참조 IRI)이어야 한다 — 임베드로 보냈다고 원장 payload 에 임베드가 남지 않는다.
Idempotency 재생 비교(`axismundi_act_outbox_same_intent`)가 "같은 IRI 를 문자열로 / 임베드로" 보낸 두 요청을
같은 의도로 보는지 확인하고 결과를 보고한다.

완료 기준(wp-env):

```txt
- actor 를 {"id": outbox Actor, "type":"Person", "inbox": 엉뚱한 값} 으로 보낸 Create(Note) → 201, 원장 actor = IRI
- 같은 모양에 다른 Actor id → 403
- Like.object 를 {"id": 대상, "type":"Note"} 로 → 201 · Link {"type":"Link","href": 대상} 로 → 201
- Undo.object 를 임베드 Like({"id": 그 Like}) 로 → 201
- 문자열 IRI 로 보내던 기존 요청 전부 회귀 없음, 관련 감사 통과
- 클라이언트 Composer 로 actor 를 임베드한 Note 를 실제로 제출해 왕복
```

### 8. Actors 원격 조회의 서명 GET — WebFinger 는 제외 (소유자 2026-12-05)

왜: 스테이징 관리 화면 Remote Actors 의 새로고침(`mastodon.social/users/thaumiel999`)이 "unexpected status".
스테이징 서버에서 같은 요청을 재현한 결과(2026-12-05):

```txt
WebFinger  acct:thaumiel999@mastodon.social          → 200 application/jrd+json  (서명 없음)
Actor      https://mastodon.social/users/thaumiel999 → 401 {"error":"Request not signed"}  (다른 사용자도 401)
```

mastodon.social 은 서명 없는 AS2 GET 을 막는다. `axismundi_actors_remote_get_json()`(`remote-discovery.php`)은
서명 없는 `wp_safe_remote_get` 하나이고 서명을 끼울 자리가 없다.

경계 — 무엇에 서명하고 무엇에 안 하나:

```txt
서명 안 함   WebFinger(RFC 7033) · host-meta · NodeInfo
             공개 발견 프로토콜이다(WebFinger 는 CORS 가 MUST).  AP 에 묶지 않는다는 결정과 같은 선 —
             서명은 AP transport(Bridge)의 몫이고, 발견에 서명하면 "누가 찾았는지"만 상대에게 알린다
서명 함      Actor 문서 GET 하나
이번에 안 함 featured·moderators 컬렉션과 그 항목 — Actor 가 가리키는 별개의 Collection·Object 다(아래)
```

호출부(2026-12-05 기준): 서명 대상 = `remote-discovery.php:361`(Actor 문서) 하나.
제외 = `remote-discovery.php:62·407`(WebFinger), `instances.php:27·50`(NodeInfo).
범위 밖 = `featured.php:143·163`, `moderators.php:187·204` — 지금처럼 서명 없이 둔다.

**Actor 와 컬렉션은 다른 객체다(소유자 교정 2026-12-05).** featured·moderators 는 Actor 문서 안에 있지 않고
Actor 가 IRI 로 가리키는 Collection 이며, 그 항목은 Object(고정 글) 또는 Actor 다. 같은 원격 GET 함수를 쓴다는
이유로 Actor 의 규칙을 붙이지 않는다. 이들의 서명 조회는 Object 조회 규칙(BRIEF-REMOTE-OBJECT-FETCH — 명시한
Actor 명의, 결과는 그 Actor 에 대한 것)을 따를 별도 작업이다.

방법 — proxyUrl 을 거치지 않고 proxyUrl 이 쓰는 서명 장치를 같이 쓴다:

- proxyUrl 은 클라이언트용 C2S 엔드포인트다(principal 인증 → `can_act_as`). 서버가 자기 REST 를 다시 부르지 않는다.
- OP 의 `axismundi_op_proxy_request_args` 와 같은 모양의 필터를 Actors 쪽에 하나 둔다 — `($args, ?Axismundi_Actor $signer, $url)`.
  Bridge 가 기존 `axismundi_activitypub_bridge_proxy_request_args`(`transport.php:363`) 로 여기에도 건다.
  Actors 는 개인키를 읽지 않는다(OP 와 같은 원칙). Bridge 가 없으면 서명 없이 나가고 지금처럼 실패를 보인다.
- 필터는 AS2 GET 에만 적용한다. 원격 GET 함수가 "이 요청은 발견이다 / AS2 문서다" 를 호출부에서 명시받게 하고,
  media type 으로 추측하지 않는다(WebFinger 도 `application/json` 을 받는다).

서명 명의 — 추측하지 않는다(BRIEF-REMOTE-OBJECT-FETCH 의 원칙, site Actor 추측 금지):

```txt
관리 화면 새로고침·조회   그 관리자의 acting Actor(axismundi_actors_acting_actor) 중 can_act_as 가 참인 것
                          없으면 서명 없이 — 401 을 그대로 보이고 "서명할 Actor 가 없음"을 알 수 있게
cron·백그라운드 동기화    명시된 명의가 없으면 서명하지 않는다(지금 동작 유지).  필요하면 별도 결정으로
```

- **캐시는 나누지 않는다(소유자 2026-12-05).** Actor 문서는 서명해서 받아도 공개 표현이다 — AUTHORIZED_FETCH 의
  서명은 접근 허용 여부를 정할 뿐 요청자별로 다른 문서를 주는 장치가 아니고, Actor 문서는 키 검증을 위해 누구나
  읽어야 하는 문서다(공식 플러그인도 서명 조회한 Actor 를 사이트 공용 캐시에 둔다). 그래서 Actor 문서는 서명 여부와
  무관하게 같은 캐시에 쓴다. "A 의 서명으로 받은 200 은 A 에 대한 결과"(BRIEF-REMOTE-OBJECT-FETCH)는
  **Object** 의 규칙이고, 이번 범위에 Object 는 없다.
- 에러 메시지는 상태 코드를 구분해서 보인다(401/403 은 "원격이 서명을 요구함"으로) — 지금의 "unexpected status" 는 원인을 숨긴다.

완료 기준:

```txt
- wp-env 감사: Actor 문서 GET 에는 필터가 불리고 WebFinger·NodeInfo·featured·moderators 에는 불리지 않는다(필터 호출 기록으로)
- 서명 명의가 없을 때 서명 헤더 없음, 있을 때 Bridge 가 key_id 를 채운다
- 스테이징 실측(소유자 승인 후 배포): 같은 새로고침이 mastodon.social Actor 를 200 으로 갱신
```

### 9. 이미 아는 id 의 다른 내용 — 거절하지 말고 받았다고만 답한다 (소유자 2026-12-05)

실측(스테이징 inbox 진단 `axismundi_activitypub_bridge_inbox_diagnostics`, 2026-12-04 17:53–18:19 UTC):

```txt
Accept  https://mastodon.social/users/thaumiel999#accepts/follows/        ← 끝 번호가 비어 있다
        6회 재시도, 매번 ax_act_identity_conflict.  같은 id 가 2026-07-19 행 125(옛 Follow 의 Accept)로 이미 있음
Undo    https://misskey.io/follows/a3so37xb4zl80o1w/ae47ijm50oyg0w9h/undo  ← follows/{팔로워}/{대상} 이라 쌍마다 재사용
        6회 재시도, 매번 ax_act_identity_conflict.  행 126(2026-07-19)과 충돌
```

결정: **id 는 고유해야 한다. 재사용은 상대 구현의 잘못이고, 우리는 그걸 받아 주려고 원장을 바꾸지 않는다.**

- 원장 규칙(`repository.php:1494` — 같은 URI 는 같은 불변 payload)은 그대로 둔다. 원격 id 를 별도 행·합성 키로 남기지 않는다.
- 바꾸는 것은 **응답**이다. 지금은 `ax_act_identity_conflict` 가 inbox 에서 `ax_bridge_inbox_store` **503** 으로 나간다
  (`actor-inbox.php:223`) — "일시적 장애"라 상대가 계속 재시도한다. 이미 아는 id 면 **2xx 로 "받았다"** 고 답하고
  원장에는 아무것도 쓰지 않는다. 같은 payload 의 재전송(이미 지금 성공 경로)과 같은 바깥 결과다.
- 진단 기록에는 지금처럼 `ax_act_identity_conflict` 로 남긴다 — 무엇을 버렸는지 알 수 있게.
- Actor inbox·sharedInbox·옛 별칭 경로 모두 같은 규칙. 다른 저장 실패(진짜 DB 오류)는 503 그대로.

받아들이는 결과(추론으로 메우지 않는다): 버린 Accept 의 의미는 반영되지 않는다. 위 사례에서 우리 → Mastodon
Follow 는 계속 pending 이고, Mastodon 쪽은 수락했다고 안다. 이 불일치는 상대 버그의 결과로 둔다.

**id 로 다시 조회해 복구하지 않는다(소유자 2026-12-05).** 재사용되는 id 는 역참조로도 내용을 증명하지 못한다:

```txt
Mastodon  …/users/thaumiel999#accepts/follows/   fragment id — GET 은 # 뒤를 보내지 않아 Actor 문서가 온다.
                                                   Accept 의 object 가 우리 Actor 의 Follow 인지 나오지 않는다
Misskey   follows/{팔로워}/{대상}                   쌍마다 재사용 — 무엇이 오든 지금의 Follow 인지 7월의 것인지 가를 수 없다
```

그러니 "충돌하면 id 를 fetch 해서 검증 후 반영" 같은 대체 경로를 만들지 않는다. 증명되지 않는 것을 우리 Actor 의
relation 전이로 쓰지 않는다.

완료 기준(wp-env):

```txt
- 같은 id · 다른 payload 의 inbound Activity → 2xx, 원장 행 수 변화 없음, 진단에 identity_conflict
- 같은 id · 같은 payload → 지금과 같은 성공
- 원장 쓰기 실패를 강제로 일으키면 → 여전히 503
```

## 검증 — wp-env

`products/wordpress/plugins/axismundi-*` 를 마운트한 wp-env(2026-12-01 새로 만듦, 컷오버 후와 같은
id 공간). 사용자 1 의 Person 은 handle `tester`, 사용자 2(`nohandle`)의 Person 은 handle 없음.

시작점으로 쓸 수 있는 일회성 스크립트(저장소 밖, `C:/Users/thaum/dev/notes/`):
`c2s-contract.php <user-id>` · `activate.php`. 감사로 옮길 때는 기존 `tools/wp-env/run_audits.py`
체계를 따른다. 둘 다 서버 안 `rest_do_request` 라 HTTP 전송과 앱 비밀번호 인증은 검증하지 않는다 —
그 부분은 HTTP 감사로 따로 둔다.

완료 기준:

- handle 없는 Actor 가 Session accounts 에 나오고, `collections/{uuid}` outbox 로 Note · Create · Like
  를 제출하고, proxyUrl 로컬 경로로 자기 Activity · Object 를 읽는다.
- 재제출: 200, 같은 `Location`, 행 증가 0.
- proxyUrl: 권한 없는 principal 403, 익명 401, 응답 본문 바이트 == 원본 바이트, 어떤 타입이든
  응답 뒤 캐시·원장 행 증가 0, 원본 거부 상태 보존, id 불일치 실패, 사설 주소 차단,
  삭제된 로컬 Object 는 권한 있는 요청에 410 + Tombstone 본문(id 일치)으로, 권한 없는 요청에는
  삭제 전과 같은 거부로 돌아옴.
- 수신 fixture: `preferredUsername` 없는 Actor 문서의 URI 조회·저장, 정당하게 서명된 Update(Actor)
  반영, 서명이 틀린 것은 여전히 거절.
- 변이: 각 게이트를 되돌리면 해당 단정이 실패하는지 확인한다.

## 최종 실측 — 로컬 검증이 끝난 뒤, 소유자 승인 후

1. 스테이징에 0.2.1-dev 배포(wp.org 아님).
2. SSH 에서 `kimjiwoon96` 으로 handle 없는 Person 하나 생성 —
   `axismundi_actors_create_account()`, 그 실행에서만 `axismundi_actors_account_creation_enabled` 필터를
   켠다. 관리 화면 `axismundi-add-local-actor` 는 쓰지 않는다(고칠 곳이 있어 다음 묶음).
3. **클라이언트 → wp-env proxyUrl → 스테이징의 그 Actor.** 프록시가 200 을 주고, 응답 `id` 가 요청한
   스테이징 Actor URI 와 정확히 같고, `preferredUsername` · `url` 이 없어도 클라이언트가 Actor 로 읽으면
   통과. 직접 GET 으로 우회한 결과는 세지 않는다. 스테이징은 읽기만 한다.

## 범위 밖

- 모든 User 의 Actor 자동 생성(`user_register`) · 기존 User 백필 · 마지막 Actor 삭제 방지 ·
  `get_for_user()` 호출처 이관 · `axismundi-add-local-actor` 화면 수정. 다음 묶음.
- `url = id` 저장(`c2s-local-object.php`). proxyUrl 로 본문을 읽을 수 있게 된 뒤 HTML 표현 유무를
  재고 결정한다.
- 조회 횟수 제한과 그 광고 형식.
- **감사 정리(소유자 방침 2026-12-02, 미착수)**: 코어 감사(Actors·OP·Activities·Bridge)는 코어와 공식
  ActivityPub 플러그인만 켠 상태에서 통과해야 한다. 바깥 플러그인 통합 감사는 그 플러그인의 `tests/`
  로 옮긴다. 2026-12-02 wp-env 전수 실행: 162 중 91 통과·71 실패, 대부분 환경·바깥 의존·계약 변경.
  - Note 의존(컷오프, 삭제): interaction-block · emoji-reactions-collection · replies-collection ·
    thread-edges · note-delivery · quote-delivery · inbox-handoff
  - Calendar·Contacts 의존(JMAP core 재구축, 삭제 또는 이후 이동): context-iris ·
    accounts-navigation(+http) · jscontact · actor-axis · principal-fixture-cleanup
  - Dialogs·Media Library 의존(해당 플러그인으로 이동): follow-modal-kses · media-library ·
    c2s-media-references
  - 섞인 것(바깥 부분만 분리): object-registry · c2s-outbox-http · repository ·
    collection-contracts(Forum)
  - 계약이 바뀐 감사(새 결정에 맞춰 갱신): texts · media(아바타 폴백) · account-ownership ·
    explicit-local-read · profile-routing 등. 고치기 전에 감사의 단정이 현행 결정과 맞는지부터
    대조한다(webfinger 를 회귀로 오판했다가 되돌린 사례, a3a7aec).
