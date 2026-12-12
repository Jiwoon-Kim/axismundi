# 설계 — JMAP Account 역할·사용자 Session·권한 계통 분리 (2026-12-12)

상태: **설계 초안, 미구현.** 결정이 필요한 항목은 §11에 모았다.

FileNode(`axismundi-jmap-file`)·RFC 9404 모듈보다 먼저 이 층을 정한다. FileNode는
폴더별 `myRights`와 저장 용량 한도를 이 층 위에 올려야 하기 때문이다.

## 1. 명세가 정한 층 — Account에는 `myRights`가 없다

```txt
Session.capabilities          서버가 지원하는 기능(서버 단위)            RFC 8620 §2
Account.isReadOnly            Account 전체가 읽기 전용인가(요약)         RFC 8620 §2
Account.accountCapabilities   이 Account에서 쓸 수 있는 기능과 그 제한   RFC 8620 §2
<객체>.myRights               이 폴더/주소록/캘린더에서 할 수 있는 일    타입별 명세
                              (Mailbox RFC 8621, AddressBook RFC 9610,
                               Calendar, FileNode 초안 …)
Principal·공유                누가 무엇을 공유받았나                     RFC 9670
```

`myRights`는 데이터 타입이 정의하는 객체 속성이다. Account 층과 객체 층을 섞지 않는다.
이 문서는 **Account 층**(어떤 Account에 어떤 기능을, 누구에게, 어떤 한도로)을 다룬다.
객체 `myRights`는 각 기능 모듈이 계산하며 §8에 경계만 적는다.

## 2. 지금 있는 것

| 층 | 현재 구현 | 위치 |
|---|---|---|
| 서버 지원 기능 | 레지스트리에 등록된 capability. Session 최상위 `capabilities`는 사용자와 무관하게 등록된 것 전부 | `modules/rfc8620/session.php` `build()` |
| Account 존재 | 로컬 Actor = Account(`a<identity id>`). Actor 생성 hook으로 행 생성, 활성화 시 backfill | `account-store.php` `provision_account()` |
| Account별 관리자 허가 | `ax_jmap_account_capabilities(account_id, capability_uri, enabled, limits_json, …)`. **행 없음 = 거부**. `manage_options`만, CAS | `account-store.php` `account_policy()`·`set_account_policy()` |
| 사용자–Account 관계 | Actors 운영 역할(`owner`/`manager`/`editor`, `ax_actors_managers`)을 **C2S 발행과 함께 씀**. 역할이 하나라도 있으면 Session에 Account가 나오고, owner/editor면 쓰기 | `workspaces.php`·`session.php` `project_account()` |
| 한도 집행 | `check_account_limit()` — 기능 backend가 자기 잠금 안에서 호출 | `runtime.php` |
| WP 역할 | `current_user_can('read')` 하나 | `http.php` |
| 객체 `myRights` | todo-poc에만 | `modules/todo-poc/methods.php` |
| Core 업로드 | 정책 체계 밖. Account 운영 역할 owner/editor만 확인, 한도 없음 | `blob-store.php` |

현재 Session에 나오는 `accountCapabilities`는
`관리자 허가 행 ∧ provider grant(Actor, User)`이다. 허가 행을 만드는 곳은 todo-poc
"Enable" 버튼 하나뿐이라, 새 Account는 모든 기능이 꺼진 채 시작한다.

## 3. 유지할 기존 결정

이 설계는 아래를 바꾸지 않는다. 바꿔야 한다면 소유자 결정이 먼저다.

- **관리자 결정 없이는 기능이 생기지 않는다.** 플러그인 설치·owner 역할·핸들 등록만으로
  capability를 만들지 않는다(IMPLEMENTATION-SESSION). 아래의 Account 역할·종류별 기본 역할도
  관리자가 저장한 결정이므로 이 원칙 안에 있다. 역할과 개별 허가가 **둘 다 없으면 거부**.
- **Actor owner는 자기 Account에 기능을 스스로 부여하지 못한다.** 역할·허가 저장은 `manage_options`.
- **관리자 허가는 그 Actor를 운영할 권한이 아니다.** 허가를 저장한 관리자가 그 Account에 접근하게 되지 않는다.
- **Core는 Account 허가 대상이 아니다**(서버 단위). `set_account_policy()`가 CORE를 거부하는 것 유지.
- **매 메서드마다 재판정.** Session snapshot은 인가 증명이 아니다. 한 batch 안 호출 사이에서도 다시 본다.
- **`isReadOnly`는 요약일 뿐.** 한 기능이 쓰기 가능하다고 다른 기능의 쓰기를 허용하지 않는다.
- 내부 정책 키와 JMAP capability URI를 같은 저장 계약으로 고정하지 않는다(ARCHITECTURE).

## 4. 두 계통 분리 — C2S 발행 권한 ≠ JMAP Account 권한

Actor가 C2S POST(outbox)로 할 수 있는 것과, 같은 Actor의 Account에서 JMAP으로 할 수 있는 것은
**별개의 권한**이다(소유자 결정 2026-12-12). 지금은 둘이 같은 행에서 나온다.

```txt
현재
  ax_actors_managers(identity, principal, role)
     ├─ axismundi_actors_can_act_as()            → C2S outbox, 발행, Like/Follow …   (Activities)
     └─ axismundi_actors_resolve_workspace()      → JMAP Account 노출                 (JMAP)
        axismundi_actors_account_role() owner/editor → JMAP 쓰기, blob 업로드
```

Group의 `editor`로 지정하면 그 Group으로 글을 올릴 수 있고, 동시에 그 Group Account의
파일·연락처를 JMAP으로 고칠 수 있게 된다. 반대로 파일만 맡기려 해도 발행 권한까지 줘야 한다.

**분리 후**

