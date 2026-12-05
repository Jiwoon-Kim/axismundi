# Brief — Activity 컬렉션 피드 (inbox · outbox · sharedInbox)

> 상태: 넘김 (2026-12-05, Codex 리뷰 반영). 분담: **서버(S)·Rust core(R) = Codex, GUI(G) = Opus.**
> 선행: [BRIEF-AP-READER.md](BRIEF-AP-READER.md)(Actor 목록 슬라이스, 완료 b2b8daf·1ca4f84),
> 서버 짝 OP `docs/BRIEF-COLLECTION-PROPERTIES.md` "다음 슬라이스". 이 문서가 그 슬라이스의 작업 지시다.

## 출발점 (측정 2026-12-05, 스테이징 designbusan)

```txt
sharedInbox   Activity payload. 임베드 object → URI (Activities inbox.php:98-105, 5ea049c)
              단, id 없는 임베드: 단일이면 ""(빈 문자열), 목록이면 array_filter 로 빠짐   ← 고칠 것
개인 inbox    payload 통째, blind 주소만 제거 (inbox.php:182)
outbox        wp-env 동일 fixture로 8bd441e와 비교: 첫 페이지 20건, 순서·next 동일.
              이전 object: 배열/임베드 2, URI 18. 변경 후: 배열 1(미식별 값 보존), URI 19.
항목 @context 항목마다 보낸 서버의 @context 가 붙어 있다(Mastodon·Bridgy 등)
클라 4a       항목에 @context 가 있다는 이유로 멤버를 통째로 버렸다 → 0ebc0dc 에서 고침. R1(reader::member)은 원래 받음
실측          sharedInbox 1쪽 = 20건(Create·Announce, 서버 순서 그대로), 내 Actor inbox 1쪽 = 2건
```

## 원칙 (다시 열지 않는다)

- **렌더에 쓰지 않는 것 ≠ 거르는 것**(소유자, 2026-12-05). 항목의 `@context` 는 그 항목을 해석하는 데만 쓴다.
  해석할 수 없어도 멤버십은 남는다 — 빼지 않고 "읽을 수 없음"으로 보인다. 서버도 같다: 줄이는 건 표현이지 멤버가 아니다.
- **Activity 행 = 받은 사건, 콘텐츠 카드 = 대상 Object 의 현재 모습.** 행은 type · actor · published · 대상 참조.
  카드는 대상 Object 를 id 로 조회한 결과(원문, 서버 생명주기 반영 — Delete 면 Tombstone). Update 의 원장 사본을 카드
  본문으로 쓰지 않는다. 원본 Activity 는 행을 열어 단건 GET 으로 본다.
- **서버 변경 전에도 읽힌다.** 원격 서버(Mastodon outbox 등)가 임베드를 그대로 보내도 같은 화면이 나와야 한다.
  서버 정리는 요청 수와 신선도를 위한 것이지 읽기의 전제가 아니다.
- 단건 Activity GET 과 `bto`·`bcc` 정책은 그대로.
- 정체성 = id(앞 슬라이스 원칙 그대로). 대상 Object 를 핸들·URL 로 합치지 않는다.

## 완료 기준 0 — 서버 변경 없이 sharedInbox 1쪽을 읽는다 (충족, 0ebc0dc)

현재 서버 응답 그대로: 4a 화면 `view.items` = 원문 `orderedItems` id 순서 일치(20/20), `ap_collection_page` 멤버 20 개
(embedded Create/Announce, `next` 있음), 내 Actor inbox 1쪽 2/2. 이후 단계가 이 기준을 깨면 안 된다.

## S — 서버 (Codex)

itemProperties **없을 때**의 기본 표현을 세 Activity 컬렉션에 같은 규칙으로 맞춘다.

```txt
멤버        Activity 자신은 남긴다(id · type · actor · published · to/cc, blind 주소 제거 그대로)
object      id 있는 임베드 → 그 id(URI).  이미 URI 면 그대로
            id 없는 임베드 → 컬렉션에 따라 다르다(아래 "id 없는 임베드"). 어느 쪽이든 빈 문자열 금지
범위        첫 슬라이스는 object 만.  target · origin · result · instrument 는 기록만
@context    항목 것을 그대로 둔다(클라가 처리).  페이지로 끌어올리지 않는다 — 원격 용어가 섞인다
단건 GET    바이트 그대로(원문, 권한 판정, bto/bcc 제거) — 감사로 고정
```

