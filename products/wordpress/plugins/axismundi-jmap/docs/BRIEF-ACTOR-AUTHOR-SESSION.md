# Brief — `actor_author`와 JMAP Session 파생 (2026-12-13, Codex용)

읽을 것: [DESIGN-ACCOUNT-ENTITLEMENTS.md](DESIGN-ACCOUNT-ENTITLEMENTS.md) §4(네 축 표, `actor_author`, principal,
기본 Account 규칙), §9(JMAP Session 페이지), §14(복잡한 경우부터). `products/wordpress/AGENTS.md`.

## 범위

Actors가 원천(`actor_author`)을 갖고, JMAP Session이 거기서 `isPersonal`과 `primaryAccounts`를 파생한다.
**하지 않는 것:** AP 세션 principal 재정의와 `ax_actor_managers` 폐기(Principal 범위 미결), 컬렉션 role 부착
시스템(`axismundi-activities/docs/DESIGN-COLLECTION-MODELS.md` §4a, 별도 작업), 클라이언트 변경.

## 지금 코드 (읽고 시작할 곳)

- `axismundi-actors/includes/repository.php` — actors 테이블 `personal_owner_user_id`(168행), `get_personal_owner_user_id()`
  (901행 근처), Person 조건이 섞인 조회(2899행 근처).
- `personal_owner_user_id`를 쓰는 비-테스트 파일 6개: `axismundi-actors/includes/{account-access,account-operations,
  cms-directory,principals,repository}.php`, `axismundi-activities/includes/c2s-session.php`.
- `axismundi-actors/includes/account-access.php` 100행 근처 — 개인 Account 조회가 `personal_owner_user_id`로 한다.
- `axismundi-jmap/modules/rfc8620/session.php` `accounts()` — `primaryAccounts`를 `axismundi_actors_default_account()`로
  채운다.

## 단계 — 단계마다 커밋

### 1. `actor_author` 칼럼과 이관

- actors 테이블에 `actor_author bigint unsigned NULL`(+ 인덱스). 값은 `personal_owner_user_id`에서 복사. DB 버전 올리고
  마이그레이션은 재실행해도 같은 결과.
- `personal_owner_user_id` 호출부를 **전수** 분류한다(`rg -n personal_owner_user_id` bare token, 함수 삭제 체크리스트).
  각 호출부가 네 축(작성자 / principal / 모더레이터 / 페르소나) 중 무엇을 묻는지 표로 남기고 그대로 바꾼다.
  **"관리형 Actor인가" 판정을 `actor_author IS NULL`로 기계 치환하지 않는다** — 작성자가 있는 Group도 관리형이다.
  principal을 묻는 호출부는 지금 동작을 보존한 채 두고 표에 "principal — 후속 작업"으로 표시한다.
- 칼럼 삭제는 이 브리프에서 하지 않는다. 읽는 곳이 0이 되었음을 보이는 데까지.

#### 1단계 호출부 전수 분류 (스키마 40)

| 호출부 | 축과 처리 |
|---|---|
| Actors `repository.php`: 스키마·업그레이드·과거 언어 기본값 | 작성자. 이전 칼럼은 이관과 역사적 설치 경로에만 사용 |
| Actors `repository.php`: `get_actor_author()`, `create_local()`, `ensure_for_user()` | 작성자. 신규 호출자는 새 키 사용, 이전 생성 인자와 칼럼 쓰기는 롤백 호환용 |
| Actors `repository.php`: `get_scope()` 계열, 사용자 조회 | 옛 분류/라우팅 호환. managers 및 Person 전송 fallback 유지. 작성자 편집 전에 이 호출부의 독립성을 재확인 |
| Actors `account-access.php` | 작성자 조회는 새 칼럼. 기존 personal 판정의 owner 검사와 역사적 principal 이관은 유지 |
| Actors `account-operations.php`, `cms-directory.php` | 작성자 입력/표시. CMS 응답의 기존 키 이름은 호환 유지 |
| Actors `principals.php` | principal 회수 보호. 이 단계에서는 양쪽 작성자 값이 같으므로 권한 변화 없음. 작성자 편집 전 보호 규칙 분리 필요 |
| Activities `c2s-session.php` | 작성자 표시만 새 칼럼. AP 세션 후보 및 C2S 권한 관리는 그대로 |

