# BRIEF: C2S 로컬 객체의 replies · likes · shares

작성 2026-12-07. 소유자 결정을 Codex 구현용으로 정리. 범위 밖은 마지막 절.

## 왜

클라이언트 Liked 카드에서 replies·likes·shares 를 다이얼로그로 여는데(클라이언트는 id 를 조립하지 않고 받은 IRI 를
그대로 연다), 스테이징에서 C2S 로컬 객체로 실측하니 세 가지가 막힌다.

- 2026-12-07 스테이징에 만든 것(모두 `to: Public` 만, 팔로워 배달 없음):
  - Note A `objects/77c65504-7742-48d1-9fa7-90b04038fd3f` (Proxy test 액터)
  - 답글 B `objects/8f749a30-537a-429b-bcc2-2a6f4f7c268f` (김지운, `inReplyTo` A)
  - Like A (김지운)
- A 의 `replies`·`likes`·`shares` 가 wp_posts 와 같은 쿼리 id(`objects/likes?object=…`)로 나온다.
  직접 GET 은 200 이지만 proxyUrl 로 읽으면 404(proxy 로컬 라우팅이 `/collections/{uuid}`·actor 경로만 앎).
- likes·shares 는 count-only(`totalItems` 만, 멤버·first 없음) — `reactions.php` 의 likes/shares transform 이
  "without disclosing liker identities" 로 의도적으로 숨김.
- 김지운 Liked 의 기본 멤버 미리보기(39d094f)에 A 가 들어오지만 `replies`·`likes`·`shares` 가 빠져서 카드에 카운터가 없다.

## 결정 (소유자)

1. **C2S 로컬 객체의 replies·likes·shares 세 가지 모두 `/collections/{uuid}`.** (2026-12-05 likes·shares 결정에
   replies 추가.) wp_posts(`?p=`) 객체는 지금 쿼리 id 그대로 — 두 id 공간 유지, 통합 제안하지 않는다.
2. **likes·shares 멤버는 기본 공개.** 나중에 서버 REST 설정으로 좁힐 수 있게 하되 지금은 순수 구현.
   범위는 조회 주체가 읽을 수 있는 멤버까지이고, 숨은 주소는 응답에서 문서별로 가린다(아래 C).
3. 경로 이동과 공개 범위는 별개 작업이지만 이번에 둘 다 한다.

## 구현 요청

### A. 레지스트리 (Activities `collections.php`)

- 지금 `wp_ax_ap_collections` 는 `actor_identity_id + fixed_slot` 키. 로컬 객체 키(로컬 객체 id 또는 uuid + slot
  `replies|likes|shares`) 자리를 추가. 생성 시 등록(로컬 객체는 C2S 경로로만 생기므로 가능), 기존 로컬 객체 backfill.
- `/collections/{uuid}` 읽기가 slot 에 따라 replies / likes / shares 를 돌려준다. 페이지의 `partOf` 는 정식
  `/collections/{uuid}`.
- proxy 로컬 라우팅은 `/collections/{uuid}` 를 이미 안다 — 추가 라우팅 없이 열려야 한다(실측으로 확인).

### B. 투영 (OP)

- 로컬 객체 문서의 `replies`·`likes`·`shares` 를 정식 `/collections/{uuid}` IRI 로(`local-objects.php` →
  `axismundi_op_add_likes_property` / `axismundi_op_add_replies_property` 경로). wp_posts 는 손대지 않음.
- 이미 내보낸 쿼리 URL(`objects/replies|likes|shares?object=<로컬 객체 URI>`)은 호환 별칭으로 계속 응답(`/inbox` 선례).
- Liked 기본 멤버 미리보기(BRIEF-COLLECTION-DEFAULT-MEMBERS)에 세 컬렉션 IRI 를 싣는다(가능하면 `totalItems` 도).

### C. likes·shares 멤버

- 멤버는 effective Like / Announce Activity, 서버 순서.
- **"기본 공개"는 멤버의 노출 정책이다.** 조회 주체가 부모 객체를 읽을 수 있고, 그 Like·Announce 도 조회 주체에게
  공개 범위 안에 있을 때만 멤버로 내보낸다. `totalItems` 도 같은 범위로 센다(비공개 Activity 의 존재가 숫자로 새지 않게).
- **숨은 주소(`bto`/`bcc`)는 막는 게 아니라 응답에서 가린다.** 저장·권한 판정에 쓰는 원본은 그대로 두고, 응답 사본에서
  문서마다 작성 Actor 와 조회 주체로 판정한다:
  - 자기 Activity 를 자기 Actor 자격으로 읽으면 `bto`/`bcc` 를 보여 준다(그 Actor 로 행동할 수 있는 WP 사용자의 관리
    조회는 기존 규칙 유지).
  - 익명·연합·다른 Actor 에게는 응답 사본에서만 뺀다.
  - 멤버 Activity 마다 따로 판정한다. 내 글의 Likes 를 본다고 남의 Like 숨은 주소가 보이지 않고, 그 안의 내 Like 는
    내 Actor 자격이면 보인다.
  - (emojiReactions 의 지금 "무조건 unset" 은 이 규칙과 다르다 — 같이 맞출지는 구현 때 판단.)
- **원격 Activity 는 URI 만으로 못 읽는다**(Mastodon Like id 는 `…#likes/123` 처럼 역참조 불가). 그래서 멤버는
  URI 가 아니라 **임베드**: 최소 `id`, `type`, `actor`, `object`, `published`. 클라이언트는 임베드된 Activity 의
  `actor` 만 읽어 Actor 행을 만들고 `object` 는 다시 읽지 않는다(행 키 = Activity id).
- 페이지 크기·커서는 Actor 컬렉션과 같은 방식이면 충분. `totalItems` 는 **멤버와 같은 권한 필터를 통과한 전체
  수**다(원장 전체 수가 아님 — 위 "기본 공개" 규칙과 충돌하던 문장, 2026-12-08 Codex 지적으로 정정).
- replies 는 지금처럼 공개 부모·공개 답글만 읽는다. 경로를 `/collections/{uuid}` 로 옮기면서 공개 범위를 넓히지
  않는다.
- 기존 wp_posts 의 likes/shares 도 같은 공개 정책을 쓸지는 여기서 같이 정해도 되고(쿼리 id 는 그대로) — 구현이
  한 함수라 같이 바뀌는 게 자연스러우면 같이.

## 확인 (끝났다고 볼 기준)

- 스테이징 A 기준: A 문서의 세 컬렉션이 `/collections/{uuid}`, proxyUrl 로 200.
- A 의 replies 1페이지에 B, likes 에 김지운의 Like 1건이 임베드되어 나온다. `partOf` 가 정식 IRI.
- 옛 쿼리 URL 도 200(별칭).
- 김지운 Liked 미리보기의 A 에 세 IRI.
- 감사 스크립트(tests/audit-*)에 위 계약 추가.

## 범위 밖 (따로)

- replies 커서화(지금 offset 페이지 — 중간 삽입·삭제 시 중복/누락 가능, 클라이언트는 `next` 만 따라가서 무관).
- emojiReactions 를 레지스트리로 옮길지.
- C2S outbox 의 Announce 제출(지금 Like·Undo 만).
- 공개 범위 REST 설정.
- Tombstone 된 객체의 컬렉션 처리(지금은 기존 동작 유지).