- 개인 inbox 도 같은 규칙: 소유자에게 비공개 Object 를 보여도 되는 건 맞지만, 원장 사본은 낡는다(Update 이후). 카드는
  어차피 id 로 다시 읽으므로 사본을 실을 이유가 없다.
- 공개 sharedInbox 의 기존 판정 유지: 공개 Activity 가 감싼 비공개 Create 는 URI 로만(5ea049c 감사 유지).

### id 없는 임베드 (Codex 리뷰 반영, 2026-12-05 확정)

보존한다. 다만 **보존 ≠ sharedInbox 에 공개.**

```txt
개인 inbox · outbox   요청자에게 이미 허용된 표현에서 출발.  독립적으로 조회할 수 있는 object(id 있음) → URI
                      id 없는 임베드 → 남긴다.  그 Activity 안에서만 볼 수 있는 값이라 따로 읽을 길이 없다
공개 sharedInbox      바깥 Activity 가 공개라는 이유만으로 안쪽 임베드를 공개로 보지 않는다
                      지금까지 생략하던 id 없는 임베드를 새로 내보내면 공개 범위가 넓어진다
                      → 안쪽 값도 공개해도 된다는 근거가 없으면 object 속성만 생략. Activity 행은 남긴다
                      지금의 ""(빈 문자열)·목록 탈락은 둘 다 고친다: 단일 = object 생략, 목록 = id 있는 것만 URI 로 남기고
                      id 없는 원소는 생략(목록이 비면 object 생략)
```

### S 수용 기준

- 세 컬렉션: 멤버 수·순서·페이지 커서가 바뀌기 전과 같다
- id 있는 object → URI. id 없는 임베드 → 빈 문자열·탈락 없음(미결 1 의 표현대로)
- 개인 inbox·outbox: id 없는 임베드가 그대로 남는다. sharedInbox: 같은 Activity 에서 object 가 생략되고 행은 남는다
- blind 주소 0, 단건 Activity GET 바이트 불변
- outbox 현재 표현을 출발점 표에 채운다(측정 → 이 문서 갱신)

## R — Rust core (Codex)

- **Activity 멤버 뷰.** R1 `ItemView` 의 `actor` · `object` · `published` 를 Activity 행에 맞게 굳힌다.
  `object` 는 `Reference { id }` | `Embedded { view, identified }` | 없음. 지금 `object: String` 하나로는 id 없는 임베드를
  표현 못 한다. `identified = false`(id 없는 임베드)는 **수신 당시 값**이다 — 현재 Object 로 승격·캐시하지 않고, 같은 id 로
  다시 읽을 수도 없다. id 있는 임베드(원격 서버가 보낸 사본)는 카드를 그릴 때 id 로 다시 읽는다.
- **대상 Object 채우기.** `ap_resolve_identities` 와 같은 길(proxy, 동시 4, 호출당 40, 같은 키 진행 중 공유, 성공만 캐시)로
  Object 를 읽는 명령. 결과 = `Available { id, view }` | `Tombstone { id, deleted? }` | `Unavailable { id, status }` —
  Tombstone(410·Tombstone 본문)은 실패와 구분한다. 이름은 Codex 가 정하되 Actor 전용 명령에 섞지 않는다.
- 행의 actor 는 기존 `ap_resolve_identities` 로.
- **요청 예산.** 한 쪽(20 Activity) = 페이지 1 + actor ≤20 + object ≤20, 중복 id 1 회. WordPress.com 이 연속 요청에 429 를
  냈다(2026-12-05 실측) — `Retry-After` 를 지키고 실패는 기억하지 않는다.
- fixture: Create(object URI) · Announce(원격 임베드) · Update · Delete · id 없는 임베드 · 항목별 @context · 해석 불가
  @context(멤버 유지, 뷰 없음).

### GUI 연결 계약

- `ap_collection_page`: 해석 불가 멤버도 기존 위치에 `{form: "unreadable"}`로 남긴다.
- `ItemView.actor`: 해석한 Actor ID 배열 또는 `null`. `ItemView.object`: `reference {id}`,
  `embedded {view, identified}`, `list {items}`, `unreadable` 또는 `null`. 복수 값은 입력 순서로 전달한다.
- `ap_resolve_objects(connectionId, viewer, ids, locales?, fresh?)`: 중복 ID를 한 번만 읽고 처음 나타난 순서로 반환한다.
  결과 `state`는 `available {id, view}`, `tombstone {id, deleted}`, `unavailable {id, status}`.
  Actor와 Object는 같은 연결·조회 주체의 proxy 캐시와 동시 요청 한도를 공유한다.
