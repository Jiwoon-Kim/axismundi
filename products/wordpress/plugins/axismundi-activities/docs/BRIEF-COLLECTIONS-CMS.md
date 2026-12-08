# BRIEF: `/collections` CMS 표면(읽기 전용) + 공유 inbox 레지스트리 이관

상태: 확정(2026-12-08). 서버 구현은 Codex, 클라이언트 WordPress 라우트 연결과 검토·배포는 Opus.

## 왜

컬렉션 uuid 는 이제 거의 다 `wp_ax_ap_collections` 레지스트리에 있다. 액터 고정 슬롯(inbox·outbox·followers·following·liked·sent·
featured·moderators), 로컬 객체의 replies·likes·shares, wp_posts(post·attachment)의 likes·shares가 그렇다. 그런데 이것을
**목록으로 볼 방법이 없다.** Person 의 `inbox` 같은 속성은 "서버가 정한 컬렉션을 광고"하는 것일 뿐이고(메일함 role 과 같은 모델),
운영자는 어떤 컬렉션이 누구 것이고 어디에 광고되는지 CMS 에서 볼 수 있어야 한다.

같은 경로 원칙([REST·C2S 같은 경로]): `/collections/{uuid}` 는 이미 AP 컬렉션 문서다. CMS 표현은 같은 경로에 `?context=edit` 로만 연다.

## 0단계: 공유 inbox 를 레지스트리 행으로 (소유자·Codex 합의)

- 지금은 옵션 `ax_ap_shared_inbox_uuid` 에만 있다. 레지스트리에 행 하나로 옮긴다:
  `kind=inbox`, `fixed_slot=shared_inbox`, `actor_identity_id=0`(예약값 = 사이트, Actor 아님).
  기존 `UNIQUE(actor_identity_id, fixed_slot)` 가 "사이트 공유 inbox 는 하나"를 보장한다(NULL 로 두면 UNIQUE 가 안 걸린다).
- **옵션의 uuid 를 그대로 옮긴다.** 광고 URL 불변.
- registry schema 3→4. 행 삽입 확인 후 옵션 삭제. `resolve()`·`fixed_path('/inbox')`·`shared_inbox_uuid()` 는 테이블만 읽는다.
- `fixed_slot` 열 이름은 유지(문서에서는 role 이라고 부른다).
- `actor_identity_id=0` 이 액터 조인(예: `fixed_path` 의 actors 조인)에서 매칭되지 않는지, 사이트 행이 액터별 슬롯 seeding 을 방해하지 않는지 감사.

## role 모델 (2026-12-08 소유자)

- **현재 등록된 컬렉션은 role 을 가진다.** 액터 슬롯만이 아니라 likes·shares·replies 도 role 이다. role = "소유자에게 이 컬렉션이 무엇인가"
  (`inbox`·`outbox`·`followers`·`following`·`liked`·`sent`·`featured`·`moderators`·`shared_inbox`·`replies`·`likes`·`shares`).
- 지금 레지스트리에서 그 값은 `kind` 에 이미 있다(액터 행은 `kind = fixed_slot`, 객체·글 행은 `fixed_slot` NULL). API 는 `role` 하나로 내고,
  `fixed_slot` 은 액터 행의 유일성을 위한 내부 열로 둔다. 열 이름·값을 바꾸지 않는다.
- **소유자당 role 은 하나**: 이미 UNIQUE 셋이 보장한다 — `(actor_identity_id, fixed_slot)`·`(object_uuid, kind)`·`(post_id, kind)`.
- **role 은 nullable 이다.** 나중에 클라이언트가 C2S 로 `Create` 한 컬렉션(사용자 목록 등)은 role 이 없다 — JMAP Mailbox 가 role 없는
  사용자 메일함을 갖는 것과 같다. 지금 레지스트리 행은 모두 role 이 있지만 API·클라이언트는 `role: null` 을 정상 값으로 다룬다.
  - 그래서 API 의 `role` 은 `kind` 를 그대로 복사하지 말고 **파생 규칙**으로 낸다: 액터·사이트 행 = `fixed_slot`(NULL 이면 null),
    객체·글 행 = `kind`(replies·likes·shares). 나중 사용자 컬렉션은 액터 소유 + `fixed_slot` NULL 이라 자연히 null 이 된다.
  - role 이 없는 컬렉션은 소유자당 여러 개일 수 있다(`fixed_slot` NULL 은 UNIQUE 에 걸리지 않음 — 의도된 동작).
  - 생성(쓰기)은 이번 범위 밖. `kind` 열에 무엇을 넣을지도 그때 정한다.
- 목록 크기 문제는 role 유무가 아니라 **소유자 범위**로 나눈다. 액터·사이트 소유는 액터 수 × 8 정도라 목록으로 관리할 수 있다.
  객체·글 소유(replies·likes·shares)는 객체마다 생겨 1만 행을 넘을 수 있으므로 전체 목록에 넣지 않는다.

## 1단계: `GET /collections?context=edit` (목록)

- `edit` 만 지원한다(운영 화면용). `view` 는 정의하지 않는다. 컨텍스트 없거나 다른 값이면 400(cms-ledger 의 `request_context` 선례).
- WP REST 관례: 배열 + `X-WP-Total`·`X-WP-TotalPages`, `page`·`per_page`.
- **기본 목록 = 사이트·액터 소유 컬렉션만.** 필터: `actor`(uuid), `role`.
- **객체·글 소유 컬렉션은 소유자를 지정해야 나온다**: `?post=123` 또는 `?object=<IRI>` → 그 소유자의 role 별 컬렉션 2~3개.
  소유자 없이 `role=likes` 만 주면 400(전체 나열 금지).