```txt
Actors     정체성·생명주기·개인 소유(personal_owner_user_id)
           ax_actors_managers = "이 Actor로 행동(발행)할 수 있는 사람"  → C2S 전용
JMAP       ax_jmap_account_access(account_id, user_id, relation, rights, granted_by, …)
             relation = personal | delegate    → Session isPersonal 은 이것의 결과
           ax_jmap_access_permissions(account_id, user_id, permission, effect)
             = 프리셋에 대한 이 User만의 권한 가감(§5.3)
           = "이 Account의 데이터를 JMAP으로 다룰 수 있는 사람"        → JMAP 전용
```

- **`isPersonal`도 JMAP 소유다.** Actors의 `personal_owner_user_id`는 Actor(발행 정체성)의 소유이고,
  JMAP의 `relation=personal`은 "이 User의 개인 Account"라는 JMAP 관계다. 관리자가 JMAP 쪽을 바꿔도
  Actor 소유권·C2S 발행 권한은 바뀌지 않는다(반대도 마찬가지).
- **유일한 자동 행: 개인 Account 시드.** Actor 생성 hook(`provision_account()`)에서 개인 Person Actor면
  그 `personal_owner_user_id`에게 `relation=personal, rights=write` 한 행을 만든다. 사용자 생성 →
  개인 Account가 바로 쓰이게 하는 최소 규칙이고, 이후에는 독립적으로 편집된다. 활성화 backfill도
  기존 개인 Actor에 대해서만 같은 행을 만든다(현재 `isPersonal` 동작 보존).
- **JMAP 접근 권한**은 JMAP이 소유하고, `account_actors()`·`resolve_account_actor()`·blob 업로드가
  Actors 운영 역할 대신 이것을 본다. `read`/`write`/`admin`은 권한 목록의 프리셋이다(§5.2).
- **C2S 쪽**은 바꾸지 않는다. JMAP 접근을 받았다고 `can_act_as()`가 참이 되지 않는다.
- **Actors의 `resolve_workspace()`**는 "식별·상태 검사"로만 남기고, 관계 판정은 각 계통이 한다.
  이 API를 다른 플러그인이 접근 판정으로 쓰고 있으면 먼저 호출부를 감사한다.
  주의: 지금 `can_act_as()`는 `can_access_workspace()`(= managers 역할 존재)에 기대고 있으므로,
  분리할 때 managers 판정을 `can_act_as()` 안으로 옮겨 C2S 동작이 그대로인지 확인해야 한다.
- **개인 소유가 없는 Actor**(Group 등)에는 자동 JMAP 접근이 없다. Actor 최초 owner에게도 주지 않는다.
  생성 화면이 두 권한(발행 managers·JMAP 접근)을 함께 줄 수는 있지만 각각 명시적 부여다.
  managers에 사람을 추가해도 JMAP 접근은 늘지 않는다.
- **누가 위임하나.** 첫 버전은 **사이트 관리자만** 다른 User에게 JMAP 접근을 부여·회수한다(§5.2a).
  Account owner도 못 한다. 관리자가 접근을 부여해도 관리자 자신이 그 Account에 접근하게 되지는 않는다.
- **RFC 9670 공유와의 관계.** 객체 단위 공유(`shareWith`)로 받은 Account는 `isPersonal:false`로
  Session에 나온다. Account 단위 위임(이 표)과 객체 단위 공유는 둘 다 JMAP 계통이다.
- **이관.** managers 행을 JMAP 접근으로 **자동 복사하지 않는다**(같은 이유). 분리 시점에 managed
  Account의 JMAP 접근은 비고, 관리자가 다시 부여한다. 배포 전에 스테이징의 managed Actor와
  managers 행 수를 세어 무엇이 사라지는지 목록으로 보고한다.
- **기본 Account(`primaryAccounts`)도 JMAP 소유.** User × capability → Account를 JMAP이 저장한다.
  Actors purpose 기본값은 값이 없을 때의 초기 힌트일 뿐이고, ActivityPub 발행 Actor를 바꿔도 JMAP
  기본 Account는 바뀌지 않는다. 후보가 그 기능을 실제로 못 쓰면 그 항목을 내지 않는다.

## 5. 실효 판정식 — 기능이 아니라 동작 권한(Permissions)을 Account에 할당하고 User에게 나눠 준다

소유자 정리(2026-12-12): Account에는 accountCapabilities와 `myRights`가 다룰 **동작**을 할당하고,
그 동작 중 무엇을 어느 User에게 줄지를 정한다. Stalwart의 Permissions를 본 이유가 이것이다.

### 5.1 Stalwart에서 가져오는 것과 다른 것

Stalwart는 계정 = 사용자라서 권한을 계정 하나에 계산한다. 우리는 Account(Actor) ≠ User라서
같은 권한 어휘를 **두 번** 적용한다(Account 상한, User 몫).

| Stalwart | 우리 |
|---|---|
| 권한 = 동작 이름. 프로토콜 `jmap<Type><Op>`(`jmapEmailGet`, `jmapMailboxCreate`), 기능 `emailSend`, 관리 `sys<Object><Op>`, 단독 `unlimitedUploads`·`fetchAnyBlob` | 같은 방식. `jmap<Type><Op>` + 기능 동작. 관리 동작은 JMAP 권한이 아니라 WP `manage_options`·§13 REST |
| `x:Role` = `enabledPermissions`·`disabledPermissions`·`roleIds`(포함) | Account 역할 = 권한 세트 + quota 키 값. **포함 역할(roleIds)은 첫 버전에 없음** |
| 계정의 `permissions`: Inherit / Merge / Replace | 같은 세 모드. Merge = 역할 + Enabled − Disabled, Replace = 명시 목록만 |
| disabled가 모든 출처보다 우선 | 같음. 어느 층의 disabled도 아래 층에서 되살릴 수 없음 |
| "부여자는 대상의 실효 권한을 모두 가져야 함" | 위임하는 Account owner는 자기가 가진 권한 안에서만 줄 수 있음 |
| 권한 ⟂ 리소스 ACL, **둘 다 필요** (`imapSelect` + 메일함 ACL) | 같음. 권한 없으면 객체 ACL이 허용해도 불가 |
| 공유 자체는 권한이 아님(소유자가 ACL로) | **다름**: Account 상한으로 공유를 끌 수 있게 `<type>Share` 동작을 둔다(소유자 요구) — NON-STANDARD 아님, 서버 정책 |
| 기본 역할은 첫 시작에만 생성, 새 권한은 기존 역할에 자동 추가 안 됨 | 같음. 모듈이 새 권한을 등록해도 기존 역할에 넣지 않음(§3) |

