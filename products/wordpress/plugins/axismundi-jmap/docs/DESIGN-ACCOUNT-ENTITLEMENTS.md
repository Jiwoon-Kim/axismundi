# 설계 — JMAP Account 역할·사용자 Session·권한 계통 분리 (2026-12-12)

상태: **설계 초안, 미구현.** 결정이 필요한 항목은 §11에 모았다.

FileNode(`axismundi-jmap-filenode`)·RFC 9404 모듈보다 먼저 이 층을 정한다. FileNode는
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
| 사용자–Account 관계 | Actors 운영 역할(`owner`/`manager`/`editor`, `ax_actor_managers`)을 **C2S 발행과 함께 씀**. 역할이 하나라도 있으면 Session에 Account가 나오고, owner/editor면 쓰기 | `workspaces.php`·`session.php` `project_account()` |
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
  capability를 만들지 않는다(IMPLEMENTATION-SESSION). 아래의 Account 역할·WP 역할 대응표도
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
  ax_actor_managers(identity, principal, role)
     ├─ axismundi_actors_can_act_as()            → C2S outbox, 발행, Like/Follow …   (Activities)
     └─ axismundi_actors_resolve_workspace()      → JMAP Account 노출                 (JMAP)
        axismundi_actors_account_role() owner/editor → JMAP 쓰기, blob 업로드
```

Group의 `editor`로 지정하면 그 Group으로 글을 올릴 수 있고, 동시에 그 Group Account의
파일·연락처를 JMAP으로 고칠 수 있게 된다. 반대로 파일만 맡기려 해도 발행 권한까지 줘야 한다.

**분리 후**

```txt
Actors     정체성·생명주기·작성자(actor_author = wp_users.ID, 바꿀 수 있음)
           ax_actor_managers = "이 Actor로 행동(발행)할 수 있는 사람"  → C2S 전용
JMAP       isPersonal = (이 Account의 Actor의 actor_author == 이 User)   → 파생, 저장 안 함
           ax_jmap_account_access(account_id, user_id, rights, granted_by, …)
             = 위임(delegate)만 저장. 작성자 아닌 User에게 준 Account 접근
           ax_jmap_access_permissions(account_id, user_id, permission, effect)
             = 프리셋에 대한 이 User만의 권한 가감(§5.3)
           = "이 Account의 데이터를 JMAP으로 다룰 수 있는 사람"        → JMAP 전용
