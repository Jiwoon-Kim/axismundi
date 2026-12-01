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