### 5.1a Stalwart 계정 편집 화면 실측 (로컬 `x:Account/User/c`, 2026-12-12)

로컬 Stalwart WebUI에서 alice 계정 편집 화면을 열어 확인했다(저장하지 않음).

```txt
Groups & Roles
  Groups        소속 그룹 (team@example.org)
  Roles         User role / Administrator role / Custom role(역할 목록 선택)
  Permissions   Inherited permissions                       ← 역할 것 그대로
                Permissions are combined with inherited     ← Merge: Enabled 목록 + Disabled 목록
                Permissions replace all inherited           ← Replace
Quotas          객체 종류별 키: Maximum number of emails / mailboxes / files / folders / calendars /
                calendar events / address books / contact cards / Sieve scripts / identities /
                push subscriptions / app passwords / API keys … / Maximum disk space (bytes)
```

권한 목록의 JMAP 부분은 **데이터 타입 × 메서드**로 촘촘하다:

```txt
<Type>  Get · Changes · Query · QueryChanges · Create · Update · Destroy · Copy · Parse (타입마다 있는 것만)
        예) FileNode: Get Changes Query QueryChanges Create Update Destroy Copy
Blob    Download(Get) · Upload · Copy · Lookup
그 외   ShareNotification CRUD, Principal Get/Query/Changes/Availability, Quota Get/…,
        PushSubscription CRUD, 객체 메타데이터 읽기/쓰기, Core/echo
단독    Sign in · 별칭 로그인 · Act on behalf of another user · 요청/업로드 한도 우회 ·
        Retrieve arbitrary blobs · Email Send/Receive
```

- 공유 전용 JMAP 권한은 없다. IMAP·WebDAV에는 "access control list 관리" 권한이 따로 있다.
- 이 관찰을 우리 설계에 그대로 옮긴다:
  - **권한 이름 = `jmap<Type><Method>`** (모듈이 메서드를 등록할 때 자동 생성) + 기능 권한.
  - **Account 프로필 = 역할 + Permissions 모드(Inherit / Merge / Replace) + Quotas(종류별 키)**.
  - **사용자 Session 편집도 같은 편집기 모양**(프리셋을 "역할" 자리에, Inherit/Merge/Replace로 가감) —
    다만 결과는 항상 A(account) 안으로 잘린다.
  - Quotas는 capability별 `limits_json` 대신 **모듈이 등록하는 키**(예: `maxFiles`, `maxFolders`)와
    공통 `maxDiskBytes`(§6 storage)로 둔다.
  - Stalwart의 Custom role은 **여러 역할**을 붙일 수 있다. 우리는 첫 버전 Account당 하나(§L1)이고,
    필요해지면 "역할 확장(Extends Roles)"을 먼저 검토한다 — 합집합 충돌 규칙이 이미 정해져 있는 모양이라서.

### 5.2 판정식

```txt
P = 동작 권한 이름 집합 (모듈이 등록, 예: jmapFileNodeGet, jmapFileNodeCreate, jmapFileNodeDestroy,
    fileNodeShare, jmapBlobUpload …). 각 권한은 capability URI 하나에 속한다.

A(account)       = Account가 할 수 있는 동작                       ← Account 프로필
                 = P_등록 ∩ ( 역할.enabled ∪ 덮어쓰기.enabled ) − 역할.disabled − 덮어쓰기.disabled

U(user, account) = 이 User가 이 Account로 할 수 있는 동작          ← 사용자 Session 편집
                 = A(account)
                   ∩ WP(user)            User의 WordPress capability로 열린 동작(User 단위)
                   ∩ G(user, account)    JMAP 접근 부여: 프리셋(read/write/admin) 또는 명시 목록 − disabled

myRights(obj)    = 객체 ACL(소유·shareWith)로 정한 권리 ∩ U(user, account)의 해당 동작
                   (예: mayDelete ⇐ jmapFileNodeDestroy ∈ U,  mayShare ⇐ fileNodeShare ∈ U)

Session          accountCapabilities[C] 나옴 ⇔ U 에 C 소속 권한이 하나라도 있음 (+ provider grant)
                 isReadOnly ⇔ U 에 쓰기 계열 권한이 하나도 없음
메서드 실행      FileNode/set 의 create·update·destroy 를 각각 jmapFileNodeCreate/Update/Destroy 로 검사
한도             모듈이 등록한 quota 키(§5.1a): 역할 값 → Account 값(키 단위 대체) → (User 몫은 좁히기만)
불변식           U ⊆ A ⊆ P_등록,  myRights 의 각 true 는 U 의 해당 권한을 함의
C2S              outbox·발행 권한은 이 계산에 들어오지 않는다(§4)
```

- **`read`/`write`/`admin`은 프리셋일 뿐이다.** 실제 저장·판정 단위는 권한 이름 목록이다.
  `read` = 각 capability의 `…Get`·`…Query`·`…Changes`, `write` = read + Create·Update·Destroy·업로드,
  `admin` = write + 관리성 메서드(위임 권한은 아님, §5.2a). 공유(`…Share`)는 프리셋에 넣지 않고 따로 켠다.
- **Account에 `myRights` JSON을 저장하지 않는다.** Account에 두는 것은 객체 `myRights`를 계산할 때 쓸
  동작 상한이다. Session에 FileNode capability가 보인다고 삭제·공유가 허용된 것이 아니다.