```

- **프로토콜은 독립이되 값은 일부 상속한다(소유자 2026-12-13).** REST·AP·JMAP은 서로의 판정에 기대지 않지만,
  정체성 값은 원천에서 받아 온다: JMAP Session `username`은 wp_users에서, Account `name`은 Actor(WebFinger)에서,
  **`isPersonal`은 Actor의 작성자 관계에서** 파생한다. 권한(무엇을 할 수 있나)은 각 프로토콜이 따로 정하고,
  관계(누구의 것인가)는 원천 하나를 따른다.
- **`isPersonal` = 작성자 관계, AS2 type과 무관.** RFC 8620의 `isPersonal`은 "인증한 사용자 자신의 Account"다.
  Person이든 Group·Organization이든 그 Actor의 `actor_author`가 이 User면 `true`. 이전 안(개인 Person Actor에만
  `relation=personal` 행을 시드해 JMAP이 따로 들고 있기)은 버린다 — 작성자는 바뀔 수 있으므로 복사본은 어긋난다.
- **`actor_author`는 `post_author`와 같은 성격이다.** 만든 사람(불변)이 아니라 지금의 작성자이고, 권한 있는
  관리자가 바꿀 수 있다. 바꾸면 새 작성자의 Session에서 그 Account가 `isPersonal:true`가 되고, 이전 작성자에게서는
  빠진다(위임 행이 따로 있으면 `isPersonal:false`로 남는다). 기본 Account는 각 User의 기존 값이 유효하면 유지(§4 규칙).
  이름을 `user_id`로 하지 않는 이유: actors 테이블에 이미 User를 가리키는 칼럼이 셋(`local_user_id`·
  `transport_user_id`·`personal_owner_user_id`)이라 관계가 안 읽힌다.
- **네 가지는 서로 다른 축이다(소유자 2026-12-13).** 하나로 다른 것을 추론하지 않는다.

  | 축 | 무엇 | 어디 | 파생 |
  |---|---|---|---|
  | 작성자 | 이 Actor가 지금 누구에게 귀속되나 (wp_users.ID, 바꿀 수 있음) | Actors `actor_author` | JMAP `isPersonal` |
  | principal | 이 Actor의 outbox로 행동할 수 있는 사람 = **ActivityPub 세션에 이 Actor가 나오는가** | 작성자 + AP 세션 위임 | C2S 발행 권한 |
  | 모더레이터 | 커뮤니티의 AP `moderators` 컬렉션 멤버(Lemmy식 `attributedTo`), 컬렉션 role `actor_moderators` | Actors moderators | 연합 표면 |
  | 페르소나 | 같은 `Group`이 Lemmy 커뮤니티처럼 행동하나 PeerTube 채널처럼 행동하나 | Actor 동작 프로필 | 연합 동작 |

  작성자를 A→B로 바꿔도 C2S 운영 권한·모더레이터·페르소나·기존 JMAP 위임은 자동으로 바뀌지 않는다. 이것이 감사의
  핵심 문장이다.
- **principal을 새로 잡는다(소유자 2026-12-13).** principal은 "ActivityPub 세션이 이 Actor의 outbox로 행동할 수 있다"는
  뜻이다. JMAP과 같은 모양이 된다: JMAP Session의 Account = 작성자 Account(`isPersonal`) + 위임 행, AP 세션의 Actor =
  작성자 Actor + AP 위임 행. 두 위임은 다른 테이블이고 서로를 함의하지 않는다. 작성자라는 사실 자체가 C2S 권한은
  아니다 — 작성자 Actor가 세션에 나오는 것은 AP 쪽 기본 규칙이다. 세션은 판정 결과를 보여 줄 뿐이고, outbox는
  요청마다 다시 검사한다.
- **다음에 정할 것(미결).** AP에서 행동 주체가 될 수 있는 Principal의 범위(WP 사용자만인가, 앱 비밀번호·OAuth
  클라이언트 단위로 좁히는가)와, Principal에게 Actor별 행동 권한을 부여·회수하는 표면. 이것이 정해져야 managers 없이
  지금 동작을 보존할 수 있다.
- **`ax_actor_managers`는 폐기 대상이다.** 위 모델로 C2S 권한을 이관한 뒤 걷어 낸다. 그 행을 `actor_moderators`
  멤버십으로 옮기지 않는다. owner/editor role 하나로 C2S 발행과 JMAP Account 노출(`can_access_workspace()`)을
  동시에 정하던 것이 이 문서가 풀려는 결합 그 자체다(`axismundi_actors_can_act_as()`가 지금 `can_access_workspace()`를
  부른다). 작성자는 `actor_author`로, 행동 권한은 AP 세션 위임으로, Account 접근은 JMAP 위임으로 나눈 뒤 걷어 낸다
  (7개 파일 23줄, 함수 삭제 체크리스트대로).
- **모더레이터는 행동 권한이 아니다.** 커뮤니티 모더레이터는 자기 Person으로 행동하고, 컬렉션은 그 사실을 연합에 알리는
  role이다. 모더레이터라서 Group의 outbox로 발행할 수 있게 되지 않는다(반대도 마찬가지). 멤버는 WP 사용자가 아니라
  Actor이고, 작성자를 바꿔도 멤버십은 바뀌지 않는다.
- **`personal_owner_user_id`는 폐기 대상이다.** `actor_author`로 값을 이관한 뒤 걷어 낸다. 단 이 칼럼은 지금 "사용자
  소유 Actor인가 관리형 Actor인가" 분류에도 쓰인다(`axismundi-actors/includes/repository.php` `get_personal_owner_user_id()`
  호출부, 2899행 Person 조건 등). 이관할 때 그 분류를 `actor_author IS NULL`로 기계 치환하지 않는다 — 작성자가 있는
  Group도 여러 운영자가 다루는 관리형일 수 있다. 분류가 실제로 필요한 곳마다 위 네 축 중 무엇을 묻는지 정해서 바꾼다.
  호출부 전수 grep과 감사는 함수 삭제 체크리스트대로.
- **moderators 컬렉션 정리(별도 작업).** Person에도 `moderators` 슬롯이 발급돼 있다. 해결은 컬렉션 role 부착 시스템과
  잘못 발급된 슬롯을 완전히 잊는 정리로 한다 — `axismundi-activities/docs/DESIGN-COLLECTION-MODELS.md` §4a.
  `actor_author` 이관과 분리한 작업.
- **AS2 type은 생성 시 역할 제안에만 쓴다.** Account를 만들 때 type별 기본 JMAP 역할을 제안할 수 있지만(Group →
  그룹용 역할), 저장되는 것은 JMAP 역할이고 이후 type을 따라 바뀌지 않는다. Stalwart가 개인·그룹 계정에 같은
  Role 체계를 쓰고 그룹엔 소속원을 따로 붙이는 방식이 참고다.
- **JMAP 접근 권한**은 JMAP이 소유하고, `account_actors()`·`resolve_account_actor()`·blob 업로드가
  Actors 운영 역할 대신 이것을 본다. `read`/`write`/`admin`은 권한 목록의 프리셋이다(§5.2).
- **C2S 쪽**은 바꾸지 않는다. JMAP 접근을 받았다고 `can_act_as()`가 참이 되지 않는다.
- **Actors의 `resolve_workspace()`**는 "식별·상태 검사"로만 남기고, 관계 판정은 각 계통이 한다.
  이 API를 다른 플러그인이 접근 판정으로 쓰고 있으면 먼저 호출부를 감사한다.
  주의: 지금 `can_act_as()`는 `can_access_workspace()`(= managers 역할 존재)에 기대고 있으므로,
  분리할 때 managers 판정을 `can_act_as()` 안으로 옮겨 C2S 동작이 그대로인지 확인해야 한다.
- **작성자가 없는 Actor**(`actor_author` NULL — 시스템·이관 Actor 등)에는 자동 JMAP 접근이 없다. 작성자가 있으면
  type과 상관없이 작성자에게 `isPersonal`로 나온다(위 항목).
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
  **기본값 규칙(소유자 2026-12-12)**: 저장된 선택이 없을 때 그 capability를 쓸 수 있는 개인(`actor_author` = 이 User)
  Account가 **하나면 그것이 기본값**이다. **둘 이상이면 원래 있던 것**(가장 먼저 생긴 개인 Account —
  보통 사용자 생성 때 시드된 것)이 기본값이고, User Session 프로필의 Default 칸(§9, edit 컨텍스트)에서
  수동으로 바꿀 수 있다. 기본값은 **서비스(capability)별**이고, 이미 있는 기본값이 아직 유효하면 개인 Account가
  늘어도 그대로 둔다(규칙은 저장된 선택이 없을 때만 적용). ActivityPub에서 고른 Actor는 이 기본값에 영향을 주지 않는다. 개인 Account가
  없으면 내지 않는다.
  위임·공유 Account는 저장된 선택으로만 기본값이 된다. 측정(2026-12-12): wp-env admin Session에서 관리 Actor의
  Account(a4)가 `isPersonal:true`로 나온다 — relation 분리 전 현재 구현의 판정이며, 분리 후엔 `delegate`라
  기본값 후보가 아니다.

### 4.1 Principal과 Group Account의 경계 (2026-12-16 결정)

- **Group Account**는 팀 데이터의 소유 단위다. **`group` Account 역할**은 그 Account에 제안하는 기본 권한 상한(A)이다. **JMAP 멤버십**은 사용자에게 명시적으로 부여하는 별도 관계다. `role_slug === 'group'`으로 Account 유형이나 멤버십을 판정하지 않는다.
- AP Actor의 `Group` 타입, `managers`, 팔로우 또는 기존 JMAP 직접 위임(G)에서 멤버십을 자동으로 부여하지 않는다. 나중에 프로토콜 간 연결이 필요하면 자동 상속이 아닌 명시적 매핑을 검토한다.
- **팀이 소유한 폴더**는 Group Account 아래에 있고 그 Account의 quota를 사용한다. **팀이 공유받은 폴더**는 원래 소유 Account 아래에 남고 그 Account의 quota를 사용한다. 그룹 멤버에게 열리는 범위는 객체의 `shareWith` 권한을 넘지 않는다. 참고: [Stalwart Group accounts](https://stalw.art/docs/auth/accounts/group/), [Stalwart Sharing](https://stalw.art/docs/collaboration/sharing/).

Principal과 FileNode 공유 작업은 다음 순서로 진행한다.

1. Principal을 JMAP core로 분리한다. 기존 `P` + UUID ID를 유지하고 Todo와 FileNode가 공통 디렉터리를 사용한다. 그룹 ACL은 집행하지 않는다.
2. FileNode 개인 공유를 구현한다. 공유와 철회, `myRights`, Session 노출, `changes`를 검증한다.
3. JMAP 멤버십 관계를 확정한 뒤 그룹 공유를 구현한다. 그전에는 그룹을 공유 대상으로 제공하지 않는다.

1·2는 완료했다(`b89413c`, `54ee7dd`, `dfbea3d`, `8d84324`).

### 4.2 Principal 디렉터리 공개 범위 (소유자 2026-12-16)

Stalwart의 `allowDirectoryQueries`(기본 꺼짐) 모델을 따른다. 사이트 전체 목록을 보는 것과, 이름을 아는 상대를 찾는 것은 다른 문제로 본다. Google Drive도 이메일을 정확히 알아야 상대를 지정할 수 있고, 받는 사람에게 계정이 있어야 한다. 우리 쪽에서는 Account 이름이 그 역할을 하고, 받는 사람은 이 서버의 Account여야 한다.

| 호출 | 닫힘(기본) | 열림(Settings > General "Sharing directory") |
|---|---|---|
| `Principal/get` `ids: null`, state | 내가 직접 쓰는 Account의 Principal과 공유 관계가 있는 상대 | 전체 |
| `Principal/get`에 id 지정 | 살아 있는 Principal이면 누구나 | 전체 |
| `Principal/query` | 위 범위(부분 문자열 검색) + `name`이 통째로 같은 개인 Principal(대소문자 무시) | 전체(부분 문자열 검색) |

- **공유 관계**는 각 서비스가 `register_service(..., related)`로 알린다. 두 방향을 모두 포함한다. 들어오는 쪽은 나에게 공유한 Account의 주인이고, 나가는 쪽은 내 Account가 공유한 Principal이다.
- **id를 안다고 권한이 생기지 않는다.** `accounts`와 서비스 항목(`capabilities`)에는 호출자가 접근할 수 있는 것만 나온다. `P`+UUID는 추측할 수 없으므로, id를 안다는 것은 이름으로 찾았거나 이미 관계가 있다는 뜻이다. 이 규칙 덕분에 `query`로 찾은 id를 `get`이 서버 상태 없이 읽을 수 있다.
- **`name`**은 Account 이름이다(acct가 있으면 `user@host`, 앞에 `@`를 붙이지 않는다. 없으면 표시 이름). 표시 이름은 유일하지 않으므로, 동명이인은 클라이언트가 구분해서 보여 줘야 한다. 검색 결과를 자동으로 공유 대상으로 확정하지 않는다. GUI에서 고르고, 권한을 정하고, 저장해야 반영된다.
- **`email`**은 항상 null이다. WP 로그인 이메일을 노출하지 않는다. acct가 addr-spec 모양이어도 메일 주소가 아니므로 넣지 않는다.
- **`type`**은 개인 Account 바인딩(`account_is_personal`)이면 `individual`, 그 밖은 `other`다. AP Actor 타입은 보지 않는다(프로토콜 격리). `group`은 JMAP 멤버십이 생긴 뒤에만 쓴다.
- **`Principal/set`**은 생성·수정·삭제를 모두 `forbidden`으로 거절한다. Principal은 Account를 따라 생기고 없어지며, Account에서 나온 이름을 여기서 바꾸면 사칭에 쓰일 수 있다(RFC 9670 §6.1).
- **`principals` capability**는 Account 정책 행 없이(`requires_policy` false) 공유 서비스가 사용 가능한 Account에 붙는다. 공유할 상대를 고르는 것도 그 서비스를 쓰는 일이기 때문이다(§5.2c).
- **`principals:owner`**(RFC 9670 §1.5.2)는 Principal이 있는 Account 중 공유 서비스가 붙은 곳에 표시한다. 내 Account든 공유받은 Account든 같다. `accountIdForPrincipal`은 받는 사람의 Session에서 `principals`가 붙은 Account를 고르고, 자기 개인 Account를 우선한다. 그런 Account가 없으면 owner 항목을 생략한다. 공유받은 Account에는 owner 항목만 남긴다(Session의 `axismundi_jmap_shared_account_keeps`). `principals` 메서드는 직접 접근하는 Account에만 붙는다. 다음은 읽기 전용 공유 GUI("선택한 사용자"만, 소유자 표시)이고, 그다음이 ShareNotification이다. "기존 권한자만"·"누구나" 링크는 링크를 열어 줄 표현 계층(WP 프런트·PWA)이 생긴 뒤로 미룬다.
- **공유 권한과 구독은 별개다.** 첫 공유는 자동 구독으로 시작할 수 있지만, 구독을 꺼도 권한은 남아야 한다. 반대로 공유를 철회하면 구독과 상관없이 접근이 끊긴다(RFC 9670 §1.4).

## 5. 실효 판정식 — 기능이 아니라 동작 권한(Permissions)을 Account에 할당하고 User에게 나눠 준다

소유자 정리(2026-12-12): Account에는 accountCapabilities와 `myRights`가 다룰 **동작**을 할당하고,
그 동작 중 무엇을 어느 User에게 줄지를 정한다. Stalwart의 Permissions를 본 이유가 이것이다.

### 5.0 세 층은 서로를 따라 바뀌지 않는다 (소유자·Codex 2026-12-17)

한 User의 Session에 Account가 여럿 있으므로, 로그인한 User의 WP 역할 하나로 Account마다 다른 답을 낼 수 없다.
그래서 판정에 남는 세 층을 나누고, **하나를 바꿔도 나머지가 몰래 따라 바뀌지 않게** 한다.

| 층 | 붙는 곳 | 답하는 질문 | 바꾸는 사람 |
|---|---|---|---|
| WP 권한(L3) | User | 이 로그인 사용자가 JMAP 기능을 쓸 수 있나, Account를 만들거나 관리할 수 있나 | WordPress 역할·cap |
| Account 역할(L1·L2) | Account | 이 Account에서 허용되는 동작의 상한(`jmapBlobUpload`, `jmapFileNodeCreate` …) | 관리자, Account마다 |
| 저장 한도(§6) | Account | 이 Account가 쓸 수 있는 바이트·개수 | 관리자, Account마다 |
| 위임 G·공유 S(L4, §5.2a) | User×Account, User×객체 | Account 전체에 접근하나, 특정 폴더만 읽나 | Account 쪽 위임·객체 ACL |

- WP 역할이 바뀌어도 Account 역할·quota는 바뀌지 않는다. Account 역할을 바꿔도 quota는 바뀌지 않는다.
- Account 역할은 **생성할 때 명시적으로 저장**하고, 런타임에 작성자의 WP 역할에서 다시 계산하지 않는다(§10.2 정정).
  기존 설치 이관에 WP 역할 대응을 쓰더라도 이관 결과는 Account에 저장된 역할이다.
- 역할이 허용해도 위임·객체 ACL이 막으면 실행할 수 없다. 공유받은 폴더를 읽을 수 있다는 것이 자기 Account에 업로드할
  수 있다는 뜻은 아니다. `Group` 역할을 붙여도 그룹 멤버십은 생기지 않는다(멤버십은 G로 명시 부여, AP Group·managers에서 추론하지 않음).
- Stalwart의 `x:Role`(역할 = 권한 묶음, Account = 역할 지정 + 개별 예외, quota = Account별)을 따른다. 다만 Stalwart는
  로그인 주체 = Account라 Role 안에 인증 권한(`authenticate`, IMAP 로그인 …)이 있다. 우리는 로그인 주체(WP User) ≠
  Account(Actor)이므로 **인증 권한은 가져오지 않고 WP 권한 층이 맡는다**. 관리 API·권한 이름 전체를 복제하지 않는다 —
  실제로 구현한 동작의 이름만 등록한다.

**2026-12-17 실측(wp-env 코드): 이 절 이하 L1~L4와 §6의 집행은 아직 없다.** JMAP 요청 관문은 `current_user_can('read')`와
nonce뿐이고(`http.php`), 쓰기 판정은 `account_access()`의 "작성자면 write"다. `entitlement-store.php`·
`entitlement-migration.php`는 코드만 있고 호출하는 곳이 없으며 테이블도 설치되지 않았다. author 역할 새 사용자의
Account에 정책 행 0개로 filenode·blob·blob2가 열렸다. `account_quota_allows()`·`check_account_limit()`는 호출부가 없다.

### 5.0a JMAP 역할은 JMAP 코어가 소유한다 (소유자 2026-12-18, 12-17 안 번복)

12-17에 "역할은 정체성에 하나, Actors에 저장, AP와 공유, 권한은 프로토콜이 Actors 레지스트리에 등록"으로 적었으나
**번복한다.** JMAP이 Actors에서 정체성 값만 받고 판정하지 않는다는 프로토콜 도메인 격리(2026-12-13)와 어긋난다.

- **JMAP Account 역할은 JMAP 코어가 소유한다.** 역할·역할 권한·Account 덮어쓰기·위임 G·quota 모두 JMAP 코어 DB에 두고,
  Actors·Activities와 **테이블을 공유하지 않는다**. 권한은 `jmap*`만 담는다.
- 권한 등록은 지금 capability 레지스트리와 같은 방식이다: JMAP 코어가 `jmapCore*`·`jmapBlob*`·`jmapPrincipal*`…을,
  FileNode가 `jmapFileNode*`을 JMAP 코어 레지스트리에 런타임 등록한다(`legacy_permission_catalog`의 후속).
- 덮어쓰기 모드는 Account당 하나(`ax_jmap_accounts.permissions_mode`)로 충분하다. 카테고리별 모드(12-17)는 AP 권한과
  한 표에 섞일 때만 필요했다.
- **Stalwart 권한 목록을 그대로 가져오지 않는 이유.** Stalwart 권한에는 로그인, IMAP·POP3·WebDAV, 앱 비밀번호,
  서버 관리(`sys*`)가 데이터 동작과 섞여 있다. 그쪽은 한 계정이 로그인 주체이면서 데이터 소유자라서다. 우리는 로그인·관문은
  WP User(L3), 데이터 소유는 JMAP Account라서 Account 역할에는 `jmap*` 데이터 동작만 둔다. 역할을 편집할 수 있는
  관리자라고 그 Account의 데이터를 읽을 수 있는 것도 아니다(위임 G가 따로).
- **관리 API는 Stalwart `x:Role`·`x:Account`에 개념을 맞춘 WordPress REST 리소스**다(§13, 소유자 2026-12-18):
  `/axismundi/jmap/v1/admin/roles`, `/admin/roles/{id}`. Stalwart 관리 API는 `/jmap/`의 RPC라서 웹 UI 주소
  (`/admin/Management/x:Role`)는 참고할 경로가 아니다. 응답은 `id`, `description`, `enabledPermissions`,
  `disabledPermissions`부터. `roleIds`(포함 역할)는 구현할 때까지 **내지 않는다** — 개념 대응이지 API 호환 약속이 아니다.
- **ActivityPub 쪽은 따로, 나중에(§11-11).** `axismundi/activitypub/v1`에서는 Actor가 역할을 갖고 Activities가 권한을
  갖는 구조가 될 수 있다. JMAP 역할과 같은 정체성에 붙더라도 저장·판정은 공유하지 않는다.
- 12-17에서 유지되는 것: 추가 Account의 blob 생성 금지는 세 번째 역할이 아니라 역할 + Account 덮어쓰기 deny이고,
  막는 대상은 "대상 Account에 과금되는 blob 바이트를 늘리는 모든 경로"다(업로드, 들여오는 `Blob/copy`, FileNode 교차
  Account 복사·`blobId` 지정 생성 등). 이미 중복 제거돼 저장된 blob도 대상 Account에는 새 사용량이다. 구현은 과금 행을
  기록하는 한 곳에서 막는다. 관리자가 열 때는 덮어쓰기만 지운다. 기본 역할 이름은 §11-11.

### 5.0b 종류는 고정, 역할은 여럿·변경 가능 (소유자 2026-12-18)

Stalwart 실측(로컬, 2026-12-18): User account를 Group account로 바꾸면 "Cannot change the type of an existing
account."로 거부된다. 대신 같은 User account에 Custom role로 `Group`·`User`를 **여럿** 붙일 수 있다.
`admin@example.org`도 type은 User account, 역할은 Administrator. alice에 `Group` 역할만 남기자 `/jmap/session`이
403(인증은 통과, 권한 없음) — Stalwart에서는 역할이 로그인 주체의 권한이라 서버 사용 자체가 바뀐다. 우리는 로그인이
WP User(L3)라 Account 역할을 바꿔도 그 Account에서 허용되는 JMAP 동작만 바뀐다.

- **Account 종류는 Actor 타입에서 정해지고 바뀌지 않는다**(Actor 타입이 영구인 것과 같은 이유). 종류는 정체성의 사실일
  뿐 권한 판정에 쓰지 않는다.
- **역할은 Account에 여럿**(Stalwart·WordPress 모두 복수 역할). 판정은 붙은 역할들의 합집합, disabled가 언제나 이김
  (§5.1), 그 위에 Account 덮어쓰기.
- **기본 역할 = Actor 타입별 역할 + 관리자 역할 2개.**

  | 기본 역할 | 생성 때 붙는 Account | 첫 권한 |
  |---|---|---|
  | `person` | Person | 개인 데이터 동작(카탈로그 − Todo, dry-run 기준 18~22개) |
  | `group` | Group | 공유 데이터 동작(그룹 설계 때 확정) |
  | `organization` | Organization | **비움** — 관리자가 열 때까지 아무것도 못 함(의도) |
  | `application` | Application(시스템 Actor 포함) | 비움 — 서버 내부 생성 데이터는 역할 판정을 거치지 않음 |
  | `service` | Service | **비움**(의도) |

- **관리자 역할은 Account 역할에 두지 않는다**(2026-12-18, Stalwart 차집합 분석). 관리자의 Account도 Person 종류 +
  `person` 역할이고, 관리 권한은 WP capability(L3)다. 근거 — Stalwart 기본 역할의 차집합
  (`crates/common/src/auth/permissions.rs` main + docs/ref/permissions, 2026-12-18 읽음; 개수는 손으로 셈):

  | 차집합 | 내용 | 우리 층 |
  |---|---|---|
  | User − Group (23) | `authenticate`, 앱 비밀번호·API 키·패스키·OAuth 승인·계정 비밀번호 | 전부 로그인 수단 → WP User. Group의 `jmap*`은 User와 같다 |
  | Tenant Admin − User (49) | `sysAccount*`·`sysRole*` | 관리 작업 → WP capability(`/admin/accounts`·`/admin/roles`) |
  | | 도메인·DNS·DKIM·ACME·메일링 리스트·발송 큐·OAuth client | 메일 서버 기반 시설 → 해당 없음(호스팅) |
  | System Admin − Tenant Admin (~460) | `impersonate`, `fetchAnyBlob` | **거부** — 관리 권한은 데이터 접근이 아님 |
  | | `unlimitedRequests`·`unlimitedUploads` | Account quota(비우면 무제한)·Session `maxSize*` — 역할 아님 |
  | | `action*`·`task*`·서버 설정 `sys*`·`sysTenant` | WP-Cron·WP-CLI·WP 설정(`manage_options`)·네트워크(`manage_network`) |

  Stalwart가 이것을 역할에 넣는 것은 계정이 곧 로그인 주체라서다. tenant-admin은 우리에게서 멀티사이트 사이트 관리자,
  system-admin은 네트워크 관리자에 대응하고 단일 사이트에서는 같은 사람이다. `group` 역할을 `person`과 다르게 둘 근거는
  Stalwart에 없다(Group의 데이터 권한도 멤버에게 넘어가지 않음 — 멤버는 ACL, 우리는 위임 G) → 그룹 설계에서 정한다.
- 12-12의 "Account 종류를 두지 않는다"(§5.3 아래)와 "역할 하나"를 이것으로 대체한다.

### 5.0c Actor 만들기 권한 — Account 만들기 권한은 따로 없다 (소유자 2026-12-18)

로컬 Actor와 JMAP Account는 수명이 같다. JMAP은 Actors에서 정체성을 받을 뿐 Account를 스스로 만들지 않으므로
**정할 권한은 "Actor 만들기" 하나**이고, 소유는 Actors다(여기 적는 것은 Account가 따라 생기기 때문).

Stalwart 실측(로컬, 2026-12-18): 일반 User(alice)가 `x:Account/set`으로 Group을 만들면 `forbidden`. Session에
`urn:stalwart:jmap` 자체가 안 보인다. `sysAccountCreate`는 Tenant/System Admin에만 있다 — Group 생성은 관리자만.

지금(2026-12-18): Add Local Actor가 `edit_posts`만 본다(`axismundi-actors/includes/admin-navigation.php:20`,
`admin.php:1325`) — 기여자 이상이 Organization·Group·Service를 만들고 Account가 따라 생긴다. 추가 Account 우회
(§6)가 열려 있는 실제 경로다.

| Actor 타입 | 누가 만드나(기본) | 비고 |
|---|---|---|
| Person | 서버: 가입(`user_register`), 관리자의 사용자 목록 일괄 작업 | capability와 무관한 정해진 경로 |
| Group | **편집자 이상**(`editor`·`administrator`) | 만든 사람이 `actor_author` |
| Organization | **관리자만**. 관리자가 만들고 **확인된 사용자를 `actor_author`로 지정**한다 | 법인 확인은 사이트 운영 판단 |
| Application·Service | **관리자만**(아직은) | 역할 권한 비움 |

- 전용 WP capability로 둔다(이름 미정, 정하기 전 전역 grep). 관리자가 역할 편집 플러그인으로 다른 WP 역할에 줄 수 있다.
- `actor_author`는 "만든 사람, 또는 관리자가 지정한 사람"이다(Organization). 지정된 사람에게 `isPersonal` true.
- 권한이 있어도 남용 여지는 기본값이 줄인다: 추가 Account는 기본 할당 없음·blob 생성 deny(§5.0a·§6), `organization`·
  `service` 역할은 비움.

### 5.0d 0.1.3에서 구현한 것 (소유자 2026-12-28)

위 절들과 어긋나는 곳은 이 절이 우선한다. 8890(일회용 wp-env)에서 최종 ZIP으로 새 설치·0.1.2 업그레이드 검증.

- **이관은 자동, `admin_init`에서만.** `maybe_upgrade_entitlements()`: 역할 저장소 이관 → 새 권한 반영 → 기존
  Account 일괄 준비(`axismundi_jmap_account_setup`). wp-admin 페이지·`admin-ajax.php`·`admin-post.php`·WP-CLI
  `wp plugin` 명령이 실행한다(WP-CLI도 `admin_init`을 쏜다 — 실측). JMAP·프런트 요청은 이관하지 않는다
  (레지스트리를 동결하기 때문). 이관 전에는 예전 판정 그대로.
- **새 권한:** 처음 보는 권한(이관 뒤 설치한 FileNode 등)만 `person`·`group`에 한 번 넣는다
  (`ax_jmap_entitlement_known_permissions`). 비어서 시작하는 역할(`application` 등)에는 넣지 않는다.
- **Todo:** `person` Account는 기존·신규 모두 기본 ON(0.1.2에서 OFF였던 개인 Account도 켜짐 — 의도).
  `group` 등 나머지는 0.1.2 규칙 유지: 정책 스위치가 켜야 ON(`PERSON_DEFAULT_CAPABILITIES`). 이관 때 켜져 있던
  Group은 `source=policy` allow로 옮겨 스위치가 계속 끌 수 있다. 레지스트리 `requires_policy` 기본값은 false,
  출시 모듈 중 쓰는 것 없음.
- **정책 스위치(`set_account_policy`):** 끄면 행을 지우지 않고 `source=policy` deny를 쓴다(역할이 이미 허용하므로).
- **replace:** 역할의 allow·deny 모두 무시, Account 자신의 allow − 자신의 deny. 위임·객체 ACL은 그대로 적용.
- **Principal:** 모든 personal Account에 생성 시(및 업그레이드 백필) 만든다. personal 아닌 Account는 공유
  서비스가 필요할 때만 → 새 Group엔 `principals:owner`가 없다.
- **`currentUserPrincipalId`는 Account 단위:** 로그인 사용자의 personal Account면 그 Account 자신의 Principal,
  그 밖(위임)은 사용자의 personal Principal이 하나일 때만 그것, 여럿이면 null. 가입 Actor·웹 기본 Actor 규칙 없음.
- **미룸:** Account 권한 편집 화면, quota 집행, FileNode 기본 저장 정책(구독자 등 `upload_files` 없는 사용자의
  저장량 — FileNode 플러그인의 정책으로, Core가 `upload_files`를 해석하지 않음). 미참조 blob은 기존 만료 정리.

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
| 기본 역할은 첫 시작에만 생성, 새 권한은 기존 역할에 자동 추가 안 됨 | **다름(0.1.3, §5.0d)**: 처음 보는 권한만 `person`·`group` 기본 역할에 한 번 넣음. 관리자가 뺀 권한은 다시 넣지 않음 |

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

Session          accountCapabilities[C] 나옴 ⇔ 이 User가 이 Account에서 C의 메서드를 하나라도 쓸 수 있음(§5.2c, RFC 8620 §2)
                 isReadOnly ⇔ U 에 쓰기 계열 권한이 하나도 없음
메서드 실행      FileNode/set 의 create·update·destroy 를 각각 jmapFileNodeCreate/Update/Destroy 로 검사
한도             모듈이 등록한 quota 키(§5.1a): Account 값 → (없으면) 사이트 기본값(기본 할당 대상만, §6) — 역할 값 없음(2026-12-17)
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
  accountCapabilities  공유된 객체 타입의 capability 만 (예: FileNode 만 공유됐으면 filenode 만, RFC 8620 §2)
  isPersonal           false
  isReadOnly           공유 권리에 쓰기 계열이 없으면 true
  메서드 결과          공유된 객체(와 그 하위)만. /query·/changes 도 그 범위로 잘림
  업로드               공유 권리에 쓰기가 있을 때만, 한도는 소유 Account 의 quota 를 씀
G 와 S 가 둘 다 있으면  U = U_G ∪ U_S 가 아니라, G 범위는 G 대로·S 범위는 객체 단위로 각각 판정
```

