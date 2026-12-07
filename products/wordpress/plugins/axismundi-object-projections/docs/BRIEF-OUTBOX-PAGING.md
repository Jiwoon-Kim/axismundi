# BRIEF: Actor Outbox 페이지 탐색 (`totalItems`·`last`·`prev`)

작성 2026-12-08. 클라이언트 Outbox 보기(Feed / Activity 전환)를 만들기 전에, 실제 Outbox 하나로 컬렉션 탐색
속성을 끝까지 검증하려고 정리했다. 별도 검증용 컬렉션은 만들지 않는다 — 실제 Outbox 가 `OrderedCollection` 이고,
인증 GET 과 인증 proxyUrl POST 두 경로로 같은 문서를 읽어 권한까지 같이 검증할 수 있다.

## 지금 (wp-env 실측, 2026-12-08)

Actor `e0588ceb-9bc0-483d-94c0-ca916a40fd38`(원장 52건)의 Outbox 를 익명 GET:

- 루트: `OrderedCollection` + `first` 만. `totalItems`·`last` 없음.
- `?page=1`: `partOf` + `orderedItems` 17건(공개분), `next` 없음(페이지 크기 50 > 17).
- `?page=2`·`?page=3`·`?page=9`: 모두 `id: …?page=1` 인 같은 문서. 코드상 `page` 는 번호가 아니라 플래그
  (`absint( $request['page'] ) > 0`)이고 위치는 `cursor` 가 정한다(`axismundi_op_actor_outbox_page_url`).

구현 위치: `axismundi-object-projections/includes/integrations/actors.php`
(`axismundi_op_actor_outbox_transform`, `axismundi_op_actor_collection_reader`), 원장 쪽
`axismundi-activities/includes/repository.php` `axismundi_act_get_public_outbox_page`.

## 요청

### 원칙 (소유자·Codex, 2026-12-08)

**최신순은 화면의 순서이고, 페이지 id 는 서버가 내준 범위의 식별자다.** 둘을 분리한다.

- **페이지 id 가 같으면 멤버 범위도 같다.** id 는 그대로인데 아이템이 바뀌는 건 버그다(캐시·Raw 재조회·
  양방향 탐색이 전부 이 가정 위에 있다).
- **루트는 움직인다.** 새 Activity 가 생기면 루트의 `first` 가 새 페이지 id 를 가리킨다. 새 활동 확인은 루트
  새로고침으로 충분하다.
- **페이지 범위는 움직이지 않는다.** 같은 조회 권한에서 새 Activity 가 생겨도 기존 페이지에 끼어들지 않고, 권한
  변경·삭제로 빠진 자리를 범위 밖 항목으로 채우지도 않는다. (원장은 inactive 도 남기므로 삭제는 대개 상태만 바뀐다.)
- 예외는 조회 주체별 필터 차이(같은 id 를 Actor 마다 다르게 거름)뿐.
- WordPress 글 목록식 최신순 `?page=N` 을 정식 id 로 쓰지 않는다 — 새 Activity 마다 모든 번호의 내용이 밀린다.
  지금의 커서 없는 `?page=1`(= 그때그때 최신 50건)도 같은 버그다.
- **커서 하나로는 부족하다.** `after=X` 만 들고 "X 보다 최신인 50개" 를 매번 다시 계산하면, 머리 쪽에서 새
  Activity 가 생길 때 같은 URL 의 내용이 바뀐다(특히 `prev`). 그래서 서버가 발행하는 모든 페이지 id 는
  **양쪽 경계**를 담는다.

- **페이지 id 는 불투명하다.** `from`·`to`·`cursor`·`?page=N`·난수 — 형식은 서버마다 다르고 우리 서버도 형식을
  약속하지 않는다. 클라이언트(우리 것 포함)는 페이지 id 를 만들거나, 고치거나, 번호를 역산하거나, query 를 보고
  루트를 추측하지 않는다. 응답이 준 `first`·`last`·`next`·`prev`·`partOf` 를 그대로 따라간다.

### 적용 범위: 한쪽 끝에만 붙는 컬렉션

양쪽 경계로 멤버 범위를 고정하는 건 **새 멤버가 한쪽 끝에만 붙는** 컬렉션(Outbox 처럼 Activity 가 쌓이기만 하는
것)에 맞는 전략이다. `Add`·`Move`·`Remove` 로 중간 삽입이나 재정렬이 되는 컬렉션(featured·moderators·사용자
컬렉션 등)에 가입 시각순을 강제하지 않는다 — 그런 컬렉션에서 예전 페이지의 멤버까지 보존해야 한다면 경계만으로는
부족하고 컬렉션 버전이나 스냅샷이 필요하다. 이번 범위 밖, 필요해질 때 따로 정한다.