- 권한 이름은 **모듈이 등록**한다(capability 등록과 같은 시점, freeze 전). 메서드 → 필요한 권한 매핑도
  같이 등록해 엔진이 호출마다 검사한다. 등록 안 된 메서드는 실행 거부.

### 5.2a 위임 관리와 객체 공유 — 다른 권한 (2026-12-12 결정)

```txt
Account 접근 위임   다른 WordPress User에게 G(user, account)를 부여·회수
                    → 첫 버전은 사이트 관리자(manage_options)만. JMAP 권한이 아니다.
                    → `admin` 프리셋은 위임 권한을 만들지 않는다. 프리셋은 그 Account 데이터에 대한
                      동작 묶음일 뿐(read/write + 관리성 메서드). 이름도 혼동되면 `manage`로 바꾼다.
객체 공유           폴더·파일 하나의 shareWith 변경(RFC 9670)
                    → <type>Share ∈ A(account)  ∧  <type>Share ∈ U(user, account)  ∧  객체 ACL mayShare
                    → 셋 중 하나라도 아니면 거부. 파일 하나 공유 ≠ Account 전체 접근 부여.
```

- 공유로 받은 쪽에는 그 객체 범위만 생긴다. 공유를 받았다고 G(user, account)가 생기지 않는다.

**공유받은 객체만 있는 User의 Session 노출 — 별도 경로 S (RFC 9670 방식)**

RFC 9670은 공유받은 데이터를 소유자 Account로 접근하게 하므로, Account 전체 접근권(G) 없이도
그 Account가 Session에 나와야 한다. 이를 G와 다른 경로로 정의한다.

```txt
Session 에 Account 가 나옴 ⇔ G(user, account) 있음  ∨  S(user, account) ≠ ∅
S(user, account) = 이 User에게 공유된 객체들의 권리(shareWith 항목) 합  — 객체 범위

U_S(user, account) = A(account) ∩ WP(user) ∩ (S 의 권리를 권한 이름으로 바꾼 것)
  accountCapabilities  공유된 객체 타입의 capability 만 (예: FileNode 만 공유됐으면 filenode 만)
  isPersonal           false
  isReadOnly           공유 권리에 쓰기 계열이 없으면 true
  메서드 결과          공유된 객체(와 그 하위)만. /query·/changes 도 그 범위로 잘림
  업로드               공유 권리에 쓰기가 있을 때만, 한도는 소유 Account 의 quota 를 씀
G 와 S 가 둘 다 있으면  U = U_G ∪ U_S 가 아니라, G 범위는 G 대로·S 범위는 객체 단위로 각각 판정
```

- **첫 구현 범위:** 이 문서의 첫 구현(역할·Permissions·G·Session 편집)에는 객체 공유가 없다.
  S 경로는 FileNode + RFC 9670 슬라이스에서 함께 구현한다. 그 전까지 Session의 Account는 G로만 나온다.
- 관리자의 "사용자 JMAP Session" 화면은 S로 나온 Account를 **읽기 전용**으로 보여 준다(출처: 공유).
  관리자가 거기서 S를 편집하지 않는다 — 공유는 객체 소유자의 행위다.
- Account owner(personal)도 다른 User에게 Account 접근권을 주지 못한다 — 관리자에게 요청한다.
  나중에 owner 위임을 열면 Stalwart 규칙("주는 사람은 자기 실효 권한 안에서만")을 함께 넣는다.

### 5.2b Replace는 자기 층 안에서만 대체한다

Stalwart에서 가져오는 것은 **편집 방식**(역할 + Inherit/Merge/Replace + 명시 허용·거부)이고,
**경계는 우리 모델**이다. 어느 층의 Replace도 위 층을 넘지 못한다.

```txt
Account 덮어쓰기 Replace   역할 세트를 대체할 뿐, P_등록 밖 권한은 생기지 않음
User 부여 Replace          프리셋을 대체할 뿐, 결과는 여전히 A(account) ∩ WP(user) 로 잘림
                           → A 에 없는 권한, WP capability 가 없는 권한은 Replace 목록에 있어도 무효
어느 층의 deny             아래 층의 Replace·allow 로 되살릴 수 없음
```

편집 화면은 Replace 목록 중 위 층에서 막혀 무효인 항목을 "적용 안 됨(사유: Account 상한/WordPress 권한)"으로 표시한다.

### 5.3 저장

**Roles와 Permissions는 별도 입력이다.** Account 프로필에서는 Account 역할과
개별 권한을, User Session 편집에서는 각 Account 연결의 JMAP 역할(프리셋)과
개별 권한을 함께 지정한다. 여기서 User의 JMAP 역할은 WP role이나 C2S 운영 역할이 아니다.

두 편집 화면 모두 개별 권한 적용 모드를 제공한다.

- `inherit`: 선택한 역할의 권한만 사용한다.
- `merge`: 역할의 허용에 명시적 허용을 더하고, 명시적 거부와 역할의 거부를 뺀다.
- `replace`: 역할의 허용·거부를 무시하고 명시적 허용에서 명시적 거부를 뺀다.

같은 범위에서는 거부가 허용보다 우선한다. User 연결의 `merge`와 `replace`는
연결 역할에 대한 변경일 뿐, Account의 동작 상한이나 WP capability, 객체 ACL을
우회할 수 없다. 역할·모드·명시적 허용/거부는 저장하고 실효 권한은 계산한다.