- **구현 시점:** S도 첫 구현에 넣는다(§14, 가장 복잡한 경우부터). todo-poc가 이미 `shareWith`
  (`mayRead`·`mayWrite`·`mayAdmin`)와 공유 Account의 Session 노출(`shared_actors()`)을 갖고 있으므로,
  FileNode 없이 TodoList로 S 경로를 끝까지 검증하고 FileNode는 그 위에 얹는다.
- 관리자의 "사용자 JMAP Session" 화면은 S로 나온 Account를 **읽기 전용**으로 보여 준다(출처: 공유).
  관리자가 거기서 S를 편집하지 않는다 — 공유는 객체 소유자의 행위다.
- Account owner(personal)도 다른 User에게 Account 접근권을 주지 못한다 — 관리자에게 요청한다.
  나중에 owner 위임을 열면 Stalwart 규칙("주는 사람은 자기 실효 권한 안에서만")을 함께 넣는다.

### 5.2c capability 노출 규칙 — 표준 URN과 특수 URN (소유자 2026-12-15, 같은 날 RFC 대조로 정정)

**RFC 8620 §2가 정한다:** `accountCapabilities`에는 그 User가 이 Account에서 해당 capability의 메서드를 쓸 수 있을 때만
키를 넣는다(MUST), 쓸 수 없으면 넣지 않는다(MUST NOT). 쓸 수 없는 Account에 호출하면 `accountNotSupportedByMethod`.
RFC의 예도 "contacts만 공유된 Account는 contacts capability만"이다. 처음 적었던 "표준 URN은 모든 Account에 서버
capabilities 그대로"는 이 MUST NOT을 어겨서 버렸다(Codex 지적, 원문 확인).

