# Brief — Actor 컬렉션 role 부착 시스템 (2026-12-13, Codex용)

읽을 것: [DESIGN-COLLECTION-MODELS.md](DESIGN-COLLECTION-MODELS.md) §4a(결정 원문),
`axismundi-actors/docs/PRINCIPAL-BOUNDARIES.md` 마지막 절(Actor는 조인 키, 권한은 프로토콜별), `products/wordpress/AGENTS.md`.

## 왜

`Axismundi_Act_Collections::seed_fixed()`가 모든 로컬 Actor에 `axismundi_act_collection_read_providers` 필터의 kind
전부를 `ax_ap_collections` 슬롯으로 발급한다. 그래서 Person에 `moderators` 슬롯이 있다. 어느 role을 어디에 붙이고
광고할지가 코드 곳곳의 type·profile 분기로 흩어져 있다:

| 곳 | 지금 하드코딩 |
|---|---|
| `axismundi-activities/includes/collections.php` `seed_fixed()` | 모든 kind를 모든 로컬 Actor에 |
| 같은 파일 `fixed_path()` | 슬롯이 없으면 읽을 때 `seed_fixed()`로 발급(seed-on-read) |
| `axismundi-object-projections/includes/integrations/featured.php` | `featured` 광고는 `'Person' === type`일 때만 |
| `axismundi-object-projections/includes/integrations/moderators.php` | `attributedTo` 광고·조회 라우트는 `axismundi_actors_is_community()`일 때만 |
| `axismundi-actors/includes/moderators.php` `axismundi_actors_moderators_group_for_uri()` | 같은 community 조건 |
| `axismundi-activities/includes/collections-cms.php` 219행 근처 | `moderators` → `attributedTo` 필드 대응 |
| `axismundi-actors/includes/local-endpoints.php` | Actors가 provider 필터에 `featured`·`moderators`를 더함 |

## 목표 모양

- **등록부(role 정의).** role마다: 키(`inbox`, `outbox`, `followers`, `following`, `liked`, `sent`, `featured`,
  `moderators`, …), 읽기 provider, 광고 필드(`moderators` → `attributedTo`, `featured` → `featured`, 표준 role은 같은
  이름), 필수 여부. **`inbox`·`outbox`는 필수**(AP §4.1 MUST) — 끌 수 없다. 나머지는 부착 가능 role.
- **동작 프로필이 기본값을 제안.** 지금 있는 프로필로 시작한다: 개인(작성자가 있는 Person 등 — 프로필 값이 없는 Actor의
  기본), `community`(`policy:federation_profile`). 프로필별 기본 부착 = **지금 실제로 광고되는 것과 정확히 같게**
  (회귀 없음). PeerTube 채널 등 새 프로필은 이 브리프 밖 — 등록부에 프로필을 추가하는 것으로 확장되는 모양이면 된다.
- **Actor별 설정이 정한다.** Actor별로 role 부착 on/off와(필수 제외) 광고 on/off. 저장은 Actor meta
  (`axismundi_actors_get_meta` 계열)로, 키 이름은 제안해서 문서에 적는다. 설정이 없으면 프로필 기본값.
- **세 상태.** ① 미부착: 슬롯 없음 — `/collections/{uuid}`·`/actors/{uuid}/{role}`·CMS 목록·Add/Remove 모두 404.
  ② 부착·미광고: 슬롯 있음, id로 조회됨, Actor 문서 어느 필드에도 없음. ③ 부착·광고.
- **발급 = 부착.** `seed_fixed()`와 seed-on-read는 부착된 role만 발급한다. 위 표의 type·community 분기는 전부 "이 Actor에
  이 role이 부착·광고되는가" 질의 하나로 바꾼다. 권한 판정(누가 Add/Remove 할 수 있나)은 지금 그대로 — 부착은 권한이 아니다.
- **CMS.** Actor 편집 화면에 컬렉션 role 목록: 상태(미부착/부착/광고), 토글, 필수 표시. 다시 부착할 때 자동 발급은 새
  UUID; 관리자가 예전 UUID를 명시하고 그 UUID가 지금 `ax_ap_collections`에 없으면 그 UUID로 발급할 수 있다(형식 검증).

## 진행 (2026-12-13)

- 1단계 `7748bed`(로컬 Actor 38개 문서 필드 전후 동일), 2단계 `c14296a`(Collections CMS 감사 18개 통과), 3단계 dry-run
  `6291928` — 완료·푸시됨.
