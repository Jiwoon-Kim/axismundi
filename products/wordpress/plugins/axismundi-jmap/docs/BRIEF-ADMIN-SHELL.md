# Brief — JMAP 관리 셸과 Session 판정 이전 (2026-12-13, Codex용)

읽을 것: [DESIGN-ACCOUNT-ENTITLEMENTS.md](DESIGN-ACCOUNT-ENTITLEMENTS.md) §4·§9·§13·§14,
[REVIEW-DEPENDENCY-BOUNDARIES.md](REVIEW-DEPENDENCY-BOUNDARIES.md) 맨 위 절(격리),
[BRIEF-ACTOR-AUTHOR-SESSION.md](BRIEF-ACTOR-AUTHOR-SESSION.md) 3·4단계, [BLOB-STORE.md](BLOB-STORE.md),
`axismundi-actors/docs/ADMIN-NAVIGATION.md`(Actors 메뉴를 비운 이유), `products/wordpress/AGENTS.md`.

## 왜

JMAP 서버를 설정할 wp-admin 화면이 없다(Settings › Media의 blob 저장 위치와 Todo PoC 메뉴뿐). Stalwart는 웹 관리자에서
Account·역할·설정을 다룬다. 우리도 JMAP 전용 메뉴가 있어야 FileNode 공유·Quota·역할을 얹을 자리가 생긴다. Actors 메뉴를
"Accounts"에서 "Actors"로 바꾼 것(3443d98)도 이 자리를 비우기 위해서였다.

동시에 **Session 판정을 JMAP 안으로 옮긴다.** 지금 `axismundi-jmap`은 Actors의 판정 함수에 기대고 있다
(managers 역할·workspace 접근·기본 Account). 격리 결정(2026-12-13)대로 JMAP은 Actors에서 **정체성 값만** 받는다.

## 범위 밖 — 블로커가 아님 (소유자 2026-12-13)

- `BRIEF-RETIRE-MANAGERS` 3·4단계(C2S의 managers 판정 교체, 작성자 전용 수동 승인 UI, Managers 화면 제거)는 나중에
  그룹 Actor를 볼 때 새로 한다. AP와 JMAP은 도메인 모델을 격리하므로 **이 브리프는 그것을 기다리지 않는다.**
  JMAP이 managers를 안 읽게 되는 것이 이 브리프의 결과이고, Actors 쪽 managers 코드·테이블은 건드리지 않는다.
- 역할 권한(L1~L3)·Quota 편집·관리 REST(§13) 구현. 자리만 만든다.
- Todo PoC 메뉴 이동. FileNode 화면.

## 1. Session 판정을 JMAP 소유로

Actors에서 받는 값(유지): id·uuid·URI, AS2 type, 상태, 표시 이름, WebFinger 주소(Account `name`), `actor_author`,
사이트 role 포인터(system Actor).

JMAP이 소유하게 되는 판정 — 아래 호출을 JMAP 함수로 바꾼다:

| 지금 | 위치 | 바꿀 것 |
|---|---|---|
| `axismundi_actors_account_role` | `integrations/wordpress/blob-store.php:329,335`, `modules/todo-poc/store.php:122` | JMAP 접근 판정(아래) |
| `axismundi_actors_resolve_workspace`·`workspace_options` | `integrations/wordpress/accounts.php:41-58` | JMAP 접근 판정 |
| `axismundi_actors_account_access_ready`·`default_account` | `modules/rfc8620/session.php:28-52` | JMAP 준비 검사·`primaryAccounts` 규칙 |
| `axismundi_actors_account_is_personal` | `session.php` | `actor_author` **값**을 읽어 JMAP이 비교 |

**JMAP 접근 판정** (User u, Account a):

```txt
author     a의 Actor actor_author == u            → isPersonal:true, 쓰기 가능
delegate   JMAP 위임 행 (a, u, rights read|write) → isPersonal:false, rights대로 (isReadOnly = read)
share      객체 공유(Todo·FileNode의 shareWith)   → isPersonal:false, 그 capability만 (§5.2a, 지금 경로 유지)
없음       Session에 안 나옴
```

- **위임 행은 JMAP 테이블**(`ax_jmap_account_delegates` 같은 이름 — 기존 테이블과 겹치지 않게 grep 확인). Actors의
  `ax_actor_managers`를 읽지 않는다. 자동 이관하지 않는다 — 대신 dry-run 하나: 지금 managers 경로로 JMAP에 접근하는데
  새 판정으로 잃게 되는 (User, Account) 목록을 출력한다. 적용은 Opus가 Session 페이지에서 위임 행을 만드는 것으로 한다.
- `actor_author`가 NULL이면 author 경로는 없다(위임·공유만).
- system Actor의 Account는 `manage_options` User에게 위임과 같은 방식으로 — 규칙을 JMAP 안에 한 함수로 둔다.
- 판정 함수는 `$user_id`를 인자로 받는다. `current_user_can()`·현재 User에 기대는 곳을 `user_can($user_id, …)`로 바꾼다 —
  Session preview가 관리자 기준으로 새지 않게(§9).
- `primaryAccounts` 규칙은 BRIEF-ACTOR-AUTHOR-SESSION 3단계 그대로: 저장된 선택이 유효하면 유지, 아니면 그 capability를 쓸 수
  있는 개인 Account 중 가장 이른 것. **저장은 JMAP user meta**(Actors 쪽 기본 Account 저장을 읽지 않는다).