```txt
키 있음 ⇔ 이 User가 이 Account에서 그 capability의 메서드를 하나라도 쓸 수 있음(읽기 포함)
          = U(G 경로) 또는 S(공유 객체 타입)에 그 capability 소속 권한이 하나라도 있음

표준 URN   core·blob·blob2·filenode·quota, 이후 calendars·contacts …
           관문 기본값이 read 라(§5 L3) 개인·위임 Account 에서는 사실상 늘 키가 있다.
           쓰기 제한은 키를 빼지 않고 isReadOnly·capability 속성 may*(최상위 생성 등)·객체 myRights·
           메서드 forbidden·uploadUrl 403 으로 낸다 — 읽기 메서드가 하나라도 되면 키는 남는다.
           공유로만 보이는 Account(S)는 공유된 객체 타입의 capability 만(c27d207 동작이 맞다).
           quota(RFC 9425)는 Account 에 걸린 한도라 "이 Account 의 quota 를 읽을 권한"으로 판단한다:
           개인 Account 와 직접 위임(G, 읽기 전용 포함) Account 에는 키, 공유(S)로만 보이는 Account 에는 없음
           (소유 Account 전체 사용량·한도는 공유받은 사람에게 숨긴다). 이후 submission·vacationresponse·sieve 처럼
           성질상 소유자 메서드인 URN 은 각 모듈이 같은 방식으로 G/S 범위를 선언한다.
특수 URN   서버 관리·벤더·실험(todo urn:com.example:jmap:todo, Stalwart urn:stalwart:jmap 류)
           Account 역할·덮어쓰기(A)가 그 capability 권한을 주지 않으면 키가 없다.
```

- 판정식 U는 그대로다. 소유자 의도("세부 가부는 메서드 단위")는 **쓰기** 쪽에 적용된다: 읽기가 되는 한 키는 남고,
  쓰기는 메서드·객체 단위로 막는다. 키 자체가 빠지는 것은 그 capability의 메서드를 하나도 못 쓸 때뿐이다.
- Todo는 Tasks GUI 이후 서버·클라이언트에서 걷어낼 가능성이 높아, Account 역할 필터를 실험하는 특수 URN으로 둔다.
- 관문 밖 User(예: 새 설치의 구독자): FileNode·blob 읽기는 `read`라 키가 있고, blob 생성 관문 밖이면 업로드 403·
  `Blob/upload` 거부, FileNode 쓰기 없으면 `may*` false·`isReadOnly` true.