```txt
ax_jmap_account_roles(slug, label, updated_by, updated_at)
ax_jmap_account_role_permissions(role_slug, permission, effect enum('allow','deny'))
ax_jmap_accounts.role_slug, permissions_mode                  Account 하나에 역할 하나(첫 버전)

ax_jmap_accounts.permissions_mode enum('inherit','merge','replace')
ax_jmap_account_permissions(account_id, permission, effect)  Merge/Replace 목록
ax_jmap_role_quotas(role_slug, quota_key, value) · ax_jmap_account_quotas(account_id, quota_key, value)
ax_jmap_account_capabilities(…)                              기존 테이블 — 이관 원본일 뿐(새 판정에 안 씀)
                                                             enabled=1 → 그 capability 권한 allow,
                                                             limits_json 의 각 키 → 같은 이름 quota 키(등록된 키만)
                                                             이관 확인 후 제거
ax_jmap_account_access(account_id, user_id, relation, preset, permissions_mode, granted_by, …)  §4
ax_jmap_access_permissions(account_id, user_id, permission, effect)                  프리셋에 대한 User별 가감
```

- 기존 `enabled=1` 행(todo-poc)은 이관 시 그 capability 소속 권한 전부 allow로 옮긴다 → 동작 변화 0.
- 역할 편집 = 그 역할 Account 전부에 즉시 반영. 종류별 기본 역할 변경 = 새 Account에만(§12).
  화면이 두 작업의 영향 범위를 다르게 표시한다.

### L0 서버

변경 없음. Session 최상위 `capabilities`는 계속 "이 서버가 지원하는 것"이다(§11-5 정리).

### L1 Account 역할 — 권한 세트 (Account당 하나)

- 예: `personal-standard`(Mail·Contacts·Files 읽기·쓰기, Files 공유, 1 GiB), `group-basic`(Files 읽기·쓰기,
  공유 끔, 10 GiB). 이름과 구성은 관리자가 정한다. 플러그인은 빈 역할만 제안하고 권한을 미리 넣지 않는다.
- 여러 역할 합치기는 첫 버전에 없다 — 한 역할의 allow와 다른 역할의 deny, 서로 다른 한도 중 무엇이
  이기는지를 먼저 정해야 하기 때문이다. 예외는 Account 덮어쓰기로 처리한다.
- **Account 종류별 기본 역할**: 새 Account가 프로비저닝될 때 종류에 따라 붙일 역할(사이트 설정).
  설정이 없으면 역할 없음 = 권한 없음. 기본값을 바꿔도 **기존 Account의 배정은 그대로**.

```txt
personal  personal_owner_user_id가 있는 Person — 사용자 개인 Account
shared    그 밖의 로컬 managed Actor(Group/Organization/Service, 공동 운영 Person)
system    axismundi_actors_is_system_actor() 가 참인 사이트 Actor
```

### L2 Account 덮어쓰기

역할에 권한을 더하거나(allow) 빼고(deny), quota 키 값을 키 단위로 바꾼다(WP의 per-user `add_cap` 자리).
deny는 역할 allow보다 우선. "역할대로 되돌리기" = 덮어쓰기 행 삭제, Account `revision` 증가(CAS).

### L3 WP 역할 게이트 (신규)

capability마다 WordPress capability 하나를 대응시킨다. 등록 시 모듈이 선언한다.

```txt
register_account_provider( C, server_props, provider, purpose,
                           wp_capability: 'axismundi_jmap_use_files',
                           default_roles: ['administrator','editor','author','contributor','subscriber'] )

기본 진입 게이트   axismundi_jmap_access   (http.php 의 'read' 를 대체)
```

- WordPress 표준 방식(`add_cap`, `user_can`)이라 역할 편집 플러그인·멀티사이트 정책과 맞물린다.
- 모듈 활성화/업그레이드 때 `default_roles`에 한 번 부여한다. 이후 관리자가 뺀 것은 다시 넣지 않는다
  (부여 기록 옵션을 두고 "처음 한 번"만).
- 판정 대상은 **요청한 User**의 역할이다. 공유 Account에서 owner의 역할을 빌리지 않는다.
- 역할 게이트는 **노출 여부**만 정한다. 읽기/쓰기 구분은 L4(JMAP 접근 rights)에 둔다 — 같은 정보를
  두 곳에 두면 서로 어긋난다. 역할로 쓰기까지 막아야 할 사례가 나오면 그때 `_write` cap을 추가한다.
- 업그레이드 시 `read`를 가진 모든 역할에 `axismundi_jmap_access`를 부여 → 동작 변화 0.

### L4 JMAP 접근 부여 G(user, account) (신규, §4)

Actors 운영 역할 대신 JMAP 소유 접근 표를 본다. 프리셋 + User별 가감. 개인 Account는 시드 행(§4).

### L5 provider (기존)

provider는 U와 한도를 받아 capability 속성(Session에 보일 한도 등)을 만든다. U를 넓히지 못한다.
RFC 9670 공유로 받은 Account도 같은 식으로 판정한다(공유로 생긴 G는 객체 범위).

## 6. Core 업로드와 저장 용량

Core 업로드(`uploadUrl`)는 Account 허가 대상이 아니지만, 저장 바이트에 한도를 걸 자리는 필요하다.
FileNode의 저장 용량도 결국 같은 blob 바이트를 센다.

**JMAP 코어가 등록하는 quota 키**로 둔다. Core 업로드·다운로드는 권한 이름(`jmapBlobUpload`·
`jmapBlobDownload`)으로 열고 닫고, 용량은 quota 키로 센다. 어느 쪽도 capability URI로 광고하지 않는다.

```txt
quota 키  maxDiskBytes, maxPendingUploads   (JMAP 코어가 등록, 다른 키처럼 역할·Account 값)
  기준 사용량 = 그 Account 의 업로드 행 + 참조(refs) 가 가리키는 blob 크기 합
  집행       = blob-store 업로드 경로, 업로드 잠금 안에서 quota 검사(check_account_limit()를 quota 키 기반으로 바꿈)
  게이트     = 권한 jmapBlobUpload ∈ U(user, account)  (Stalwart unlimitedUploads 같은 한도 우회 권한은 두지 않음)
               (현행은 Actor 운영 역할 owner/editor — §4 분리 때 바뀜)
```

`maxDiskBytes` 값이 없으면? 지금 업로드는 한도 없이 열려 있다. "값 없음 = 업로드 거부"로 바꾸면 스테이징에서
검증한 동작이 바뀐다. §11-4.