### 필수

1. **루트 `totalItems`.** 조회 주체가 볼 수 있는 멤버 수 — 페이지 멤버를 거르는 같은 reader(소유자 / 수신자 /
   팔로워 / 공개)로 센다. 비공개 Activity 의 존재가 숫자로 새면 안 된다. 익명은 공개분 수.
   `type` 필터가 걸린 루트면 그 필터 안의 수.
2. **`first`·`last`·`next`·`prev` 모두 양쪽 경계를 담은 id.** 링크를 발행하는 시점에 서버가 그 페이지에 들어갈
   멤버를 정하고, 그 첫·마지막 멤버의 원장 위치를 id 에 박는다(예: `?page=1&from=<cursor>&to=<cursor>` — 이름·
   형식은 구현이 정함, URL 인코딩 규칙은 `axismundi_op_actor_outbox_page_url` 주석 그대로).
   - 그 id 를 다시 읽으면 경계 사이의 멤버만, 같은 reader 로 걸러서 돌려준다.
   - `first`: 루트를 읽은 시점의 최신 쪽 창. `last`: 가장 오래된 쪽 창.
   - `next`·`prev`: 이 페이지 경계 바로 바깥 창.
   - 바이트 예산 때문에 50 개를 못 채웠으면 **실제로 반환한 범위**가 경계다.
   - 앞에서 걸어온 창과 뒤에서 걸어온 창의 경계가 달라도 된다(고정 분할이 아니라 고정 창). 양방향 모두 같은 멤버
     순서를 재현하면 된다.
   - 옛 `first` 에 나중에 `prev` 가 생기게 하는 것은 필수 아님(새 활동은 루트 새로고침으로 본다).
3. **경계는 걸러진 집합에서.** 페이지의 50건과 `totalItems` 는 같은 reader 로 거른 집합 기준(필터 전 원장으로
   자르면 빈 페이지·중복이 생긴다). 마지막 페이지에는 `next` 없음, 경계 밖이 없으면 `prev` 없음.
4. **경계 없는 별칭 제거.** `?page=2` 처럼 경계 없이 번호만 든 요청은 400(또는 404). 커서 없는 `?page=1` 은 응답
   전에 경계를 박은 `first` id 로 리다이렉트(303)하거나 그 id 를 `id` 로 돌려준다 — 경계 없는 id 를 응답 `id` 로
   내지 않는다.

### 선택 (정확히 낼 수 있을 때만)

- `startIndex` (소유자 2026-12-08): `OrderedCollectionPage` 에만 있는 속성. 클라이언트 표의 절대 행 번호용.
  **같은 조회 범위·같은 시점의 전체 순서를 보장할 수 있을 때만** 낸다.
  - Outbox 에서는 **소유 Actor 자격이 확인된 읽기에만** 낸다 — 같은 Actor 의 인증 GET 과 proxyUrl POST 둘 다(두 경로
    결과 동일 계약 유지). 익명·다른 Actor 에게는 생략한다. 걸러진 집합의 번호는 권한·삭제 변화로 어긋나고, 원장
    위치를 주면 비공개 활동이 번호의 빈칸으로 드러난다.
  - 소유자는 원장 전체를 보므로 원장 순서 위치를 쓴다(inactive 포함 — 원장이 남기는 그대로).
  - 페이지 멤버 범위 고정과 번호 고정은 별개다. 번호도 고정하려면 **기준 시점을 id 에 담는다**: 숫자 자체가 아니라
    루트를 읽은 시점의 머리 경계(snapshot anchor)를 페이지 id 에 싣고, 읽을 때 "anchor 부터 이 페이지 시작까지"
    를 센다. 새 활동이 앞에 붙어도 번호가 밀리지 않고, URL 에 번호가 박혀 남에게 공유되는 일도 없다. 다른 Actor 가
    같은 id 를 읽어도 생략.
  - 단서: anchor 는 "새 활동" 만 막는다. 경계 안의 기존 행이 삭제되거나 조회 범위가 달라지면 다시 센 값은 바뀔 수
    있다 — anchor 만으로 "같은 id 면 항상 같은 번호" 를 보장한다고 하지 않는다. 재현할 수 없으면 생략한다.
  - 그 보장이 없으면 소유자에게도 생략. 오래된 쪽부터 세는 변형은 AS2 의미(첫 항목 0)와 어긋나 쓰지 않는다.
  - 클라이언트는 `startIndex` 가 없으면 절대 번호를 붙이지 않고(페이지 크기로 추측 금지), `#37 / 556` 은
    `startIndex` 와 `totalItems` 가 같은 기준(같은 조회 범위·시점)일 때만 붙인다.