- 3단계 삭제: wp-env 후보 25건(`moderators` 17 · `featured` 8)을 소유자 승인 후 Opus가 삭제했다. 직전에 미부착·멤버/상태/
  로그 0건을 행마다 재확인, 25건 삭제·0건 건너뜀, 재실행 dry-run `[]`, 지운 경로 404(같은 Actor의 outbox는 200), 404 경로를
  읽어도 재발급 안 됨. designbusan은 하지 않았다(별도 승인).
- **4단계 CMS:** Actor Profile과 Managed actors에 관리자가 편집할 수 있는 Collections 표를 추가했다.
  기존 슬롯은 숨겨도 UUID와 멤버십을 유지하며, CMS에서는 슬롯 자체를 제거하지 않는다.
  새 슬롯은 UUID 자동 발급과 미사용 UUID 명시 재발급을 지원한다. 실제 wp-admin에서 표를 확인했고,
  wp-env에서 Collections CMS 및 Community moderators 감사를 통과했다.

## 단계 — 단계마다 커밋

1. **등록부 + 질의 함수 + 하드코딩 교체.** 동작이 바뀌지 않아야 한다: 프로필 기본값이 지금 광고를 그대로 재현함을 감사로
   보인다(로컬 Actor 전부를 AS2 type × 동작 프로필 설정 유무로 묶어 Actor 문서 필드 집합 전후 동일. 사이트 role이 가리키는 Actor도 그 안에 포함).
2. **발급 제한.** `seed_fixed()`·seed-on-read가 부착된 role만. 미부착 role의 경로는 404.
3. **오발급 정리 — dry-run 먼저.** 부착 정책상 미부착인데 슬롯이 있는 행을 목록으로 낸다(actor, role, uuid,
  멤버 행 수 — `ax_actor_moderators`·`_state`·`_log`, featured 멤버 등). **이 목록을 Opus/소유자에게 보이고 승인받은 뒤**
  삭제한다. 삭제는 행 제거뿐: tombstone·410·별칭·UUID 예약 없음, 이후 404. 멤버 행이 있는 슬롯은 자동 삭제하지 않고 따로
  보고한다. 이 정리는 `seed_fixed()` 일괄 발급으로 생긴 확인된 오발급에만 적용한다 — 정상적으로 쓰인 컬렉션을 끄는 정책
  (tombstone 규칙)과 섞지 않는다. 스크립트는 wp-env에서만; designbusan은 소유자 승인 후 별도.
4. **CMS 표면** — 위 "CMS".

## 감사

- 단계 1 회귀 0(로컬 Actor 전부, AS2 type × 프로필 설정 유무별 Actor 문서 필드 집합 동일).
- Person에서 `moderators` 미부착 → 경로·CMS·Add 모두 404, 다시 부착 → 새 UUID 발급·조회됨, 예전 UUID 명시 재발급 성공,
  사용 중 UUID 명시는 거절.
- community Group에서 `moderators` 광고 끔 → 슬롯·멤버 유지, `attributedTo` 사라짐, id 조회는 됨(상태 ②).
- `inbox`·`outbox` 끄기 시도 거절.
- 부착은 권한을 주지 않는다: 부착 상태가 바뀌어도 C2S 발행·모더레이터 Add/Remove 권한 판정 결과 동일.

## 하지 말 것

- type 분기를 새로 쓰지 않는다("Person이면 …"). 판정은 등록부·프로필·Actor 설정만.
- **Actor에 AS2 type 외의 종류 분류를 만들지 않는다(소유자 2026-12-13).** "community Group"은 Group + 프로필 설정이고,
  "사이트 액터"는 Actor의 종류가 아니라 사이트가 어떤 Actor를 가리키는 사이트 수준 role이다(`site_logo`가 첨부를
  가리키는 것, CMS의 `shared_inbox`와 같은 층; NodeInfo 인스턴스 액터 광고도 그 포인터를 광고할 뿐). 지금 코드의 사이트
  액터 처리를 이 모양으로 바꾸는 일은 `axismundi-actors/docs/SYSTEM-ACTOR.md`를 읽은 뒤 별도 작업 — 이 브리프에서는
  사이트 액터를 위한 새 분기를 만들지만 않는다.
- 광고된 적 있는 컬렉션을 끄는 정책(tombstone)은 만들지 않는다 — 범위 밖.
- `ax_actor_managers`·`actor_author`(BRIEF-ACTOR-AUTHOR-SESSION) 쪽은 건드리지 않는다. 두 작업이 같은 파일
  (`axismundi-actors/includes/repository.php` 등)을 만지면 먼저 알릴 것.