- 캐시 수명:
  - 진행 중인 같은 ID 요청은 언제나 하나로 합친다.
  - 끝난 성공 응답은 60초 동안만 다시 쓴다(`PROXY_READ_REUSE`). 글이 수정·삭제되거나 공개 범위가 줄어든 것을
    새로고침에서 보여야 하기 때문이다.
  - 피드의 명시적 새로고침은 `fresh: true`로 끝난 응답을 건너뛴다. `ap_resolve_identities`도 같다.
- `429`를 받으면 자동 재시도하지 않는다. `Retry-After` 동안 원격 서버의 제한(`ax_op_proxy_rate_limited`)은
  대상 오리진의 proxy 요청만, 연결 서버 자체의 제한은 그 연결의 모든 proxy 요청을 보류한다.
  보류된 요청은 `unavailable {status: 429}`로 반환하며 실패 결과는 캐시에 넣지 않는다.

## G — GUI (Opus)

- **레이아웃**: Activity 컬렉션 = M3 [feed](https://m3.material.io/foundations/layout/canonical-examples/feed) 한 열.
  Actor 컬렉션은 지금의 list-detail 그대로. 같은 Layout ⊥ Profile ⊥ Renderer 층(앞 브리프).
- **행**: 타입 아이콘(Create · Announce · Like · Update · Delete · Follow · Accept · Undo, 모르는 타입은 이름 그대로) ·
  actor 이름·핸들 · 시각 · 대상 카드.
- **카드 상태**: 읽는 중 · 본문(기존 sanitize 렌더러, 이미지는 `read_ap_image`) · 삭제됨(Tombstone) · 읽을 수 없음(상태
  코드) · 대상 없음(sharedInbox 가 object 를 생략한 경우 포함). id 없는 임베드는 별도 표시 "수신 당시 내용" — 현재 Object
  처럼 다루지 않는다(열 상세도 없다). 행을 누르면 Activity 원문(단건 GET + Raw), 카드를 누르면 Object 상세.
- **다른 Actor 보기**(소유자, 2026-12-05): 행의 actor 나 멘션으로 Mastodon Actor·우리 서버의 다른 Actor 를 열면
  프로필 헤더 + **그 Actor 가 실제로 광고한 컬렉션만** 탭으로. 내 Actor 는 drawer 로 다니고, 남의 Actor 는 탭으로 다닌다.
  - 내 drawer 와 활동 Actor(acting Actor)는 그대로 둔다. 남의 Actor 를 연다고 보기·쓰기 주체가 바뀌지 않는다.
  - 읽기는 **현재 연결에서 선택한 조회 주체**(내 Actor 의 proxy)로 계속한다. 상대 Actor 문서의 `proxyUrl`·`endpoints` 는
    쓰지 않는다 — 그건 그 Actor 소유자의 클라이언트용이다.
  탐색 상태(현재 리소스 · 히스토리 · 보기 방식)는 앞 브리프대로 한 객체.
- 다음 페이지: Actor 목록과 같은 규칙(무한 스크롤 = 버튼 = 같은 `next`).

### G 완료 조건

- 스테이징 sharedInbox·내 inbox 를 feed 로 본다: 행 순서 = 서버 순서, 카드 상태 다섯 가지가 각각 보인다
- 원격 임베드(서버 변경 전 응답)와 URI(서버 변경 후 응답) 둘 다 같은 화면
- 행 → Activity 원문, 카드 → Object 상세, actor → 그 Actor 의 헤더 + 탭 → 뒤로
- 스크린샷(feed, Tombstone 카드, 다른 Actor 탭). 개발 창 규칙(떠 있는 창에 CDP, 재시작은 먼저 묻기)

## 하지 않음

Like · Announce · Reply 보내기 · 홈 타임라인 Query · 알림 · Activity 컬렉션의 `itemProperties`(중첩 선택은 이 슬라이스를
본 뒤) · 탭·분할 창 · 사용자 레이아웃 편집

## 미결 (소유자)

1. ~~id 없는 임베드의 기본 표현~~ — 확정(위 "id 없는 임베드"): 개인 inbox·outbox 는 보존, 공개 sharedInbox 는 근거 없으면
   object 생략·행 유지.
2. **drawer 의 엔드포인트 자동 감지 범위**(소유자: "모든 엔드포인트 감지해서 띄우는 게 맞아 보이지만 나중에 정함").
   지금은 inbox · outbox · following · followers · liked · sharedInbox 고정.
3. 처음 열 때의 기본 탭(Inbox 피드가 생기면 다시 정함).