이 단계는 칼럼과 기존 귀속값만 옮긴다. managers에서 작성자 추정, 작성자 변경 UI,
JMAP `primaryAccounts`와 권한 변경은 포함하지 않는다.

### 2. 작성자 변경 표면

- Actor 편집 화면(CMS)에서 작성자를 바꿀 수 있다. 권한은 `post_author` 변경과 같은 결 — 관리자(정확한 capability는
  기존 Actor 관리 capability를 따르고 문서에 적는다). 작성자 변경은 운영 권한·모더레이터·페르소나·JMAP 위임을 건드리지
  않는다.

구현: Local Actors 목록에 Author를 표시하고 Actor Profile 및 Managed actors에서 `manage_options`가
있는 관리자가 편집한다. 시스템 Actor와 tombstone은 변경하지 않는다. 이전 운영/라우팅 규칙은 이 단계에서
`get_legacy_personal_owner()` 또는 옛 칼럼으로 명시적으로 분리한다. 작성자 변경은 해당 레거시 값을 쓰지 않는다.

### 3. JMAP Session 파생

> 2026-12-13: 이 단계와 4단계 감사는 [BRIEF-ADMIN-SHELL.md](BRIEF-ADMIN-SHELL.md)로 옮겨 그 브리프에서 한다(판정 이전·
> 위임 테이블·Session 페이지). 아래는 원래 기록.

- `isPersonal` = 이 Account의 Actor의 `actor_author` == 이 User. AS2 type 조건 없음(Group·Organization도 작성자에게 `true`).
- 작성자 아닌 User에게 나가는 Account는 위임 경로로만(지금 공유·접근 경로 유지, `isPersonal:false`).
- `primaryAccounts` 기본값(§4 규칙): capability별로, 저장된 선택이 유효하면 유지; 없거나 무효면 그 capability를 쓸 수
  있는 개인 Account 중 하나면 그것, 둘 이상이면 원래 있던 것(가장 이른 것). AP 활성 Actor 선택은 영향 없음.
- JMAP Session 페이지 `users.php?page=axismundi-jmap-session[&user_id=N]`(§9): capability별 기본 Account 선택(본인 수정
  가능), Accounts 목록(작성자 Account는 읽기 전용 표시 + Actor 화면 링크, 위임 행). Permissions 편집은 이 브리프 밖.
- Session 내용이 바뀌면 `state`가 바뀐다(해시) — 작성자 변경·기본값 변경 전후로 실측해 적는다. 클라이언트 자동 갱신
  (BRIEF-SESSION-REFRESH 2단계)이 이것을 쓴다.

### 4. 감사 — 복잡한 fixture부터

§14.1 fixture에 **작성자 변경**을 더해 한 번에 본다:

- Group G의 작성자 A → B. A의 Session에서 G가 빠지거나(위임 없으면) `isPersonal:false`(위임 있으면), B의 Session에
  `isPersonal:true`로 나온다. **C2S 발행 권한·`ax_actor_moderators` 멤버·JMAP 위임 행·동작 프로필은 바뀌지 않는다.**
- 개인 Account 둘(Person + 작성자인 Group) → 기본값은 이른 것, 페이지에서 바꾸면 유지, 바꾼 Account의 작성자가
  바뀌어 무효가 되면 규칙대로 다시 정해진다.
- 작성자 없는 Actor(NULL)는 누구의 Session에도 `isPersonal:true`로 나오지 않는다.
- 커밋하지 않고 둔 `tests/audit-permission-crossing.php`·`tools/wp-env/audits.json` 변경은 이 단계에서 정리해 함께
  커밋한다(Opus 확인 후).

## 하지 말 것

- `ax_actor_managers` 행을 지우거나 `actor_moderators`로 옮기지 않는다.
- `personal_owner_user_id` 칼럼을 삭제하지 않는다(1단계 끝 = 읽는 곳 0).
- designbusan 스테이징에 쓰지 않는다. wp-env에서만.
