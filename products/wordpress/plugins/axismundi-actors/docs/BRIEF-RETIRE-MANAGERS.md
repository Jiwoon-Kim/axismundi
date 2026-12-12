# Brief — `ax_actor_managers` 걷어내기 (2026-12-13, Codex용)

읽을 것: `PRINCIPAL-BOUNDARIES.md` 마지막 절(Actor는 조인 키, 권한은 프로토콜별),
`axismundi-jmap/docs/DESIGN-ACCOUNT-ENTITLEMENTS.md` §4(네 축·principal), `SYSTEM-ACTOR.md` 마지막 절,
`axismundi-jmap/docs/BRIEF-ACTOR-AUTHOR-SESSION.md`(선행), `products/wordpress/AGENTS.md`.

## 결정 (소유자 2026-12-13, 안 A)

`ax_actor_managers`는 낡은 개념이고 모더레이터 컬렉션에 정면으로 배치되는 레거시다. owner/editor role 하나가 C2S
발행, JMAP Account 접근, "관리형 Actor" 분류, 그리고 포럼의 암묵적 모더레이터까지 정한다. **지금 걷어낸다.**

- **AP 세션 principal = 작성자.** 당분간 AP 세션에 나오는(그 outbox로 행동할 수 있는) Actor는 `actor_author`가 이 User인
  Actor뿐이다. 다른 사람에게 발행을 맡기는 위임은 Principal 범위가 정해진 뒤 **새 테이블**로 다시 만든다. 그 사이 작성자
  아닌 사람은 Group으로 발행할 수 없다 — 받아들인 손실이다.
- **모더레이터는 AP 세션과 별개다.** 모더레이터는 자기 Person으로 중재하고, 커뮤니티 Group은 그것을 `Announce`로
  퍼뜨린다(Lemmy 방식). 모더레이터라서 Group의 outbox로 발행하는 일은 없다. 모더레이터 집합은 `ax_actor_moderators`의
  명시 멤버십만이다 — managers를 암묵 모더레이터로 더하지 않는다.
- **JMAP Account 접근** = 작성자(`isPersonal`) + 기존 객체 공유(`shareWith`). managers에서 오던 Account 접근은 없어진다.
  JMAP 위임 테이블(설계 §4 `ax_jmap_account_access`)은 이 브리프 밖.
- 시스템 Actor의 `manage_options` 분기는 지금 동작 그대로 둔다(`SYSTEM-ACTOR.md` 방향은 별도 작업).

## 범위 밖 — Forum·Note (소유자 2026-12-13)

`axismundi-forum`과 `axismundi-note`는 걷어낼 대상이다(Forum은 Topic CPT 말고는 남길 가치가 없다). 두 플러그인의 managers
호출부는 1단계 표에 "제거 대상 — 손대지 않음"으로만 적고 재설계하지 않는다. 그 감사가 managers 교체로 깨지면 고치지 말고
목록으로 보고한다. Forum의 "명시 멤버십 + managers" 모더레이터 집합(`axismundi-forum/includes/moderators.php` 316행 근처)도
고치지 않는다 — Actors 쪽 모더레이터 판정만 명시 멤버십으로.

## 선행 조건

`BRIEF-ACTOR-AUTHOR-SESSION.md` 1단계(`actor_author` 칼럼·이관)가 먼저 들어와 있어야 한다. 두 작업이 같은 파일을 만지면
순서를 맞추고 알릴 것.

## 단계 — 단계마다 커밋

### 1. 호출부 전수 분류 (코드 변경 전)

`rg -n "ax_actor_managers|actors_managers_table|account_role|principal_account_role|can_act_as|can_access_workspace|group_managers"`
— bare token, 테스트 제외. 2026-12-13 기준 비-테스트 약 45개 파일(Actors·Activities·OP·JMAP·Forum·Media Library·Contacts·
Calendar·S2S bridge; Forum·Note는 위 '범위 밖'). 파일·함수마다 **무엇을 묻는지** 한 줄로 표를 만든다:

| 묻는 것 | 바꿀 것 |
|---|---|
| 이 User가 이 Actor로 행동(발행·C2S·서명)할 수 있나 | `actor_author == user` (AP 세션 principal) |
| 이 User가 이 Account의 JMAP 데이터를 다룰 수 있나 | 작성자 + 객체 공유. managers 경로 제거 |
| 이 사람이 모더레이터인가 | `ax_actor_moderators` 명시 멤버십만 |
| "관리형 Actor인가"(EXISTS managers — `managed-groups.php` 디렉터리 조회 등) | 네 축 중 무엇을 묻는지 호출부마다 정한다. **`actor_author IS NULL`로 기계 치환 금지.** 맞는 축이 없으면 표에 적고 멈춰 보고 |