## 7. 변경이 클라이언트에 닿는 경로

- Session `state`는 실효 Session 내용의 해시라 `accountCapabilities`·`isReadOnly`가 바뀌면 바뀐다.
  클라이언트는 응답의 `sessionState`가 달라진 것을 보고 Session을 다시 받는다(RFC 8620 §3.4).
- 정책·기본값·역할 변경은 즉시 다음 메서드 판정에 반영된다(재판정). 캐시 없음.
- Push(`StateChange`)로 Session 변경을 알리는 것은 Push 전송을 만들 때.

### 7.1 클라이언트 Capabilities 표가 읽는 것 (2026-12-12 소유자 요구)

클라이언트 설정 → Connections → JMAP → Capabilities 표(`gui/src/app/settings/jmap-session-view.ts`)는
Session 하나만 읽어 다음 열을 만든다. WordPress JMAP 서버가 이 표를 Stalwart와 같은 밀도로
채울 수 있어야 한다.

| 열 | Session 출처 | 이 설계에서 채우는 층 |
|---|---|---|
| Server | `capabilities`에 URI가 있음 | L0 — 등록된 것 전부(사용자와 무관) |
| 선택한 Account | 그 Account의 `accountCapabilities` | L1/L2 정책 ∧ L3 역할 ∧ L4 JMAP 접근 ∧ L5 provider |
| Accounts | 그 URI를 가진 Account 수 | G로 나온 Account(개인·위임) + S로 나온 Account(객체 공유, §5.2a — FileNode 슬라이스부터) |
| Default account | `primaryAccounts[URI]` | JMAP 소유 User×capability 기본 Account(§4), 그 기능을 쓸 수 있는 것만 |
| App | 클라이언트 구현 여부 | 서버와 무관 |
| 행 펼침 | 서버·Account 쪽 capability 속성 | 등록 시 server 속성, provider grant 속성(한도 반영) |

따라서:

- **Server Yes · Account No**가 "서버는 지원하지만 이 Account엔 허가 안 됨"을 뜻해야 한다. 그래서
  Session 최상위 `capabilities`를 사용자별로 줄이지 않는다(§11-5 정리).
- **Account마다 다른 집합**이 나와야 한다 — 개인 Account와 Group Account의 역할(§5 L1, 종류별 기본 역할)이
  다르고, 개별 덮어쓰기가 있으면 그 Account만 다르다. "Compare accounts"가 이 차이를 보여 준다.
- **불변식:** `accountCapabilities`의 키 ⊆ `capabilities`의 키(RFC 8620 §2 "supported by the server").
  지금 구조상 성립(둘 다 레지스트리에서 나옴)하지만 감사로 고정한다. Stalwart 화면에는 Server No인데
  Account Yes인 행(Mailbox sharing)이 보인다 — 우리는 그렇게 내지 않는다.
- Stalwart fixture(`gui/src/app/settings/fixtures/jmap-session-alice.json`)에서도 alice가 공유받은 admin Account `b`는
  admin 자신의 Session보다 기능이 적다(submission·sieve·quota·vacationresponse·emailpush 없음) — U ⊆ A가 실제로 보이는 예.
- **Accounts 수가 1보다 커지려면** §4의 JMAP 접근(위임)과 RFC 9670 공유가 있어야 한다. 개인 Account
  하나만 있는 지금은 모든 행이 1이다.
- 관리 화면(§9)의 Account별 편집도 같은 행 구성(capability 묶음별)을 쓴다. 다만 열은
  "등록됨 / 역할 세트 / 덮어쓰기 / A(account)"이고, 사용자 의존 층(L3~L5)은 Session 쪽 표에서만 보인다.

## 8. 객체 `myRights` 경계

- 각 기능 모듈이 계산한다: `myRights(obj) = 객체 ACL(소유·shareWith) ∩ U(user, account)`(§5.2).
- 권리 → 권한 매핑은 모듈이 등록한다. 예(FileNode): `mayRead ⇐ jmapFileNodeGet`, `mayWrite ⇐ jmapFileNodeUpdate`,
  `mayDelete ⇐ jmapFileNodeDestroy`, `mayShare ⇐ fileNodeShare`. 권한이 없으면 ACL이 허용해도 false(Stalwart와 같음).
- 공유 ACL 저장·Principal은 RFC 9670 쪽 설계에서 다룬다. todo-poc가 그 선례다.
- FileNode 초안의 `myRights`도 이 규칙 안에서 계산한다.

## 9. 관리 화면 — 네 표면

원칙: **관리자는 Session을 편집하는 화면을 쓰지만, 서버는 Session JSON을 저장하지 않는다.**
저장하는 것은 그 JSON을 만드는 입력(관계·접근·정책·기본 Account)이고, Session은 매번 계산한다.

| 표면 | 대상 | 편집하는 것 |
|---|---|---|
| JMAP 관리 `admin.php?page=axismundi-jmap` | 서버 | Account 역할 목록·세트 편집, 종류별 기본 역할, 기능별 WP cap↔역할, Account 목록. blob 저장 위치는 설정 → 미디어 |
| **Account 프로필** `admin.php?page=axismundi-jmap-account&account=aN` | 한 Account = A(account) | 역할, 덮어쓰기, 한도. 권한마다 **역할 기본값 → 개별 덮어쓰기 → Account 실효값** 세 칸(출처가 보이게). 이 Account에 접근하는 User 목록(relation·프리셋 → 각 User Session 화면 링크), Actor 화면 링크 |
| **사용자 JMAP Session** `admin.php?page=axismundi-jmap-session&user_id=N` (user-edit.php에서 진입) | 한 User | 아래 |
| 내 프로필 `profile.php`의 JMAP 섹션 | 나 | 내 Account·실효 기능 보기, 권한 있는 후보 중 기능별 기본 Account 선택, Session preview |