- 이 규칙은 현재 동작과 같은 모양이다(blob·filenode는 `read` 사용자 전부에 광고, Todo만 Account별, 공유 Account는
  공유 타입만) — 이관 보존이 쉽다.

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
ax_jmap_roles(slug, label, builtin, updated_by, updated_at)      역할 정의(이름 충돌 피해 2026-12-18 정함)
ax_jmap_role_permissions(role_slug, permission, effect enum('allow','deny'))
모두 JMAP 코어 소유(§5.0a, 2026-12-18) — Actors·Activities와 테이블 공유 없음
ax_jmap_accounts.permissions_mode enum('inherit','merge','replace')
ax_jmap_account_roles(account_id, role_slug)                 Account에 역할 여럿(§5.0b)
ax_jmap_account_permissions(account_id, permission, effect)  Merge/Replace 목록(권한 이름이 카테고리를 정함)

ax_jmap_account_quotas(account_id, quota_key, value)          quota는 Account에만(2026-12-17)
ax_jmap_role_quotas(…)                                       초안에 있었음 — 역할 분리로 쓰지 않음, 이관 후 제거
ax_jmap_wp_role_map(…)                                       초안에 있었음 — 런타임 추론 금지(§5.0), 이관·생성 기본값 선택에만
ax_jmap_account_capabilities(…)                              기존 테이블 — 이관 원본일 뿐(새 판정에 안 씀)
                                                             enabled=1 → 그 capability 권한 allow,
                                                             limits_json 의 각 키 → 같은 이름 quota 키(등록된 키만)
                                                             이관 확인 후 제거
ax_jmap_account_access(account_id, user_id, relation, preset, permissions_mode, granted_by, …)  §4
ax_jmap_access_permissions(account_id, user_id, permission, effect)                  프리셋에 대한 User별 가감
```

- 기존 `enabled=1` 행(todo-poc)은 이관 시 그 capability 소속 권한 전부 allow로 옮긴다 → 동작 변화 0.
- 역할 편집 = 그 역할 Account 전부에 즉시 반영. ~~대응표 변경 = "WP 역할을 따름" Account 전부에 반영~~ — 폐기(§10.2).

### L0 서버

변경 없음. Session 최상위 `capabilities`는 계속 "이 서버가 지원하는 것"이다(§11-5 정리).

### L1 Account 역할 — 권한 세트 (Account당 하나)

- 예: `user`(Mail·Contacts·Files 읽기·쓰기, Files 공유), `group`(Files 읽기·쓰기,
  공유 끔), `directory`(Principals 읽기만). 이름과 구성은 관리자가 정한다. **역할은 용량을 담지 않는다**(§5.0, §6).
- **기본 역할은 권한을 미리 채워 만든다**(소유자 결정 2026-12-12, Stalwart처럼 설치 직후 동작). 첫 활성화 때
  한 번만 만들고, 이후 관리자가 바꾼 역할은 업그레이드가 덮어쓰지 않는다(부여 기록 옵션, L3와 같은 방식).
  **Todo(`urn:com.example:jmap:todo`)는 기본 역할의 기본 권한에 포함한다** — Todo 권한 전부와 Principal 읽기,
  그리고 그에 따른 Session `accountCapabilities`. 다른 모듈의 권한을 기본 역할에 넣을지는 모듈마다 등록 때 선언한다.
- **켜고 끄는 곳은 WordPress 관리 화면**이다: Account 프로필(역할·덮어쓰기)과 User Session 편집(G·좁힘).
  지금의 Todo 관리 메뉴 "Enable" 버튼(`enable_account`)과 정책 행은 이 슬라이스에서 이 두 화면으로 대체·이관한다.
- 여러 역할 합치기는 첫 버전에 없다 — 한 역할의 allow와 다른 역할의 deny, 서로 다른 한도 중 무엇이
  이기는지를 먼저 정해야 하기 때문이다. 예외는 Account 덮어쓰기로 처리한다.
- ~~**Account 종류(type)를 두지 않는다**(소유자 결정 2026-12-12)~~ — **정정(2026-12-18, §5.0b)**: 종류는 Actor
  타입에서 정해지고 고정, 판정은 역할로만. 아래 "타입에서 권한을 끌어오지 않는다"는 그대로 유효하다. 개인·그룹·사이트 Account의
  권한 차이는 **어떤 역할을 붙였는가**로만 드러난다. Stalwart의 User/Group account 구분, AS2 Actor type,
  RFC 9670 `Principal.type`에서 권한을 끌어오지 않는다(READING-RFC9670: 권한을 타입에서 유도하지 않음).
- ~~개인 Account의 기본 역할은 WP 역할 → Account 역할 대응표로 고른다. 기본값 "WP 역할을 따름"~~ —
  **정정(2026-12-17, §5.0·§10.2)**: 새 Account는 **생성 경로의 기본 역할을 명시 저장**한다. "WP 역할을 따름"
  상태는 두지 않는다. 역할이 없으면 권한 없음.
- **추가 Account(2026-12-17).** 기본 저장 공간을 자동으로 받는 Account는 User당 하나 — 가입 때 생긴 Account다(§6).
  그 User가 나중에 만든 Account(Add Local Actor, Group·Organization)는 관리자가 열기 전까지 **새 blob을 만드는
  권한(`jmapBlobUpload` 등)과 기본 용량을 받지 않는다**. `quota: 0`으로 모든 쓰기를 막는 대신 생성 권한을 주지 않아,
  "왜 안 되는가"가 권한 거절로 드러나게 한다. Account를 늘려 용량을 얻는 우회를 막는 장치다.
- Group Actor 생성 화면·Account 프로필에서 관리자가 다른 역할을 고른다. 사이트 Actor Account도
  다른 Account와 똑같이 역할로 다룬다(특수 종류 없음).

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
- **capability별 기본 관문(소유자 2026-12-15).** 모듈 선언은 시드(처음 한 번 부여)에만 쓰고 런타임 층을 늘리지 않는다.
  - Todo(`com.example`): `read`가 있는 역할 전부(댓글 수준).
  - **blob 생성**(core uploadUrl, `Blob/upload`, 다른 Account에서 들여오는 `Blob/copy`): 시드 시점에 **`upload_files`를
    가진 역할**(코어 기본값이면 administrator·editor·author). WP 미디어 업로드와 같은 선 — 바이트를 새로 만드는 일이고
    `maxDiskBytes`가 걸리는 곳도 여기다. blob 읽기(downloadUrl, `Blob/get`·`Blob/lookup`)는 `read`.
  - FileNode: `read` 역할 전부. 트리 탐색·정리·공유받은 폴더 보기는 바이트를 만들지 않는다. 새 파일 내용은 blob 생성
    관문을 따로 통과해야 하므로, 관문 밖 User는 자기 Account에 파일을 올리지 못한다.
    Calendar·Contacts는 각 모듈이 선언할 때 정한다.
  - 업그레이드 설치는 현재 노출을 보존한다: 지금 FileNode·Blob이 `read` 역할 전부에 노출되므로 기존 설치는 blob 생성
    관문도 `read` 역할에 부여하고, 새 설치만 위 기본값. Todo는 기존 설치에서 opt-in이었으므로 켠 Account만 allow 덮어쓰기.
  - ~~quota를 사람 등급별로 나누는 것은 WP 역할 → Account 역할 대응표와 `role_quotas`로 한다~~ — **정정(2026-12-17)**:
    quota는 역할과 분리해 Account에 둔다(§6). 등급별 기본값이 필요하면 생성 시점에 Account quota로 명시 저장한다.
  - 관문 밖 User(기여자·구독자)에게 일부를 여는 것은 **공유(S)** 로 한다 — 공유 받기는 L3를 거치지 않고, 공유하는
    쪽의 공유 권한·객체 ACL·소유 Account 상한 A가 결정한다(§5.2a 수정 예정, S 구현 슬라이스에서).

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
quota 키  maxDiskBytes, maxPendingUploads   (JMAP 코어가 등록, Account 값 — 역할에서 오지 않음)
  기준 사용량 = 그 Account 의 업로드 행 + 참조(refs) 가 가리키는 blob 크기 합
  집행       = blob-store 업로드 경로, 업로드 잠금 안에서 quota 검사(check_account_limit()를 quota 키 기반으로 바꿈)
  게이트     = 권한 jmapBlobUpload ∈ U(user, account)  (Stalwart unlimitedUploads 같은 한도 우회 권한은 두지 않음)
               (현행은 Actor 운영 역할 owner/editor — §4 분리 때 바뀜)
```

**용량 값은 관리자가 직접 넣는다**(소유자 2026-12-12). blob이 실제로 들어가는 곳이 호스팅 디스크(fs)일 수도,
R2 같은 버킷일 수도 있고, 그 한계는 호스팅 요금제·버킷 정책이 정한다. 플러그인은 그 한계를 알 수 없으므로
**기본값을 발명하지 않는다.**

```txt
저장소 전체 용량   (선택) 설정 → 미디어의 JMAP blob storage 옆. 백엔드의 성질이라 백엔드 설정과 같이 둔다.
                   domain used(아래 정의)가 이 값을 넘게 되는 쓰기를 거부. Account 사용량의 합이 아니다.
Account별 용량     Account의 quota 키 maxDiskBytes. 관리자가 입력. 역할에서 오지 않는다(2026-12-17).
사이트 기본 용량   (선택) 기본 할당 대상 Account — User당 하나, 가입 때 생긴 Account — 에만 쓴다.
                   추가 Account는 관리자가 열기 전까지 blob 생성 권한도 기본 용량도 없다(§5 L1).
값이 없을 때       그 층에서는 제한 없음(백엔드 자체 한계만). 지금 스테이징 동작과 같다.
```