## 2. 메뉴 — 최상위 "JMAP"

Stalwart 웹 관리자의 정보 구조(Directory › Accounts · Roles / Settings)를 따르되 WordPress 관례로:

```txt
JMAP                          admin.php?page=axismundi-jmap            manage_options
 ├ Accounts                   (위 slug의 기본 화면) — WP_List_Table
 ├ Settings                   admin.php?page=axismundi-jmap-settings
 └ (숨김) Account             admin.php?page=axismundi-jmap-account&account=aN
Users › JMAP Session          users.php?page=axismundi-jmap-session[&user_id=N]   read(본인) / manage_options(타인)
```

- **Accounts 목록**: Account id(`aN`), 이름(WebFinger 주소), Actor 화면 링크(Actors 메뉴), 작성자, 위임 수, 켜진 data
  capability(Todo 등 — 각 모듈이 등록한 것). 검색·페이지는 WP 관례.
- **Account 화면**: 위 정보 + 이 Account에 접근하는 User 표(경로 author / delegate / share, rights, 각 Session 화면 링크)
  + 위임 추가·변경·삭제 폼(admin-post, nonce, `manage_options`). 작성자 변경 칸은 두지 않는다 — Actors 화면 링크만.
  §9의 "역할 기본값 → 덮어쓰기 → 실효값" 세 칸은 **빈 자리로 표시만**(L1 미구현이라고 적는다).
- **Settings**: Session의 core capability 값(maxSizeUpload·maxCallsInRequest … 지금 상수인 것)을 읽기 전용으로 보여 주고,
  blob 저장 위치는 Settings › Media 섹션을 유지하고 여기서 링크. 저장 위치를 옮기는 것은 이 브리프 밖.
- 메뉴 아이콘·위치는 Actors 바로 아래. 하위 page slug는 `axismundi-jmap-*`.

## 3. JMAP Session 페이지 (BRIEF-ACTOR-AUTHOR-SESSION 3단계를 여기서 한다)

§9 "사용자 JMAP Session 화면"대로. 이 브리프에서 하는 칸:

- **Accounts**: 이 User에게 나가는 Account — author(읽기 전용, Actors 화면 링크), delegate 행(관리자만 추가·변경·삭제),
  share(읽기 전용, 어떤 객체 공유인지).
- **Default**: capability별 `primaryAccounts` — 후보는 그 capability를 쓸 수 있는 Account만. 본인도 변경 가능.
- **Session preview**: 그 User 기준 `Session::build($user_id)` JSON + capability 표. 읽기 전용.
- **Permissions**: 자리만(L1~L3 미구현 문구).
- profile.php·user-edit.php에는 요약 몇 줄 + 링크(§9). users.php 행 동작에 "JMAP Session" 링크.
- 저장 경로는 profile 폼과 분리된 admin-post(`edit_users`로 JMAP 권한을 줄 수 없다 — §9).

## 4. 단계 — 단계마다 커밋

1. 판정 이전(§1) + 위임 테이블 + dry-run 스크립트. 화면 없음. 기존 Session 출력이 바뀌는 (User, Account)는 dry-run에만
   나오고 실제 적용은 2단계 화면 뒤.
2. 메뉴 셸 + Accounts 목록 + Account 화면(위임 편집).
3. JMAP Session 페이지 + profile 요약 + users.php 링크.

## 감사 — 복잡한 fixture부터

§14.1 fixture + 작성자 변경 + 위임을 한 번에:

- Group G(작성자 A), Person P(작성자 B). C에게 G 위임 `read`, D에게 G 위임 `write`. E는 G의 Todo 목록 하나만 공유받음.
- A: G가 `isPersonal:true`. C: G `isPersonal:false`·`isReadOnly:true`, 쓰기 메서드 `forbidden`. D: 쓰기 성공.
  E: G가 Todo capability만. 위임 삭제 → C의 Session에서 G가 빠짐, `state` 바뀜.
- G의 작성자 A → B: A의 Session에서 G 빠짐(위임 없으므로), B에 `isPersonal:true`. **C·D 위임과 E 공유는 그대로.**
- `ax_actor_managers`에 행이 있어도 JMAP 결과가 달라지지 않는다(행을 넣고 빼며 Session 비교).
- `axismundi-jmap` 비-테스트 코드에서 `axismundi_actors_account_role|resolve_workspace|workspace_options|
  account_access_ready|default_account` grep 0건.
- 관리자가 타인 Session preview를 볼 때 결과가 그 User 기준(관리자에게만 보이는 Account가 섞이지 않음).
- 비관리자는 Accounts·Account·Settings 접근 불가, 타인 Session 페이지 불가, 본인 Default 변경 가능.
- 커밋하지 않고 둔 `tests/audit-permission-crossing.php`·`tools/wp-env/audits.json`은 이 감사에 맞춰 정리하되 커밋 여부는
  Opus 확인 후.

## 하지 말 것

- Actors의 managers 코드·`ax_actor_managers`·`personal_owner_user_id` 변경.
- AP·C2S 권한 변경(작성자 전용 승인 포함).
- 관리 REST 구현, L1~L3·Quota 편집, blob 저장 위치 이동.
- designbusan 스테이징 쓰기.