- `current`: "가장 최근에 갱신된 멤버가 있는 페이지". 이 원장은 최신순이라 `first` 와 같아질 가능성이 큼 —
  의미 있게 다를 때만.

`startIndex`·`current` 모두 클라이언트 탐색의 필수 조건은 아니다. 클라이언트는 `startIndex` 나 IRI 에서 페이지 번호를 역산하지 않는다.

### 범위 밖

- proxyUrl 로 로컬 URL 에 `itemProperties` 를 붙이면 500 — 별도 후속.
- 클라이언트 `projected_url`(core `reader.rs`)이 query 키를 `page`·`itemProperties` 로 허용 목록 검사해서, 경계
  파라미터가 붙은 페이지는 투영 경로를 못 탄다. 허용 목록을 늘리거나 아무 query 에 `itemProperties` 를 덧붙이지
  않는다 — 기본은 서버가 준 페이지 IRI 를 그대로 따라가는 것이고, Outbox 검증은 투영 옵션 없이 한다.
  `itemProperties` 는 서버와 별도 옵션으로 전달하는 계약을 정할 때 같이 손본다.
- 같은 원칙이 replies(지금 offset 페이지)에도 걸린다 — 같은 버그로 기록, 이번엔 Outbox 만.
- Inbox / sharedInbox 페이지 탐색.
- 페이지 크기 정책. 기본 **50 유지**(`AXISMUNDI_OP_OUTBOX_PAGE_SIZE`, 클라이언트 JMAP 목록 단위
  `min(50, maxObjectsInGet)` 과 같은 수). 테스트는 `axismundi_op_outbox_page_size` 필터로만 5·10 으로 낮춘다.
  클라이언트 쪽 페이지 크기 요청 파라미터는 만들지 않는다(JMAP 처럼 "요청 수 vs 서버 상한" 이 필요해지면 그때 둘을
  따로 둔다). 스테이징에서는 50 기본값으로 실제 응답 바이트와 첫 화면 시간을 잰다.
- 응답 바이트 예산. 개수 상한(50)과 별개로 둘 수 있다 — Outbox 멤버는 임베드 객체 본문까지 싣기 때문(proxy
  응답 상한 2 MiB 보다 여유 있게). 넣는다면 예산 때문에 50 전에 끊어도 `next` 는 **실제로 반환한 마지막
  Activity 다음**부터 이어야 하고, 클라이언트는 개수가 찼는지로 끝을 판단하지 않는다(`next` 만 본다).

## 확인 (끝났다고 볼 기준)

wp-env 에서 `axismundi_op_outbox_page_size` 필터로 페이지 크기를 줄여(예: 5) **3페이지 이상** 나오게 한 뒤:

- 루트 → `first` → `next` … → 마지막 페이지(`next` 없음), 마지막 → `prev` … → 첫 페이지(`prev` 없음)가
  같은 멤버 순서를 양방향으로 재현. `last` 가 그 마지막 페이지와 같은 문서.
- 중간 페이지를 단독으로 열어도 `partOf`·`prev`·`next` 가 있음.
- `?page=2` 가 400/404, 커서 없는 `?page=1` 응답의 `id` 에 양쪽 경계가 있음.
- `first` 와 `prev` 로 받은 페이지 id 를 기록한 뒤 새 Activity 를 하나 만들고 같은 id 들을 다시 읽으면 **멤버가
  그대로**. 루트를 다시 읽으면 `first` 가 새 id.
- 같은 Actor 로 **인증 GET** 과 **인증 proxyUrl POST(`id`=Outbox IRI)** 가 같은 멤버·`totalItems`·탐색 링크.
- **다른 Actor** 로 proxyUrl POST 하면 비공개 Activity 가 멤버와 `totalItems` 둘 다에서 빠짐. 익명 GET 도 같음.
- 감사 스크립트(tests/audit-*)에 위 계약 추가.