**기본 할당은 웹 기본 Actor·`primaryAccounts`와 묶지 않는다(2026-12-17).** 사용자가 기본 Actor나 기본 Account를
바꿔도 용량이 따라 옮겨 가거나 새로 생기지 않는다. 기본 할당 대상은 가입 때 정해 Account에 저장한 사실이다.
작성자 단위 합산 한도(Stalwart 테넌트 quota에 해당)는 지금 넣지 않는다 — 표준 `scope`에 대응이 없고, 위 규칙으로
Account를 늘려 얻는 이득이 없어진다.

**사용량 정의 — 집행과 광고가 같은 값을 쓴다(2026-12-17).** blob은 내용 주소(`b`+sha256)로 중복 제거되므로 두 값이 다르다.

```txt
Account used = 그 Account의 업로드 행 + 참조 행이 가리키는 blob 크기의 합   (논리 사용량, account_quota_bytes())
domain used  = 사이트에 저장된 고유 JMAP blob의 바이트 합                   (중복 제거한 저장량, 같은 blob 한 번)
```

- **Account 안에서도 blob은 한 번만 센다.** A의 업로드 행과 FileNode 참조 행이 같은 blob을 가리키면 A에 한 번만 과금한다
  (`account_quota_bytes()`의 UNION이 이미 그렇다).
- 예: A와 B가 같은 100MB blob을 참조하면 A 100MB, B 100MB, domain 100MB. B가 그 blob을 처음 참조하면 B의 사용량만
  늘고 domain은 그대로다.
- 쓰기 하나의 증가분은 따로 계산한다. 이미 저장된 blob을 다른 Account로 복사하면 대상 Account used는 그 크기만큼
  늘지만 domain used는 그대로다. 새 내용을 올리면 둘 다 는다. 각 한도는 자기 증가분으로 검사한다.
- Account Quota 객체의 `used`·`hardLimit`, domain Quota 객체의 `used`·`hardLimit`도 위 두 정의 그대로 낸다.
- **판정 기준은 하나, 저장 함수는 경로마다.** 업로드와 복사는 트랜잭션 경계가 달라 저장 함수를 합치지 않는다. 각 경로가
  같은 증가분 판정(Account·domain)을 호출하고, 기존 잠금(`with_account_quota_lock`)을 커밋까지 유지한다.

**실제로 집행하는 한도만 Quota로 광고한다(2026-12-17).** RFC 9425 Quota 객체의 `hardLimit`은 서버가 쓰기에서 실제로
거절하는 값이어야 한다. 집행 코드(업로드 잠금 안의 검사, `account_quota_allows()`)가 연결되기 전에는
`urn:ietf:params:jmap:quota`를 노출하지 않는다 — 2026-12-17 실측으로 그 검사에는 호출부가 없다(§5.0).

- 입력 칸 옆에 판단 근거를 보여 준다: fs면 `disk_free_space()`로 읽은 남은 공간(읽을 수 있을 때만),
  S3/R2면 "용량은 제공자 대시보드의 버킷 정책을 확인"이라는 안내와 현재 JMAP 사용량 합. 근거를 못 읽으면
  못 읽었다고 적는다(추정치를 만들지 않는다).
- **보기와 바꾸기를 나눈다(소유자 2026-12-15).**
  - 사용자는 자기 quota를 **표준 JMAP Quotas(RFC 9425, `urn:ietf:params:jmap:quota`)로 읽기만** 한다.
    RFC 9425에는 `Quota/set`이 없다(get·changes·query·queryChanges만). 개인·직접 위임(G) Account에만(§5.2c), 공유(S)로만 보이는 Account에는 없음.
    quota 키 `maxDiskBytes` → Quota 객체(`resourceType` octets, `scope` account, `used`, `hardLimit`).
  - 바꾸는 곳은 관리 REST뿐이고 `manage_options`만: ~~역할 기본값 `/account-roles`(role_quotas)~~(폐기, 2026-12-17),
    사이트 기본 용량(설정 → 미디어), Account별 `/accounts/{id}?context=edit`(account_quotas, revision CAS). 본인의 edit 컨텍스트라도 quota 칸은 읽기 전용.
    관리자라는 이유로 그 Account의 파일 접근권이 생기지는 않는다.
  - 공유(S)로 소유 Account에 업로드해도 소유 Account 한도가 적용된다. 초과 시 남은 바이트 수를 알려 주지 않고 거절한다.
  - **사이트 전체 용량은 `scope: domain` Quota(소유자 2026-12-15).** RFC 9425 §3.1 domain = "이 도메인을 공유하는 모든
    Account", global = "서버의 모든 Account". WordPress 사이트 = domain, 멀티사이트 네트워크 = global.
    - 사이트 관리자(`manage_options`)가 접근할 수 있는 Account에서만 domain Quota를 노출한다.
      `Quota/get`, `Quota/query`, `Quota/changes`, `Quota/queryChanges`에 같은 가시성 규칙을 적용한다.
      일반 사용자는 직접 위임 Account에서도 account scope만 본다(RFC 9425 §8).
    - `used`는 사이트가 저장한 JMAP blob 바이트다. Account별 사용량을 더하지 않고 같은 저장 객체를 한 번만 센다.
      `hardLimit`은 설정 → 미디어의 JMAP 저장소 한도이며, 같은 집계 기준으로 집행한다.
      `name` 또는 `description`에는 현재 백엔드를 명시한다. 관리자가 한도를 설정하지 않았으면 domain 객체를
      내지 않는다(`hardLimit` 필수). 사용량은 관리 화면에서 본다.
    - global은 멀티사이트 단위로 플러그인을 확장할 때 검토(네트워크 전체, `manage_network`). 지금은 내지 않는다.
    - 거절은 Account 한도든 사이트 한도든 같은 모양(`overQuota`·업로드 거절, 남은 바이트 없음) — 사이트 상태가 새지 않게.
    - **백엔드 진단은 별개다.** WP 미디어(`wp/v2/media`)는 JMAP 사용량에 포함하지 않는다. 파일시스템에서는
      JMAP 저장 경로의 여유 공간을 읽을 수 있을 때만 관리자에게 표시하고, WP 미디어와 같은 볼륨임을 확인한
      경우에만 공유 공간이라고 표시한다. 파일시스템 여유 공간을 호스팅 계정의 남은 할당량으로 해석하지 않는다.
      R2·S3는 WordPress 호스트의 디스크 용량과 별개이며, 공급자 한도나 잔량을 확인할 수 없으면 알 수 없음으로 표시한다.
      JMAP 한도 이내에서 백엔드 쓰기가 실패하면 저장소 오류로 처리한다. 사용자에게 내부 용량 수치를 노출하지 않고
      관리자 진단에서는 한도 초과와 백엔드 쓰기 실패를 구분한다.
  - **비표준 확장은 범위 밖(소유자 2026-12-15).** 공유받은 사람에게 quota 공개, 공유 폴더별 하위 할당 같은 것은
    표준(8620·9670·9425·9404) 100% 달성, 엣지 케이스 정리, 안정화 이후에야 검토한다. quota를 보여 주려면 위임(G)을 준다.
- 사용량은 백엔드와 무관하게 blob 행의 `size` 합으로 센다. 백엔드를 바꿔도 기존 행이 옛 저장소에 남아 있으므로
  사용량에서 빠지지 않는다.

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
| Accounts | 그 URI를 가진 Account 수 | G로 나온 Account(개인·위임) + S로 나온 Account(객체 공유, §5.2a) |
| Default account | `primaryAccounts[URI]` | JMAP 소유 User×capability 기본 Account(§4), 그 기능을 쓸 수 있는 것만 |
| App | 클라이언트 구현 여부 | 서버와 무관 |
| 행 펼침 | 서버·Account 쪽 capability 속성 | 등록 시 server 속성, provider grant 속성(한도 반영) |

따라서:

- **Server Yes · Account No**는 "서버는 지원하지만 이 User가 이 Account에서 그 메서드를 하나도 못 씀"을 뜻한다
  (특수 URN이 역할로 걸림, 공유 Account에 그 타입이 없음, S 전용 Account의 quota). 쓰기만 막힌 경우는 `isReadOnly`·`may*`·
  `myRights`로 본다(§5.2c). 그래서
  Session 최상위 `capabilities`를 사용자별로 줄이지 않는다(§11-5 정리).
- **Account마다 다른 집합**이 나와야 한다 — 개인 Account와 Group Account에 붙인 역할(§5 L1)이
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
| JMAP 관리 `admin.php?page=axismundi-jmap` | 서버 | Account 역할 목록·세트 편집, WP 역할 → Account 역할 대응표, 기능별 WP cap↔역할, Account 목록. blob 저장 위치는 설정 → 미디어 |
| **Account 프로필** `admin.php?page=axismundi-jmap-account&account=aN` | 한 Account = A(account) | 역할, 덮어쓰기, 한도. 권한마다 **역할 기본값 → 개별 덮어쓰기 → Account 실효값** 세 칸(출처가 보이게). 이 Account에 접근하는 User 목록(relation·프리셋 → 각 User Session 화면 링크), Actor 화면 링크 |
| **사용자 JMAP Session** `users.php?page=axismundi-jmap-session&user_id=N` | 한 User | 아래 |
| 내 JMAP Session `users.php?page=axismundi-jmap-session`(user_id 없음 = 나) | 나 | 내 Account·실효 기능 보기, 권한 있는 후보 중 기능별 기본 Account 선택, Session preview |
| `profile.php`·`user-edit.php`의 JMAP 섹션 | 진입점 | 요약 몇 줄(Account 수, 기능별 기본 Account) + 위 화면 링크. 편집 칸은 두지 않는다 |

**사용자 JMAP Session 화면** (Codex 제안 + 소유자 요구 2026-12-12)

