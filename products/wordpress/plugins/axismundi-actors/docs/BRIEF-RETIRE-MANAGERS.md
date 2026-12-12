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
