# BRIEF: JMAP Account 권한 슬라이스 1 — 저장·판정식·G/S·권한 등록 (Codex용)

2026-12-15. 결정 소유자, 작성 Opus. 설계 원본: `DESIGN-ACCOUNT-ENTITLEMENTS.md`(이하 §). 이 브리프는 그 문서의 **§14.3
2단계** 중 JMAP 쪽을 잘라 낸 것이다. 설계를 다시 쓰지 말고 §를 따라 구현한다. 설계와 코드가 어긋나 보이면 멈추고 보고.

출시 맥락: core `0.1.1`이 wp.org 심사 중(`eff6358`). 이 작업은 `0.1.2-dev`로 간다. **심사 수정 요청이 오면 그건
`eff6358` 기준 별도 작업이고, 이 슬라이스와 섞지 않는다.**

## 0. 결정 (다시 묻지 말 것)

- 판정식은 §5.2 그대로: `A(account) = P_등록 ∩ (역할 ∪ 덮어쓰기 allow) − deny`,
  `U(user, account) = A ∩ WP(user) ∩ G(user, account)`, Session 노출 ⇔ `G ∨ S`(§5.2a). deny는 어느 층에서든 이긴다.
  Replace는 자기 층 안에서만 대체한다(§5.2b).
- 저장 단위는 **권한 이름 목록**, `read`/`write`/`admin`은 프리셋(§5.2). 공유(`…Share`)는 프리셋에 없음.
- Account 종류 없음, Account당 역할 하나(§11-1). quota는 키 단위 대체, 기본값 발명 금지(§6, §11-2·4).
- 위임(G 부여·회수)은 첫 버전 **사이트 관리자만**. 공유 ≠ 위임: 공유받아도 G가 생기지 않는다(§5.2a).
- 기본 역할은 첫 활성화 때 **미리 채워** 만든다. Todo는 기본 역할에 포함(§5 L1).
- **§11-3 역할 게이트 세분도: capability당 WP cap 하나**(노출만, 읽기/쓰기는 G가 정함) — 소유자 확인 전 기본안으로 구현.
- **FileNode 권한도 이 슬라이스에서 등록한다.** 엔진이 등록 안 된 메서드를 거부하게 되는 순간 FileNode가 깨지기 때문이다.
  FileNode는 기본 `user` 역할에 Files 읽기·쓰기 포함, `fileNodeShare`는 끔 — 소유자 확인 전 기본안.

## 1. 범위

**포함**
1. **감사 먼저(별도 커밋).** 로컬에만 있는 `tests/audit-permission-crossing.php`와 `tools/wp-env/audits.json` 등록을 넘겨받는다.
   - 새 accountId(UUID) 형식에 맞춘다(지금 `a<숫자>`로 픽스처 단계에서 멈춤).
   - **A5는 이미 통과해야 하는 회귀 검사**로 옮긴다(`account_access()`는 managers를 보지 않는다, `accounts.php:51`).
   - fixture를 §14.1 전체(u1·u2·u3·u4·admin, A1~A8)로 넓히고, 현재 코드에서 어느 단언이 왜 실패하는지 표로 기록한
     뒤 커밋한다(known-positive 기준선). 구현 커밋과 분리.
2. **저장(§5.3).** `account_roles`·`account_role_permissions`·Account `role_slug`/`permissions_mode`·`account_permissions`·
   quota 두 표·`account_access`(G)·`access_permissions`. DB 버전 올리고 마이그레이션 1회.
   - 이관: `ax_jmap_account_capabilities` `enabled=1` → 그 capability 권한 전부 allow, `limits_json` 키 → 같은 이름 quota.
   - 이관: `ax_jmap_account_delegates`(현행 G의 단순형, `rights` read/write) → `account_access` 프리셋. 스테이징에도 이 표가 있다.
   - **동작 변화 0**: 업그레이드 전후 기존 사용자 Session 바이트 동일(§12).
   - **이관 규칙(2026-12-15, Codex 중단 지점 반영)**: 지금 노출은 정책 행만으로 정해지지 않는다 — FileNode·Blob은 행 없이
     전 Account에 노출, Todo는 행이 있어야 노출, 구독자도 `read`가 있어 FileNode가 보인다. 그래서 **기존 설치는 현재
     실효 노출을 보존하고, 새 설치에만 새 기본값**을 적용한다.
     - WP 역할 대응표: 업그레이드 시 현재 `read`를 가진 WP 역할 전부 → `user`로 시드. 새 설치는 권장표(구독자 = 역할 없음).
     - 업그레이드의 `user` 기본 역할에는 기존 opt-in인 Todo와 Principal 권한을 넣지 않는다. 기존에 활성화된
       Account만 허용 덮어쓰기를 받는다. Todo 포함 기본값은 새 설치에만 적용한다.
     - Account마다 "현재 실효 노출"과 "역할이 주는 것"의 **차이만** 덮어쓰기 행으로(역할엔 있으나 지금 안 보임 → deny,
       지금 보이나 역할엔 없음 → allow). replace로 통째 고정하지 않는다 — 덮어쓰지 않은 항목은 이후 역할 편집을 따른다.
     - 감사: 구독자·저자·관리자 Account, Todo 켠/안 켠 Account를 모두 담은 fixture로 전후 Session 바이트 대조.
       새 설치 fixture에서는 구독자 Account `accountCapabilities {}`를 따로 단언.