**사용자 JMAP Session 화면** (Codex 제안 + 소유자 요구 2026-12-12)

```txt
Accounts       이 User에게 나갈 Account 연결: relation(personal / delegate), rights(read / write)
                → 결과가 isPersonal·isReadOnly
Permissions    Account별 권한 표: [A(account) 실효값 — 읽기 전용, Account 프로필 링크] /
               [JMAP 역할 프리셋] / [상속·병합·대체] / [명시적 허용·거부]
                → 결과 U(user, account). A 밖의 권한은 고를 수 없음. "왜 Account는 되는데 이 User는 안 되나"를
                칸으로 답한다(어느 층에서 빠졌는지 표시)
Default        capability별 primaryAccounts — 그 기능을 쓸 수 있는 Account만 후보
Session preview  편집 대상 User 기준으로 계산한 Session JSON(관리자 본인 기준 아님) + Capabilities 표
```

- 편집 권한은 `manage_options`(또는 이후 `axismundi_jmap_manage`). `edit_users`만으로는 JMAP 권한을
  부여할 수 없다 — 다른 사람 프로필을 고칠 수 있다는 것과 그 사람에게 데이터 접근을 주는 것은 다르다.
- 이 화면은 Actor 소유권·managers·C2S 권한을 바꾸지 않는다. 그 편집은 Actors 화면 몫이고,
  두 화면은 서로 링크만 한다.
- Session preview는 `Session::build($target_user_id, …)`로 계산한다. provider·blob 판정이
  `current_user_can()`이나 현재 User에 기대는 곳이 있으면 preview가 관리자 기준으로 새어 나온다 —
  구현 전에 그런 호출부를 전부 `user_can($user_id, …)`로 바꾸고 감사로 고정한다.
- Account가 많아져 화면이 커지면 Account별 상세로 나누고, user-edit.php는 진입점으로 남긴다.

## 10. 사용자 생성과의 연결

사용자 생성 → (Actors) 핸들 없는 개인 Person Actor → (JMAP) Account 행 + personal 연결 → **personal 기본 역할 적용**.
"사용자를 만들면 기본 기능이 있는 Account가 생긴다"는 이 세 단계의 합이다. Actors 쪽
`user_register` 연결과 소급 여부는 별도 결정(§11-6).

핸들도 표시 이름도 없는 Actor의 Account `name`은 빈 문자열이 된다. 대체값으로 Actor `id` IRI를 쓰는
안을 제안한다(핸들이 생기면 acct 주소로 바뀜).

## 11. 소유자 결정 필요

1. **Account 종류 집합**(기본 역할을 고르는 기준) — personal/shared/system 셋으로 충분한가. Group과 Organization을 나눌 필요?
   (Account당 역할 하나로 정리, 2026-12-12.)
2. ~~한도 덮어쓰기 방식~~ — **quota 키 단위 대체로 정리**(§5.1a·§5.3). 키마다 역할 값 → Account 값.
3. **역할 게이트 세분도** — capability당 노출 cap 하나(제안) vs 읽기·쓰기 cap 둘.
4. **quota 값 없는 Account의 업로드** — 현행처럼 무제한 vs `maxDiskBytes` 필수(없으면 거부).
5. ~~Session 최상위 `capabilities`~~ — **현행 유지로 정리**(§7.1): 등록된 것 전부. 클라이언트 Capabilities 표의 Server 열이 이것이다.
6. **사용자 생성 시 Actor** — 대상 역할, 기존 사용자 소급 여부, 이름 대체값.
   (개인 Account의 JMAP `personal` 행 시드는 §4에서 정함.)
7. **관리 API 전송** — WordPress REST vs JMAP 벤더 capability(Stalwart 방식). §13.
8. ~~JMAP 접근 rights~~ — **정리(2026-12-12)**: 권한 목록 + 프리셋(§5.2). 위임 관리는 첫 버전 **사이트 관리자만**,
   공유는 **Account 상한 ∧ User 권한 ∧ 객체 ACL 셋 다 통과**(§5.2a).
9. ~~분리 시 이관~~ — **자동 복사 안 함으로 정리**(§4). 배포 전 사라지는 managed 접근 목록 보고.

## 12. 감사 계획

- **Replace가 위 층을 넘지 않는가**: User 부여 Replace 목록에 A(account)에 없는 권한·WP cap 없는 권한을 넣어도
  Session·메서드 실행·`myRights` 어디에도 나타나지 않는지. Account Replace가 등록 안 된 권한 이름을 받으면 거부되는지.
- **공유 노출 경로(S, FileNode 슬라이스)**: 객체 하나만 공유받은 User의 Session에 그 Account가 `isPersonal:false`·
  공유 타입 capability만으로 나오고, `/query`·`/changes`가 공유 객체 밖을 내지 않으며, G가 생기지 않는지.
  **업로드 연결 규칙**: 공유 폴더 쓰기 권리가 소유 Account의 범용 업로드 권한이 되지 않는지 —
  S로 올린 blob은 그 공유 폴더에 붙이는 용도로만 쓰이고(붙이지 않은 업로드는 만료·한도 별도),
  quota를 공유 범위 밖 용도로 소진할 수 없으며, 업로드한 blob을 공유 범위 밖 경로(다른 객체·downloadUrl)로
  읽을 수 없는지.
- **위임 ≠ 공유**: `admin`(또는 `manage`) 프리셋 User가 다른 User에게 Account 접근을 줄 수 없는지(관리자만).
  공유는 Account 상한·User 권한·객체 ACL 중 하나만 빠져도 거부되는지, 공유 받은 User에게 G가 생기지 않는지.
- 판정식 진리표: 역할 allow/deny × 덮어쓰기 allow/deny/없음 × WP cap 유/무 × G 프리셋·가감 조합,
  deny가 어느 층에서든 이기는지.