```txt
Accounts       이 User에게 나갈 Account 연결: 작성자 Account(읽기 전용 표시, Actor 화면에서 작성자 변경) +
               위임(delegate) 행 rights(read / write)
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
- **profile.php 안에 두지 않고 별도 페이지로 분리한다**(소유자·Opus 2026-12-12). WordPress에 profile.php의
  하위 경로는 없다 — profile.php/user-edit.php는 `show_user_profile`·`edit_user_profile` 섹션을 모은 **한 폼**이고
  한 번의 POST(`personal_options_update`·`edit_user_profile_update`)로 저장된다. 그 폼에 Session 편집을 넣으면
  (1) 화면이 커지고 (2) `edit_users`로 제출되는 폼 안에 `manage_options` 전용 칸이 섞여 저장 권한 판정이
  흐려진다. 그래서 Users 메뉴 아래 `add_users_page()`로 둔다(URL `users.php?page=…`, 메뉴 강조가 Users에 남음).
  user_id 없음 = 나, 있음 = 그 User — profile.php / user-edit.php 짝과 같은 모양. users.php 목록 행 동작에도
  "JMAP Session" 링크. Default 칸은 자기 자신도 바꿀 수 있고(후보 안에서), Accounts·Permissions는 관리자만.

## 10. 사용자 생성과의 연결

**가입하면 Actor와 Account를 기본으로 만든다**(소유자 2026-12-12).

```txt
WP 가입(user_register) → (Actors) 핸들 없는 개인 Person Actor
                       → (JMAP)  Account 행 + personal 연결
                       → (JMAP)  Account 역할 = 가입 경로 기본 역할을 명시 저장
                                 + 기본 할당 대상 표시(사이트 기본 용량을 받는 User당 하나의 Account)
```

2026-12-17 실측: 위 첫 두 줄(Person Actor, Account 행, 두 Session의 `isPersonal: true`)은 wp-env에서 동작한다.
WP.com Atomic에서 사이트에 추가된 사용자와 플러그인 설치 전 기존 사용자는 `user_register`를 거치지 않아 Actor가 없다
(스테이징 사용자 5명 중 4명). 이들의 소급 생성은 §11-6에 남은 결정이다.

### 10.1 세 권한 어휘는 WP 역할과 같지 않다

WordPress 역할은 **발행 모델**(글을 쓰고 내보내는 권한)이다. 구독자는 읽고 댓글 다는 사람이다.
메일·파일 서버 사용자 권한(JMAP)과 소셜 커뮤니티 참여 권한(ActivityPub)은 다른 축이라, 셋이 어긋나는
것이 정상이다.

```txt
WordPress  발행        subscriber < contributor < author < editor < administrator
JMAP       데이터      Account 역할(권한 세트 + quota)            ← 이 문서
ActivityPub 소셜       C2S 로 할 수 있는 Activity (Follow·Like·Reply·Create Note·Article …)  ← Activities 몫
```

그래서 WP 역할에서 권한을 **계산**하지 않고, WP 역할을 **기본값을 고르는 열쇠**로만 쓴다.

ActivityPub 쪽 예(소유자 2026-12-12, Activities가 정할 몫 — 여기엔 참고로만 적는다): 구독자도 소셜 참여,
즉 `inReplyTo`가 있는 Note(답글)와 Like는 할 수 있다고 볼 수 있다. 블로그 발행(Article, 자기 글 Create)은
WP 발행 권한을 따른다. 현재 C2S outbox 실측(코드): Like/Undo는 `can_act_as()`만 보고, Create는 WP 글을
가리킬 때 그 글의 `edit_post`를 보며, 인라인 Create는 Question만 받는다 — 답글 Note 인라인 Create는 아직 없다.
즉 AP 쪽에도 "WP 역할 → 허용 Activity 기본값" 대응이 필요해질 것이고, JMAP 대응표와는 따로 둔다.

### 10.2 WP 역할 → Account 역할 대응표 (사이트 설정)

```txt
WP 역할          기본 Account 역할(예시 — 값은 관리자가 정함)
administrator    user
editor           user
author           user
contributor      user-lite
subscriber       (없음)      ← Account·Actor는 만들지만 JMAP 권한 0
```

- **정정(2026-12-17, §5.0).** 이 대응표는 **Account를 만드는 순간 기본 역할을 고르는 데에만** 쓴다(기존 설치 이관
  포함). 고른 역할은 Account에 저장되고, 이후 WP 역할 변경(`set_user_role`)이나 대응표 변경을 따라가지 않는다.
  아래 "WP 역할을 따름(inherit)" 안은 폐기한다 — 한 User의 여러 Account를 그 User의 WP 역할 하나로 다시 계산하게 되고,
  WP 역할을 바꾸는 일이 Account 권한을 몰래 바꾸기 때문이다.
  - ~~Account 역할 칸 기본값 "WP 역할을 따름", `set_user_role` 때 대응표대로 따라감, 대응표 변경 시 inherit Account 전부 변경~~
  - 구독자를 저자로 올렸을 때 Account도 열려야 한다면, 관리자가 Account 역할을 바꾼다(또는 WP 관문 L3가 막고 있던 것이
    풀린다 — 관문은 User 층이라 이건 정상적으로 따라간다).
  - 대응이 없는 WP 역할 = 생성 시 역할 없음.
  - 추가로 만든 Account(Add Local Actor, Group·Organization)는 이 대응표가 아니라 "추가 Account 기본 역할"(blob 생성 권한
    없음)을 받는다(§5 L1).
- §5 L3 WP capability 게이트와는 다른 층이다. 게이트는 User 단위 상한(U를 자르는 칼), 대응표는 Account
  역할을 고르는 기본값이다.

### 10.3 구독자 Actor의 공개 범위 — 구현 전 확인

모든 가입자에게 Actor를 만들면 그 Actor 문서가 공개 URL로 서는지가 문제다(가입 사실 노출).
핸들이 없으면 WebFinger로는 찾을 수 없지만, `id` URL이 응답하는지는 **측정하지 않았다**.
구현 전에 핸들 없는 Actor의 `id` GET·WebFinger·공유 inbox·팔로워 목록 노출을 실측하고,
필요하면 "핸들 등록(계정 활성화) 전까지는 404/비공개"로 둔다. 이건 Actors 쪽 결정이다.

### 10.4 Account 이름

핸들도 표시 이름도 없는 Actor의 Account `name`은 빈 문자열이 된다. 대체값으로 Actor `id` IRI를 쓰는
안을 제안한다(핸들이 생기면 acct 주소로 바뀜).

## 11. 소유자 결정 필요

1. ~~Account 종류 집합~~ — **종류를 두지 않고 역할로만 구분**(2026-12-12). Account당 역할 하나.
   개인 Account 기본 역할은 WP 역할 대응표(§10.2). 첫 활성화 때 역할은 **미리 채워** 만든다(2026-12-12, §5 L1) —
   Todo는 기본 권한에 포함.
2. ~~한도 덮어쓰기 방식~~ — **quota 키 단위로 정리**(§5.1a·§5.3). ~~키마다 역할 값 → Account 값~~ → Account 값, 없으면 사이트 기본값(기본 할당 대상만, 2026-12-17 §6).
3. **역할 게이트 세분도** — capability당 노출 cap 하나(제안) vs 읽기·쓰기 cap 둘.
4. ~~quota 값 없는 Account의 업로드~~ — **정리**(§6): 용량은 관리자가 입력, 플러그인 기본값 없음, 값이 없으면 그 층은 제한 없음.
   저장소 전체 용량(선택)은 설정 → 미디어의 백엔드 설정 옆에.
5. ~~Session 최상위 `capabilities`~~ — **현행 유지로 정리**(§7.1): 등록된 것 전부. 클라이언트 Capabilities 표의 Server 열이 이것이다.
6. **사용자 생성 시 Actor** — 가입 시 기본 생성으로 정리(§10). 남은 것: 기존 사용자 소급 여부, 핸들 없는 Actor의
   공개 범위(§10.3 실측 후 Actors에서), Account 이름 대체값.
7. **관리 API 전송** — WordPress REST vs JMAP 벤더 capability(Stalwart 방식). §13.
8. ~~JMAP 접근 rights~~ — **정리(2026-12-12)**: 권한 목록 + 프리셋(§5.2). 위임 관리는 첫 버전 **사이트 관리자만**,
   공유는 **Account 상한 ∧ User 권한 ∧ 객체 ACL 셋 다 통과**(§5.2a).
9. ~~분리 시 이관~~ — **자동 복사 안 함으로 정리**(§4). 배포 전 사라지는 managed 접근 목록 보고.
10. ~~WP 역할과 Account 역할~~ — **분리로 정리(2026-12-17, §5.0)**: 셋 다 판정에 남되 서로를 따라 바뀌지 않음.
    Account 역할은 생성 시 명시 저장, "WP 역할을 따름" 폐기(§10.2). quota는 역할에서 떼어 Account에(§6).
    기본 용량은 User당 하나(가입 Account), 추가 Account는 관리자가 열기 전까지 blob 생성 권한·용량 없음(§5 L1).
    웹 기본 Actor·`primaryAccounts`와 묶지 않음. 작성자 합산 한도는 넣지 않음. Stalwart `x:Role` 구조를 따르되 인증 권한은 WP.
    **남은 것**:
    - 기존 설치 전환 규칙 — 지금 FileNode·Blob이 `read` 역할 전부와 모든 작성 Account에 열려 있다. 전환이 접근을 갑자기
      줄이지 않게, 기존 Account 각각에 지금 동작과 같은 역할을 명시 저장하는 이관을 먼저 검증한다(dry-run 목록).
    - 어떤 기존 Account가 "기본 할당 대상"인지 — User당 여러 작성 Account가 이미 있는 설치(wp-env admin, 스테이징
      kimjiwoon96)에서 고르는 규칙.
    - 포함 역할(`roleIds`, Stalwart Extends)은 첫 버전에 없음 — 그대로 둘지.
11. **JMAP 역할 관리 API와 이름(2026-12-18 열림)** — 소유는 JMAP 코어로 정리(§5.0a). 남은 것:
    - ~~경로~~ → `/admin/roles`·`/admin/roles/{id}`로 확정(2026-12-18, §5.0a·§13).
    - ~~기본 역할 이름~~ → Actor 타입별 역할(§5.0b, 2026-12-18). 관리자 역할은 Account 역할에 두지 않음 → WP
      capability(§5.0b 차집합 표).
    - 남은 것: 관리 capability와 Actor 만들기 capability의 이름(§5.0c), `group` 역할의 첫 권한.
    - AP 쪽(Actor 역할 + Activities 권한)은 별개 설계 — 나중에.

## 12. 감사 계획

- **Replace가 위 층을 넘지 않는가**: User 부여 Replace 목록에 A(account)에 없는 권한·WP cap 없는 권한을 넣어도
  Session·메서드 실행·`myRights` 어디에도 나타나지 않는지. Account Replace가 등록 안 된 권한 이름을 받으면 거부되는지.
- **공유 노출 경로(S, todo-poc로 첫 구현에서, FileNode에서 재검증)**: 객체 하나만 공유받은 User의 Session에 그 Account가 `isPersonal:false`·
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
- WP 역할 대응: inherit Account는 `set_user_role` 후 다음 요청에서 대응 역할, 직접 지정 Account는 그대로.
  구독자(새 설치) = Account·Actor는 있고 읽기 메서드가 되는 표준 URN은 광고되지만 쓰기 관문 밖이면 `isReadOnly` true·
  `may*` false·업로드 403(§5.2c, 2026-12-15 변경. 이전안: `accountCapabilities` {}).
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
- 클라이언트 표 재현: 개인·위임(G) Account fixture에서(공유 S Account 포함 — todo-poc로) Server/Account/Accounts/Default 열이 기대값과 같은지(Session JSON으로 단언).
- provider가 한도를 넓히려 하면 실패.
- `maxDiskBytes` quota: 업로드 잠금 안에서 경계값 정확히(한도 = 사용량 + 증가분은 허용, +1은 거부).
- quota 보기·바꾸기 분리: `Quota/get`이 자기 personal Account 값을 내고 `Quota/set`은 `unknownMethod`,
  일반 User의 `accounts/{자기 id}` quota PATCH는 403, 관리자 변경은 다음 업로드부터 반영.
- 노출 규칙(§5.2c, RFC 8620 §2): 모든 Account·User 조합에서 키가 있으면 그 capability 메서드 하나 이상이 실제로
  성공하고, 키가 없으면 호출이 `accountNotSupportedByMethod`. 공유 Account는 공유 타입만. 관문 밖 User에게 쓰기
  메서드·업로드가 실제로 거부되는지 호출로 단언.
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
GET/POST/PATCH /wp-json/axismundi/jmap/v1/admin/roles[/{id}]      (Account 역할 ≈ x:Role: id·description·enabled/disabledPermissions)
GET        /wp-json/axismundi/jmap/v1/admin/accounts            (WP 목록 관례: page·per_page·search, X-WP-Total)
GET/PATCH  /wp-json/axismundi/jmap/v1/admin/accounts/{accountId}  (쓰기: 역할[]·덮어쓰기·quota, revision 으로 CAS;
                                                                 읽기 전용: 사용량(논리 바이트)·createdAt=Actor 생성 시각)
GET        /wp-json/axismundi/jmap/v1/admin/capabilities        (L3 관문: capability별 WP cap·역할, 부여/회수는 PATCH)
GET/PATCH  /wp-json/axismundi/jmap/v1/admin/users/{userId}       (Account 연결·User별 좁힘·기본 Account)
GET        /wp-json/axismundi/jmap/v1/admin/users/{userId}/session  (그 User 기준 Session preview, 읽기 전용)
```

