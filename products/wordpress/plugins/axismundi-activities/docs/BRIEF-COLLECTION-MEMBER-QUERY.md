# BRIEF: 컬렉션 안에서 멤버 찾기 — 첫 단계 Following

상태: Following 구현·감사 완료(2026-12-08, Activities 0.2.1-dev.8 · Actors 0.2.1-dev.5). 서버 Codex, 클라이언트 연결·검토는 Opus.

## 원칙 (JMAP `inMailbox`·`inAddressBook` 모양)

- **컬렉션은 범위만 정하고, 필터와 정렬은 멤버가 사는 원장이 맡는다.** 멤버 타입마다 정렬 기준이 다르므로 범용 `/collections/{uuid}/items` 는 만들지 않는다.
- CMS(`?context=edit`) 쪽에만 둔다. AP 컬렉션 문서·페이지는 손대지 않는다.
- 첫 단계는 **Following 하나**. followers·moderators 는 같은 경로로 바로 따라올 수 있지만 이번엔 Following 로 흐름을 증명한다.
  `liked`·featured(Object 멤버), 혼합 타입인 공유 inbox 는 이 흐름을 확인한 뒤 따로.
  - **보류(2026-12-08 소유자):** followers 는 멤버가 대부분 Person 이라 타입 필터의 가치가 낮다. pending·relationship 표시도 지금 범위 밖.

## 서버

- `GET /actors?context=edit&collection=<uuid>&type=Person&search=…&orderby=name&order=asc`
  - Actors CMS(`axismundi-actors/includes/cms-directory.php`)에 이미 있는 `search`·`origin`·`type`·`status`·`orderby`(`updated|name|id`)·`order` 를 그대로 쓴다.
    새로 더하는 것은 `collection` 하나.
- 처리 순서:
  1. `collection` uuid 를 레지스트리에서 해석한다. 지금 지원하는 role 은 `following` 뿐 — 다른 role 이면 400(지원 안 함), 없는 uuid 면 404.
  2. **요청자가 그 컬렉션을 CMS 로 읽을 수 있는지** 확인한다(Collections CMS 의 범위 규칙과 같은 판정: 관리자 또는 그 Actor 로 행동할 수 있는 세션). 아니면 기존 권한 거절.
  3. 실제 멤버(Follow+Accept 관계 행, AP Following 컬렉션과 **같은 멤버십 판정**)로 Actor 원장 행을 좁힌다.
  4. 그 위에 type·search·status 필터, 이름 정렬, 페이지 자르기. `X-WP-Total` 은 필터 후 멤버 수.
- **정렬 `orderby=type` 추가(소유자 2026-12-08): 1차 Actor 타입, 2차 이름(`display_name`), 3차 id.** `order` 는 이름에만 적용하고
  타입 순서는 고정: Person → Group → Organization → Service → Application(모르는 타입은 맨 뒤). Group 은 Lemmy 커뮤니티·PeerTube 채널이라
  일반 사용자와 섞어 이름순으로 훑는 것과 성격이 다르기 때문. 타입 순서는 Actors CMS 안에만 둔다 — JSContact `kind` 와는 도메인 모델이 달라
  (AS2 Group=연합 커뮤니티, JSContact group=멤버를 묶는 연락처 카드) 순서 규칙을 공유하지 않는다.
  Following 화면의 기본 정렬은 `type`. 기존 `updated|name|id` 정렬은 그대로.
  - 타입이 연속으로 오므로 클라이언트는 타입별 소제목으로 묶는다. 한 타입이 페이지 경계를 넘으면 다음 페이지 맨 위에 같은 소제목이 다시 나온다(정상).
- 원격 Actor 도 멤버면 포함. 이름은 원장에 이미 있는 프로필(`display_name`)로 정렬한다. **정렬·필터 때문에 원격 요청을 보내지 않는다.**
- **의존 방향**: Actors 는 Activities 를 모른다(Activities 가 Actors 를 요구). 그러니 Actors CMS 에 범위를 받는 확장점(필터 hook)을 두고,
  Activities 가 `collection` uuid → 권한 확인 → 멤버 identity 범위(SQL 서브쿼리 또는 id 집합)를 공급한다. Activities 가 없거나 공급자가 없으면 `collection` 은 400.
  큰 Following 에서도 id 목록을 PHP 로 다 끌어오지 않게 서브쿼리 조인을 우선 검토.
- 확장점 이름은 전역 grep 후(`axismundi_actors_` 접두사).

## 클라이언트 (Opus)

- Collections 화면의 Following 행 → 기존 Actors 화면을 `collection=<uuid>` 로 연다. 어떤 컬렉션을 보는 중인지 필터 칩으로 표시하고 칩을 닫으면 해제.
- core `ActorQuery` 에 `collection` 추가, fixture·spec 갱신.

## 확인

- Following 4명인 Actor 의 컬렉션으로 조회하면 total 4, AP Following 컬렉션 멤버와 같은 집합.
- `orderby=type`: Person 들이 이름순으로 먼저, 그다음 Group 들이 이름순. 페이지 경계를 넘어도 순서가 이어진다(1·2페이지 이어 붙여 전체 정렬과 같음).
- type 필터·이름 정렬(asc/desc)·search 가 멤버 안에서만 동작. 멤버 아닌 Actor 는 검색어가 맞아도 안 나옴.
- 남의 Following(행동할 수 없는 Actor)은 비관리자에게 거절. role 이 following 이 아닌 uuid 는 400.
- 조회 중 외부 HTTP 0건(감사에서 `pre_http_request` 로 막고 확인).
- known-positive: 멤버십 조인을 빼면 감사 실패.