- 메서드 → 권한 매핑: `/set`의 create·update·destroy가 각각 다른 권한으로 막히는지(한 요청 안 섞인 경우 포함).
- `myRights`의 true가 항상 U의 해당 권한을 함의하는지(객체 ACL이 owner여도).
- 마이그레이션 동작 변화 0: 기존 허가 행·`read` 역할 상태에서 업그레이드 전후 Session 바이트 동일.
- 종류별 기본 역할 변경 → 새로 프로비저닝되는 Account에만 적용(기존 Account의 역할은 그대로).
- 역할 회수 → 다음 메서드에서 즉시 거부, Session `state` 변경.
- **첫 감사의 핵심 — 권한이 교차하지 않는가.** 세 User를 따로 둔다:
  C2S 발행만(managers editor, JMAP 접근 없음) / JMAP 쓰기만 / JMAP 읽기만.
  Session 표시뿐 아니라 **실제 호출**로 대조한다: outbox POST, JMAP `/set`, uploadUrl 업로드, downloadUrl.
  기대: 발행만 → outbox 201·Session에 그 Account 없음·JMAP 호출 accountNotFound·업로드 403.
  JMAP 쓰기만 → outbox 403·JMAP 쓰기·업로드 성공. JMAP 읽기만 → outbox 403·`/get` 성공·`/set` 거부·업로드 403.
- Session preview가 편집 대상 User 기준인지(관리자 기준으로 새지 않는지).
- managers 변경이 JMAP 접근을, JMAP 접근 변경이 `can_act_as()`를 바꾸지 않는지.
- owner 자기 부여 거부, 관리자 허가 후에도 관리자에게 Account 접근 안 생김.
- 포함 관계: 모든 fixture에서 U(user, account) ⊆ A(account) ⊆ L0, 한도도 단조 감소. 역할 세트 변경 → 그 역할 Account 전부·그 User들 Session이 바뀌고, 개별 덮어쓴 항목은 그대로.
- Session 불변식: 모든 Account의 `accountCapabilities` 키 ⊆ `capabilities` 키, `primaryAccounts` 값은 그 URI를 가진 Account.
- 클라이언트 표 재현: 개인·위임(G) Account fixture에서(공유 S Account는 FileNode 슬라이스 감사에서) Server/Account/Accounts/Default 열이 기대값과 같은지(Session JSON으로 단언).
- provider가 한도를 넓히려 하면 실패.
- `maxDiskBytes` quota: 업로드 잠금 안에서 경계값 정확히(한도 = 사용량 + 증가분은 허용, +1은 거부).
- known-positive: 판정을 일부러 우회한 변형(mutant)이 해당 단언에서 잡히는지.

## 13. 관리 API — REST인가 JMAP인가

wp-admin 화면(§9)은 서버 렌더 폼이라 API가 필요 없다. API가 필요한 것은 클라이언트의
WordPress 라우트(서버 설정·운영 화면)다.

**Stalwart 방식.** 관리 대상을 JMAP 객체로 만들고 벤더 capability `urn:stalwart:jmap`으로
`/jmap/`에서 읽고 쓴다(`x:Account`·`x:Domain`·`x:Role` …, 권한은 `sys<Object><Operation>`).
토큰 발급 전 로그인·권한 조회·폼 스키마처럼 JMAP 모델에 안 맞는 것만 `/api/`에 남겼다.
Stalwart에는 JMAP 말고 관리 표면이 없어서 자연스러운 선택이다.

| | WordPress REST | JMAP 벤더 capability |
|---|---|---|
| 관리 대상 소유자 | 사용자·역할=WP, Actor=Actors(이미 REST CMS 있음), 정책=JMAP | 정책만 JMAP 객체가 되고, 역할·Actor는 여전히 REST |
| 기존 결정과의 정합 | AP 결정과 같음: 프로토콜 경로는 스펙 동작만, CMS·운영은 WordPress 라우트 | 프로토콜 엔드포인트에 비표준 관리 객체가 섞임(NON-STANDARD 표기 필요) |
| state·CAS | Account `revision`으로 CAS(이미 있음), 변경 목록은 직접 | `/changes`·`ifInState` 무료 |
| 운반 Account | 필요 없음 | 서버 단위 객체를 실을 Account가 필요(system Actor Account?) — "관리자 허가는 Actor 운영 권한이 아님"과 긴장 |
| 소비자 | 클라이언트 WordPress 라우트, 스크립트, wp-admin JS | 우리 클라이언트뿐(다른 JMAP 클라이언트는 모름) |

**제안: WordPress REST.** 같은 네임스페이스 아래 관리 경로를 둔다.

```txt
GET/POST/PATCH /wp-json/axismundi/jmap/v1/admin/account-roles      (역할·세트, 종류별 기본 역할)
GET        /wp-json/axismundi/jmap/v1/admin/accounts            (WP 목록 관례: page·per_page·search, X-WP-Total)
GET/PATCH  /wp-json/axismundi/jmap/v1/admin/accounts/{accountId}  (Account 프로필: 역할·덮어쓰기, revision 으로 CAS)
GET        /wp-json/axismundi/jmap/v1/admin/roles               (capability별 WP cap·역할, 부여/회수는 PATCH)
GET/PATCH  /wp-json/axismundi/jmap/v1/admin/users/{userId}       (Account 연결·User별 좁힘·기본 Account)
GET        /wp-json/axismundi/jmap/v1/admin/users/{userId}/session  (그 User 기준 Session preview, 읽기 전용)
```

- 모두 `manage_options`. 앱 비밀번호·쿠키+nonce 인증은 기존 JMAP HTTP와 같다.
- JMAP 엔드포인트(`apiUrl`·Session·upload·download)는 표준과 등록된 데이터 capability만 낸다.
- 공유(RFC 9670 Principal·ShareNotification)는 **표준이므로 JMAP**으로 간다 — 관리 API가 아니다.
- 나중에 JMAP 관리 객체가 필요해지면(예: 외부 JMAP 관리 도구 호환) 같은 저장소 위에 어댑터로 얹는다.