이 표를 이 문서 아래에 붙이고 **Opus 확인을 받은 뒤** 2단계로.

### 2. 데이터 이관 — dry-run 먼저

managers 행이 있는 Actor 중 `actor_author`가 NULL인 것(대개 Group·Organization)에 작성자를 채운다: 그 Actor의 **owner 행 중
가장 이른 것**(`created_at`, 같으면 principal id 오름차순). dry-run으로 먼저 낸다:

- 채울 값 목록(Actor, type, 고른 owner, owner 행 수)
- owner가 둘 이상인 Actor — 누가 작성자가 되고 누가 행동 권한을 잃는지
- editor/manager 행만 있고 owner가 없는 Actor — 작성자를 채우지 않는다(목록으로만)
- 이관 후 행동 권한을 잃는 (User, Actor) 쌍 전부

목록을 소유자에게 보이고 승인 후 적용. wp-env만. designbusan은 별도 승인.

### 3. 판정 교체

1단계 표대로 바꾼다. managers 테이블과 행은 **지우지 않는다**(읽지만 않는다) — 나중 위임 이관의 근거 자료. 스키마 코드에
"retired 2026-12-13, kept for a later delegation migration; nothing reads it" 주석. 쓰기 경로(`axismundi_actors_set_principal_role`
등)는 막는다(WP_Error, 새 행 없음).

### 4. 화면

Managed actors 페이지(`admin.php?page=axismundi-managed-actors`)와 Actor Profile의 **Managers 구역을 없앤다.** 작성자는
`actor_author`(BRIEF-ACTOR-AUTHOR-SESSION 2단계 표면)로 보이고 바꾼다. Moderators 구역은 그대로이되 "AP 세션 접근"과 섞이는
문구가 있으면 고친다.

## 감사 — 복잡한 경우부터

한 fixture에서: 커뮤니티 Group G, 작성자 A, managers editor X(작성자 아님), 모더레이터 M(자기 Person, 명시 멤버십).

- A: AP 세션에 G가 나오고 G outbox C2S 성공. X: 세션에 G 없음, G outbox POST 403. M: 세션에 G 없음.
- M이 자기 Person으로 중재(Remove/Lock 등) → G가 `Announce`. X는 모더레이터 집합에 없다(포럼 모더레이터 집합 포함).
- JMAP: A의 Session에 G가 `isPersonal:true`, X의 Session에서 G가 빠짐(객체 공유가 없으면).
- managers 쓰기 시도는 거절, 테이블 행 수 불변.
- 시스템 Actor 동작 불변(`audit-system-actor.php`).
- 기존 감사 전체(`tools/wp-env/audits.json`) 재실행 — managers에 기대던 감사는 새 판정으로 고치고, 고친 목록을 보고.

## 하지 말 것

- managers 행을 `ax_actor_moderators`로 옮기지 않는다.
- managers 테이블·행을 지우지 않는다.
- 위임(작성자 아닌 사람의 발행) 대체물을 이 브리프에서 만들지 않는다.
- designbusan 스테이징에 쓰지 않는다.

## 1단계 검토표

기준: `046783c`. 본문 검색어 외에도 `has_principals`, `managed_actor_can_manage`,
`accounts_for_principal`, `workspace_options`, `acting_actor_options` 등 간접 호출을 확인했다.
같은 대답을 소비하는 호출부는 한 행으로 묶었다. 아래는 교체 계획이지 적용된 정책이 아니다.