- 항목 모양(제안):
  ```json
  {
    "uuid": "…",
    "id": "https://…/collections/{uuid}",
    "role": "likes",
    "owner": { "type": "site|actor|object|post", "id": "<Actor/Object IRI>", "uuid": "…", "post_id": 123 },
    "advertised_as": "likes",
    "status": "active | closed | tombstone",
    "total_items": 12
  }
  ```
  - `role`·`advertised_as`·`status` 는 **서로 독립**이다.
  - `advertised_as`: 지금 소유 문서에서 광고하는 속성 경로(`inbox`, `endpoints.sharedInbox`, `likes`…). 광고하지 않으면 `null` —
    컬렉션 IRI 는 그대로 유지된다. 광고와 정체성이 별개라는 점을 화면에 보이기 위한 필드.
  - `status`: `active`·`closed`(휴지통처럼 가역적으로 닫힘)·`tombstone`(영구삭제). **조회자의 권한 부족은 상태가 아니라 접근 거절**(403/404)로 처리하고 `closed` 와 섞지 않는다. wp_posts 바인딩 행은 휴지통이면 `closed`, 영구삭제면 `tombstone`(binding 테이블의 `deleted_at`). 나머지는 소유자 상태에서 파생. **판정은 기존 AP 읽기와 같은 함수**를 쓸 것(목록과 문서가 다른 답을 내면 안 됨).
  - `total_items`: 계약의 `total_capability` 가 허용하는 것만. 공유 inbox 처럼 `unavailable` 이면 생략.
- 범위(보이는 행): 관리자는 전부, 그 밖에는 세션이 행동할 수 있는 Actor 의 행 + 그 Actor 소유 객체·글의 행. cms-ledger 의 `scope()` 규칙을 따른다.

## 2단계: `GET /collections/{uuid}?context=edit` (단건)

- 모든 행(객체·글 소유 포함)에 대해 동작. 같은 항목 모양 + 운영 필드(예: 계약 id, `membership_source`, `ordering`, 마지막 멤버 기록 시각이 싸게 나오면).
- 컨텍스트 없는 GET 은 지금처럼 AP 컬렉션 문서. 둘이 같은 uuid 를 가리킨다는 것 외에 서로 섞지 않는다.
- 멤버 목록은 여기서 다시 만들지 않는다 — 클라이언트는 AP 문서(`first`/`next`)를 따라가거나, Activity 원장 CMS(`/activities?collection=`)를 쓴다.
- 클라이언트: WordPress 영역에 Activities 와 나란히 **Collections** 내비 항목. 기본 화면 = 사이트·액터 소유 목록, likes·shares·replies 는 글·객체 상세에서 "이 객체의 컬렉션"(`?post=`·`?object=`)으로 연다.

## 범위 밖

- 쓰기(컬렉션 생성·Add/Remove·role 변경). Actor capability 같은 서버 권한 모델이 생긴 뒤.
- Bridge 송수신 기록 REST(별도 브리프).
- 원격 캐시 범위 축소(following 기준) 아이디어.
- 해시태그·멘션: 컬렉션 레지스트리에 넣지 않는다(태그마다 uuid 가 생기면 외부 글만으로 목록이 불어난다). `Hashtag`(AS2 코어 아님, `as:Hashtag` 관행)·`Mention` 은 객체 `tag` 의 Link 타입 —
  나중에 `/links` 색인 보기(무엇이 있나)와 CMS 쪽 컬렉션 멤버 필터(무엇에 붙었나)로 별도 브리프. 원격 태그로 WP term 을 만들지 않는다.
  그 브리프의 조건: 사용 건수는 **요청자가 읽을 수 있는 객체만** 센다(비공개 객체의 태그·멘션이 건수로 새지 않게), 객체 하나당 색인할 링크 수에 상한.

## 확인

- 0단계: 이관 전후 공유 inbox URL·페이지 동일, 옵션 삭제, 재실행 멱등, 정식 주소·`/inbox` 별칭 둘 다 200.
- 관리자 기본 목록 = 사이트·액터 소유 행 수. 객체·글 소유 행은 `?post=`·`?object=` 로만 나오고, 소유자 없는 `role=likes` 는 400. 비관리자는 자기 Actor 범위만.
- 휴지통 글의 likes 는 목록에서 `closed`, AP 문서는 404 — 같은 판정. 영구삭제 글은 `tombstone`, AP 는 410.
- 컨텍스트 없거나 `view` 인 `/collections` 는 400, `/collections/{uuid}` 는 기존 AP 응답 그대로.

## 결정 기록 (2026-12-08)

- `context=edit` 만. 컨텍스트 없는 단건 GET 은 기존 AP 응답 유지.
- 필드 `role`(nullable — 사용자 생성 컬렉션)·`advertised_as`·`status` 그대로, 세 축 독립.
- 클라이언트: WordPress 영역에 Activities 와 나란히 Collections.
- 첫 구현 범위 = 0단계(공유 inbox uuid 이관) + 1·2단계(등록 컬렉션 읽기). `/links`·멤버 필터는 별도 브리프.

## 구현 메모

- 새 API는 권한 없는 단건·소유자 조회에 404를 사용한다. 영구삭제된 WP 글의 바인딩에는 기존 발행 권한을 증명할 정보가 없어서, 그 Tombstone의 CMS 메타데이터는 관리자만 볼 수 있다. 공개 AP Tombstone 응답은 그대로다.
- Shared Inbox UUID 옵션은 레지스트리 행 확인 후 제거한다. 이전 플러그인 버전으로 롤백할 때는 기존 UUID 옵션도 배포 전 백업에서 복원해야 한다.