3. **권한 등록.** 모듈이 capability 등록 시 권한 이름과 메서드→권한 매핑을 함께 등록(§5.2 마지막 항목). 엔진은 호출마다 검사,
   매핑 없는 메서드는 거부. `/set`은 create·update·destroy를 **항목별로** 다른 권한으로 검사(한 요청에 섞인 경우 항목별 결과).
   등록 대상: core(Blob upload/download, §6), Blob 메서드(blob·blob2), Todo·TodoList·Principal, FileNode.
4. **판정식·Session.** `account_actors()`·`resolve_account_actor()`·blob 업로드가 U로 판정. `accountCapabilities`는 U에 그
   capability 권한이 하나라도 있을 때만, `isReadOnly`는 쓰기 계열이 하나도 없을 때. `isPersonal` = Actor `actor_author`
   (§4, 저장 안 함).
5. **L3 WP cap 게이트.** 진입 `axismundi_jmap_access`(http.php의 `read` 대체) + capability별 cap. 업그레이드 때 `read` 가진
   역할에 한 번만 부여(부여 기록 옵션), 관리자가 뺀 건 다시 넣지 않음. 판정은 요청한 User의 역할.
6. **기본 역할·대응표.** `user` 등 기본 역할 시드(§5 L1), WP 역할 → Account 역할 대응표(§10.2, 사이트 옵션), 개인 Account
   기본값 inherit(`set_user_role` 따라감), 직접 지정은 고정.
7. **S 경로(§5.2a).** todo-poc의 `shareWith`로 끝까지: 공유받은 User의 Session에 그 Account가 `isPersonal:false`·공유 타입
   capability만, `/get`·`/query`·`/changes`가 공유 범위로 잘림, G 안 생김. **G와 S 동시(A7)** 항목별 판정.
8. **quota.** `maxDiskBytes`·`maxPendingUploads`(§6) — 업로드 잠금 안에서 경계값(한도=사용량+증가분 허용, +1 거부).
   값 없는 층은 제한 없음.
9. 기존 Todo 정책 행만 새 저장으로 이관한다. wp-admin Todo 화면과 Enable REST 어댑터는 제거하고,
   대체 어댑터를 두지 않는다. 관리 화면에서는 다음 슬라이스의 Account 역할·권한으로 기능만 관리한다.

**제외(다음 슬라이스 이후)**
- **C2S 분리**(§4: `can_act_as()` 이동, `ax_actor_managers`·`personal_owner_user_id` 폐기). AP 쪽 principal 범위가 미결(§4
  "다음에 정할 것")이라 이번에 손대지 않는다. A8의 "outbox POST 403"은 이미 통과해야 하는 검사로 남긴다.
- 관리 화면(§9)과 관리 REST(§13). 이번엔 PHP 함수 계약(감사가 부르는 `set_account_access`·`save_account_role`·
  `set_account_role`·`delete_account_*`)까지만.
- FileNode 공유(`fileNodeShare`·shareWith 집행). 권한 이름만 등록하고 집행은 나중(§14.2 마지막: FileNode 합격 조건).
- PushSubscription, 클라이언트.

## 2. 지켜야 할 것

- 프로토콜 도메인 격리: JMAP은 Actors에서 **정체성 값만**(작성자·UUID·상태) 받는다. 권한 판정을 Actors에 기대지 않는다.
- 공개 계약 불변: accountId·Session 모양·메서드 이름·capability URI. 바뀌는 건 "누가 무엇을 보는가"뿐.
- 새 전역 함수 추가 전 정확한 이름으로 grep. 새 `phpcs:ignore` 금지(Plugin Check ERROR 늘리지 말 것 — 제출본은 7개).
- 감사의 사용자·Actor 정리는 감사가 만든 것만(user-scope 일괄 삭제 금지). 사용자 생성 시 Person이 자동 생성된다.
- 컨테이너 안 HTTP 감사는 `AX_JMAP_HTTP_ORIGIN=http://wordpress`·`AX_C2S_HTTP_ORIGIN=http://wordpress`. S3 감사 금지.

## 3. 보고

1. 감사 기준선 표(현재 코드에서 실패한 단언·이유) — 구현 전 커밋.
2. 구현 커밋별: 마이그레이션(전후 Session 바이트 대조, 이관 행 수), 판정식 진리표 결과(§12), §14.2 항목별 통과.
3. 접힘 확인(§14.2 마지막): u2·A6 같은 단순 User의 Session이 "user = account" 모양으로 나오는지.
4. 기존 감사 전체(JMAP·FileNode·Activities C2S) 결과, Plugin Check ERROR 수.
5. 설계와 어긋나 결정이 필요한 곳 목록. 로컬 커밋만.