| 호출부 | 현재 묻는 것 | 폐기 시 처리 |
|---|---|---|
| Actors `principals.php`: 초기 owner, role 조회·목록·쓰기·선택 Account로 위임; `account-access.php`: 마이그레이션, 개인 판정, Account 열거 | 저장된 사용자/Actor 부여와 귀속이 동시에 있는가 | 런타임 부여 조회·쓰기를 끊고 이관 자료만 보관. 작성자 조회와 프로토콜 접근 조회를 분리. 초기 Actor 생성에 managers 부여를 다시 만들지 않음 |
| Actors `repository.php`: 스키마와 `has_principals()`; `vocabulary.php`; OP `object-registry.php` | 레거시 스키마 존재 / Actor에 아무 principal이나 존재 | 테이블 보존과 런타임 준비 판정을 분리. `has_principals()` 소비처는 아래 용도별로 처리 |
| Actors `managed-groups.php`: 생성·claim·owner count·grant helpers·manageable 목록; `group-inventory.php` | 관리 UI의 운영 자격 및 기존 위임 증거 | 생성·편집은 귀속과 WP CMS 권한으로 분리. claim/grant 폐기. inventory의 과거 행은 이관 증거일 뿐 권한이 아님 |
| Actors `managed-groups.php`: 전체 managed 목록, 공개 directory/search/count; Calendar `primary-calendar.php` | managers 행이 있어야 목록에 넣는가 | **미결.** CMS 목록, 공개 Group 검색, Calendar 제공은 서로 다른 질의. 기존 WP 관리 범위, 공개 상태·잠긴 핸들, Calendar 제공 조건으로 각각 정의해야 함. 작성자 유무로 대체 금지 |
| Actors `admin.php`: profile 로딩, User별 역할 표시, Managers 렌더·저장·제거; `routing.php`, `actor-body.php` | WP CMS에서 프로필·가시성·liked 정책을 바꿀 수 있는가 | Managers UI와 쓰기 제거. 나머지는 별도 WordPress 편집 권한 및 작성자 관계로 검사하고, 기존 관리자 예외는 별도 검증 |
| Actors `workspaces.php`, `account-selection.php`, `account-operations.php`, `integrations/wordpress/account-selection.php`, `acting-actor.php` | 선택을 복원할 수 있는가, 서비스 기본값인가, AP로 행동할 수 있는가 | AP 발행 후보를 작성자로 좁히되 CMS 선택·JMAP 기본값을 AP 선택에 연동하지 않음 |
| Actors `signing-keys.php` 사전·잠금 안 owner 검사, `remote-discovery.php` signer; S2S `delivery.php` 재시도 | 서명·키 회전·재전송을 누가 할 수 있는가 | 작성자 기반 권한을 변경 직전에도 재검사. 자동 서명 및 시스템 Actor 규칙 유지 |
| Activities `c2s-session.php`, `c2s.php`, `c2s-outbox.php`, `editor-selection.php`, `publish-command.php`, `post-lifecycle.php`, `post-attribution.php`, `local-social{,-ui}.php`, `admin-workflows.php` | 발행 Actor 노출·선택·요청별 C2S 권한 | 작성자 기반 AP 판정으로 전환. Auth·상태·객체별 검사와 WP 글 편집 권한 유지 |
| Actors `moderators.php`, `community-migration.php`; Activities `community-posts.php` | 첫 모더레이터 지정의 운영권, 명시 모더레이터 여부, 커뮤니티 가시성 | 첫 지정의 운영권만 새 AP 판정 사용. 명시 멤버십을 유지하고 운영권을 멤버십으로 해석하지 않음. 비공개 가시성은 운영·중재 각각 확인 |
| Actors `featured.php`; OP `proxy.php`, `activitystreams-api.php`, `integrations/actors.php`, `post-{attribution,settings}.php`, `admin-publishing-filters.php` | 요청자가 Actor로 조회·발행·고정할 수 있는가, CMS에 표시할 후보인가 | AP 동작은 작성자 판정과 기존 객체 검사, WP 관리자 지정은 별도 CMS 권한 유지 |
| Activities `collections-cms.php`, `cms-ledger.php`, `inbox.php`; OP `application-object-read.php`, `objects-cms.php`; Actors `mention-search.php` | 운영 범위 내 컬렉션·원장·비공개 객체·검색을 볼 수 있는가 | 운영자 컨텍스트는 작성자 기준으로 좁힘. 기존 관리자 예외, 검색·공개 범위와 audience 검사는 별개로 유지 |
| JMAP `modules/rfc8620/session.php`, `includes/integrations/wordpress/{accounts,blob-store}.php`, `modules/todo-poc/{runtime,store}.php` | Session Account 후보, 쓰기·blob·Todo 권한 | 작성자와 기존 객체 공유를 구분. 공유를 범용 Account/Blob 권한으로 승격하지 않음. 시스템 예외 유지 |
| Contacts `address-books.php`, `dependencies.php`; Calendar `event-actor.php`, `admin-calendars.php`; Media Library `relations.php`; Notifications `deliveries.php` | 주소록 쓰기, 이벤트 발행·달력 관리, 비공개 미디어 접근, 알림 소유 | 발행과 각 서비스의 관리·데이터 접근을 따로 검사. WP/객체 가시성 조건 유지, 공통 managers role에 다시 묶지 않음 |
| Forum `axismundi-forum.php`, `includes/{actor-policy,admin,moderators,repository,topics}.php`; Note | 레거시 Forum 관리·암묵 모더레이터 및 제거 대상 | 범위 밖. 새 권한 모델로 포팅하지 않고, 교체 후 실패 여부만 보고 |

선행 확인: 이 기준에서 Actors 구현에 `actor_author` 칼럼이나 조회가 아직 없다.
2단계 전까지 이관 SQL과 권한을 바꾸지 않는다. 공개 디렉터리 미결 및 검토표를 먼저 확인받는다.

### 1단계 검토 결정 (소유자·Opus 2026-12-13)