- Account 리소스가 얇은 이유(2026-12-18): Stalwart Account 화면의 locale·timezone·앱 비밀번호·API 키·패스키는
  **사람의 것**이라 WP User 쪽(`get_user_locale`, timezone은 user meta 신설, WP 앱 비밀번호)이다. Account에는
  데이터 묶음의 것(역할·덮어쓰기·quota·사용량)만 둔다. Group Account처럼 주인이 한 사람이 아닌 Account가 기준을 정한다.
  서버가 만드는 데이터(Group 캘린더 등)에 Account 기본 시간대가 필요해지면 그때 Account에 따로 둔다.
- 모두 `manage_options`. 앱 비밀번호·쿠키+nonce 인증은 기존 JMAP HTTP와 같다.
- JMAP 엔드포인트(`apiUrl`·Session·upload·download)는 표준과 등록된 데이터 capability만 낸다.
- 공유(RFC 9670 Principal·ShareNotification)는 **표준이므로 JMAP**으로 간다 — 관리 API가 아니다.
- 나중에 JMAP 관리 객체가 필요해지면(예: 외부 JMAP 관리 도구 호환) 같은 저장소 위에 어댑터로 얹는다.

## 14. 구현 순서 — 가장 복잡한 경우부터 (소유자 2026-12-12)

흔한 경우(개인 Account 하나)부터 만들고 넓히지 않는다. **모든 층이 동시에 걸리는 경우를 먼저 만들고
엣지 케이스를 잡은 뒤, 단순한 경우가 그 특수형으로 접히는지 확인한다.** 확장이 미래의 모든 경우를
수용해야 하기 때문이다.

### 14.1 첫 fixture — 한 사이트에 모든 관계를 동시에

```txt
User u1 (WP author)
  A1  개인 Person Account     relation personal, 역할 "WP 역할을 따름" → user
  A2  Group Account           G = write 프리셋, + 이 User만 jmap…Destroy deny
  A3  Group Account           G = read 프리셋, Replace 목록에 A3 상한 밖 권한(무효여야 함)
  A4  다른 사람 개인 Account  G 없음, TodoList 하나만 shareWith mayRead → S
  A5  Group Actor             managers editor(C2S 발행 가능), JMAP G 없음 → Session에 없어야 함
  A7  다른 사람 개인 Account  G = read 프리셋  ∧  S = TodoList L1 하나만 shareWith mayWrite
                              (같은 Account에 G와 S 동시 — 범위가 섞이지 않아야 함)
User u4 (WP author)
  A8  Group Account           G = write 프리셋(JMAP 쓰기 가능), managers 행 없음 → C2S 발행 불가
                              (A5의 반대 방향 — 양방향 분리 증명)
User u2 (WP subscriber)
  A6  개인 Account            쓰기 관문 밖 → 읽기 되는 표준 URN 광고·isReadOnly true·업로드 403, 특수 URN(Todo) 없음
  A2  같은 Group Account      G = read → A2를 u1과 다른 모양으로 봄
User u3 (WP editor, 역할 직접 지정으로 고정)
  WP 역할을 subscriber로 내려도 Account 역할 그대로
Admin a1
  모든 역할·G를 편집하지만 자기 Session에는 자기 Account만
```

### 14.2 이 fixture가 한 번에 확인하는 것

- 같은 Account(A2)가 User마다 다른 `accountCapabilities`·`isReadOnly`로 보인다(U ⊆ A).
- C2S 권한(A5)과 JMAP 권한이 교차하지 않는다 — Session·outbox POST·JMAP `/set`·업로드 실제 호출로.
- S(A4): 공유된 TodoList만 `/get`·`/query`·`/changes`에 나오고 G가 생기지 않는다.
- **G와 S 동시(A7)**: 한 `TodoList/set`(또는 Todo 쓰기)에 L1과 다른 목록 L2의 변경을 함께 넣으면 L1만 성공,
  L2는 `forbidden`(요청 전체가 아니라 항목별). 이어서 S를 회수하면 L1 쓰기만 사라지고 G의 읽기(L1·L2 `/get`)는 남는다.
- **양방향 분리**: A5(C2S만) → outbox POST 201·Session에 없음·JMAP `accountNotFound`.
  A8(JMAP만) → JMAP `/set` 성공·업로드 201·outbox POST 거부(403)·`can_act_as()` false.
- deny 우선, Replace가 위 층을 못 넘음, WP cap 회수 즉시 반영, WP 역할 변경 시 inherit만 따라감.
- 관리자 preview가 대상 User 기준이고 관리자 자신의 권한이 새지 않는다.
- quota: A2의 `maxDiskBytes` 경계, 저장소 전체 용량 경계.
- **TodoList가 대신하지 못하는 것 — FileNode 합격 조건으로 남김**: 공유 폴더 한정 업로드(S 쓰기가 범용 업로드가
  되지 않음), 업로드 blob의 귀속(공유 범위 밖에서 못 읽음), S 사용자가 소유 Account quota를 공유 밖 용도로 소진 못 함.
  TodoList 감사는 공유 범위와 권한 계산까지만 증명한다.
- **마지막에 접힘 확인**: u2·A6처럼 관계가 하나뿐인 User의 Session이 "user = account" 단순 모델과
  같은 모양인지(Account 1개, primaryAccounts 전부 그 Account, 위임 흔적 없음) — 단순 경로를 따로 만들지
  않고 일반 경로의 특수형으로 나와야 한다.

### 14.3 순서

1. (Opus) 이 fixture와 교차 감사를 먼저 쓴다. 현재 코드에서 어느 단언이 왜 실패하는지 기록(known-positive).
2. (Codex, 브리프로) 저장(§5.3)·판정식(§5.2)·S 경로·C2S 분리(§4)를 구현해 감사를 통과시킨다.
   C2S 분리(`can_act_as()` 이동)는 별도 커밋 + Activities 감사 동반.
3. 관리 표면(§9)과 REST(§13)를 같은 fixture 위에 올리고, 브라우저로 각 User 화면을 확인한다.
4. 접힘 확인 후, 화면에서 단순한 경우는 한 줄로 접는다(층은 필요할 때만 펼침).