- **관계 축은 둘로 충분하다: `actor_author`와 moderators 컬렉션(`attributedTo`) 멤버십.** managers가 대신하던 운영
  관계는 이 둘 중 하나로 옮기거나 없앤다. 셋째 관계를 만들지 않는다.
- **Group Actor 자체 편집** = 작성자(+ 기존 `manage_options` 관리자 예외). 모더레이터에게 Group 편집을 줄지는 Lemmy
  동작을 확인한 뒤 나중에 — 이번에는 주지 않는다.
- **CMS "managed" 목록** = 이 WP 사용자가 편집할 수 있는 Group(위 규칙).
- **공개 Group 디렉터리·검색·개수**는 관계가 아니라 Actor 자신의 공개 속성으로 고른다: `actor_type='Group'`, 상태 public,
  핸들 잠김, `discoverable`이 false가 아님. managers·작성자 유무를 조건에 쓰지 않는다.
- **Calendar는 Actor가 아니다(소유자).** 캘린더는 JMAP 프로토콜 아래로 격리할 대상이다 — Actor 목록을 돌며 캘린더를
  만들거나(backfill) Actor 관계로 달력 권한을 정하지 않는다. 그래서 Calendar 호출부(`primary-calendar.php` backfill,
  `event-actor.php`, `admin-calendars.php`)는 Forum·Note처럼 **이번 범위 밖**: 재설계하지 않고, managers 테이블을 직접 읽는
  SQL이 남는다는 사실을 "알려진 예외 — JMAP 격리 작업에서 제거"로 표에 적는다. 교체 후 Calendar 감사가 깨지면 목록으로 보고.

### 2단계 적용 (2026-12-13, 소유자 승인 · Opus 실행, wp-env만)

dry-run(`5e81ef2`)의 작성자 배정 4건 적용: Organization 154·Group 155 → 사용자 77, Organization 213·Group 214 → 사용자 206
(각 1행, `actor_author IS NULL`일 때만). 재실행 dry-run의 `proposed_authors`·`multiple_owners`·`current_c2s_losses`는 빈 목록.
owner 없는 151·189·190은 작성자 NULL 유지. designbusan은 하지 않았다.

**다음(Codex):** `axismundi-actors/tests/audit-account-ownership.php` 51행 단언("Storage support does not bypass handle
activation")은 현재 규칙과 반대다 — 핸들은 선택 facet이고 Actor URI로 행동할 수 있는지를 정하지 않는다(`acting-actor.php`
주석). 단언을 그 규칙으로 고친다(핸들 없는 public Actor도 작성자는 행동 가능). 그다음 3단계(판정 교체).

**작성자 NULL의 뜻(소유자 2026-12-13).** 비워 두는 것은 허용된다 — `post_author`를 비울 수 있는 것과 같다. 그 결과 그 Actor는
누구의 AP 세션에도 나오지 않고, 따라서 아무도 C2S로 그 Actor의 outbox에 쓸 수 없다. 서버가 스스로 내는 Activity(Group의
Announce, 시스템 Actor의 서명·전달 등)는 C2S가 아니므로 이 규칙과 무관하다. 3단계 감사에 "작성자 NULL Actor: 모든 사용자의
세션에 없음, outbox POST 403, 서버측 Announce는 계속"을 넣는다.

**커뮤니티 수동 승인(소유자 2026-12-13).** Lemmy Group은 inbox로 받은 글을 outbox에 `Announce`로 그대로 echo한다(서버측, C2S
아님). 우리는 그 사이에 C2S로 개입할 수 있다 — 대기 중인 제출을 Group outbox에 `Announce`(승인)하거나 하지 않는 것. 이것은
**Group으로 행동하는 일이므로 작성자만** 할 수 있고, 모더레이터는 할 수 없다(모더레이터는 자기 Person으로 Remove·Lock 등
중재). 승인 큐·자동 echo 기본값은 지금 동작 유지. 3단계 감사: 수동 승인 모드에서 작성자의 C2S Announce 성공, 모더레이터의
같은 요청 403, 자동 모드의 서버측 echo 계속.

**확정(소유자 2026-12-13): 승인은 작성자만.** 지금 `axismundi_act_review_community_post()`(`axismundi-activities/includes/
community-posts.php` 92행 근처)와 `admin-workflows.php`의 대기 글 목록·결정 경로는 사용자가 **모더레이터 Person**으로 행동할
수 있는지만 보고 그 모더레이터의 결정으로 Group이 Announce한다. 3단계에서 이 경로를 판정 교체 대상에 넣는다: 승인·거절은
**Group의 작성자**(AP 세션에 그 Group이 나오는 사용자)만, 결정 기록의 행위자는 Group. 모더레이터의 같은 요청은 403. 기존
모더레이터가 승인 권한을 잃는 것은 의도된 결과다.
