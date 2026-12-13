# Brief — Files GUI 지원 범위 확대 (2026-12-14, Codex용)

읽을 것: [INTEROP-FILENODE.md](INTEROP-FILENODE.md) "커버리지 표"와 "GUI 개선 후보"(이 브리프의 출처),
[DESIGN-SERVICES-AND-ACCOUNTS.md](DESIGN-SERVICES-AND-ACCOUNTS.md) §0·§3, `gui/AGENTS.md`, `core/` FileNode·Blob 모듈.

## 왜

WordPress FileNode 서버(b7f7717)와 Stalwart가 같은 초안(draft-ietf-jmap-filenode-22)을 광고한다. 2026-12-14 wp-env E2E에서
서버는 문제없었고, 빈칸은 클라이언트 쪽이었다. **새 기능이 아니라 서버가 이미 하는 것에 UI 컨트롤을 붙이는 일**이다.
Bulwark는 UX 선례로만 본다(코드 아님).

## 원칙 (gui/AGENTS.md 그대로)

- JMAP 요청은 Rust(`core/`)가 만들고 GUI는 이름 붙은 Tauri 명령만 부른다.
- 명령 응답 모양은 `src-tauri`의 Serialize 구조체 + fixture(Rust 테스트와 `*.spec.ts`가 같은 파일을 읽음).
- 쓰기는 객체를 가진 Account로 간다. 다른 Account로 가는 쓰기는 대상 Account를 화면에 보여 준다.
- 서버 차이는 capability·응답으로 판단한다. 서버 이름으로 분기하지 않는다.

## 1. 충돌 처리에서 바이트 재전송 제거 (먼저)

**지금:** 업로드 → `FileNode/set create`에서 `alreadyExists` → 사용자가 Keep both/Replace를 고르면 `files_upload`가 파일을
처음부터 다시 읽어 다시 업로드한다(E2E에서 3 MB 재전송).

**바꿀 것:**
- 충돌로 거절된 결과(`UploadResult::Rejected` 중 `alreadyExists`)가 이미 올린 업로드 정보 — `blobId`, `size`, `mediaType`,
  NFC 이름, `parentId`, Account — 를 함께 돌려준다. GUI는 그것을 대기 항목에 보관한다.
- 새 명령(예: `files_save_uploaded`)이 그 정보로 `filenode::create_file`만 다시 부른다(`onExists` = rename/replace).
  바이트를 읽거나 올리지 않는다.
- **blob이 더는 유효하지 않으면**(서버가 `blobNotFound` 등으로 거절 — 업로드 blob 보존 기간이 지난 경우) 그때만 원본 파일을
  다시 올리는 기존 경로로 내려간다. 사용자에게는 "다시 올리는 중"이 보이게.
- 생성 확인(`FileNode/get`으로 blobId·size 확인)은 지금처럼 유지한다. 서버가 저장 blobId를 다시 매기는 경우(Stalwart)와
  그대로 두는 경우(WP, 내용 주소) 둘 다 통과해야 한다.
- 결과를 알 수 없는 경우(`UploadResult::Unknown`, 전송 실패)는 이번 범위 밖 — 중복 생성 위험이 있어 지금 동작 유지.

**테스트:** Rust 단위 테스트(모의 서버): 충돌 → 같은 blobId로 rename 재시도 시 업로드 요청 0회, replace 재시도 시 기존 노드
갱신, `blobNotFound`면 재업로드 경로. fixture 갱신.

## 2. 복사 컨트롤

- 항목 메뉴와 다중 선택에 "Copy to…". 대상 고르기는 Move의 폴더 선택기를 재사용하되, **쓰기 가능한 다른 Account의 트리도**
  후보로 보인다(My files + Shared with me 중 write 권한 있는 것). 대상 Account가 원본과 다르면 대상 이름을 표시.
- 같은 Account: `FileNode/copy`(또는 초안이 정한 방식) 한 번.
- 다른 Account: `FileNode/copy`에 `fromAccountId`. **대상 서버가 원본 blob을 받아들이는지 실측**한다 — WP는 서버 안에서
  처리(바이트 복제 없음). 거절하는 서버(blob이 대상 Account에 없다는 오류)면 `Blob/copy`(RFC 8620 §6.3)를 먼저 부르고
  다시 시도. 서버 이름이 아니라 오류로 판단.
- 폴더 복사는 하위 포함. 이름 충돌은 업로드와 같은 Keep both/Replace 흐름.
- 결과 보고는 Move의 `batch()`처럼 항목별 실패를 모아 한 번.

## 3. `mediaType`·`executable` 편집

- 상세 패널(Details)의 File 항목에 편집 가능한 Media type(형식 검사: `type/subtype`)과 Executable 토글.
  Directory에는 보이지 않는다. 읽기 전용 Account·`myRights`가 허락하지 않으면 비활성.
- `FileNode/set update` 한 번. 성공하면 상세 패널과 목록 갱신.

## 4. 측정 — Replace 실행

1–3과 별개로 E2E 목록에 넣는다. **노드 id 유지는 기준이 아니다**(2026-12-14 정정): draft-ietf-jmap-filenode-22 §3.4 —
`onExists: "replace"`는 서버가 기존 노드를 destroy하고 그 id(함께 지워진 하위 id 포함)를 응답 `destroyed`에 반드시 넣는다.
합격 기준: 기존 id가 `destroyed`에 있음, 같은 이름의 새 노드가 생김(새 id), 이전 blob 참조 해제, 목록에 하나만 보임.

## 4b. "Shared with me" 표시 규칙 (2026-12-14 결정)

**초안 근거(draft-ietf-jmap-filenode-22):**
- §3.1.2·§6: `shareWith`·`myRights`·`isSubscribed`는 Directory에만 있다. File은 부모의 권한을 따른다. **파일 단위 공유는
  없다**(Google Drive와 다름). 최상위 File은 소유자만 볼 수 있다.
- §6: 권한은 아래로 상속되고, 하위에서 더할 수는 있어도 뺄 수는 없다. 공유받은 사람은 공유된 노드까지 가는 **조상 경로
  전체를 본다** — 조상은 `mayRead: false`이고 `id`·`@type`·`name`·`parentId`·`myRights` 정도만 실제 값.
- 공유받은 노드는 소유자 Account(accountId) 안에 있다. 쓰기는 그 Account로 간다(클라이언트 원칙 "Scope is not identity").

**지금 동작이 껄끄러운 이유(2026-12-14 소유자 실측, `files-page.html` "Shared with me" 블록):**
- 항목 이름이 **내용에 따라 바뀐다**: 다른 Account가 비어 있으면 Account 이름 한 줄, 뭔가 있으면 그 최상위 노드들을 각각
  한 줄씩(최상위 **File까지** `draft` 아이콘으로 사이드바에 나온다).
- 그 Account로 들어가면 사이드바가 **재배치된다**: 현재 Account는 Shared 목록에서 빠지고(`account.id !== scope()?.accountId`),
  "Shared with me" 제목이 사라지고(`atHome()`), 메인 트리 루트가 그 Account 이름으로 바뀐다. 위치를 옮겼을 뿐인데 탐색
  구조가 움직인다.
- 경로(breadcrumb)가 없어 어디서 왔는지 안 보인다.

**모델: Google Drive의 두 구역을 그대로 빌린다.** Drive는 "공유 문서함"(남이 공유한 항목)과 "공유 드라이브"(조직 소유
저장소 전체)를 나눈다. JMAP에서도 두 경우가 다른 것이다 — 폴더 공유(`shareWith`)와 Account 전체 접근(위임·system Actor).
구분은 **접근의 종류**로 하고, 내용 개수로 하지 않는다.

**표시 규칙:**
1. **사이드바는 위치와 무관하게 고정이다.** 순서: My files(트리) → Shared with me(고정 노드) → Shared accounts(있을 때만).
   어디로 이동해도 항목이 사라지거나 자리를 바꾸지 않는다. 바뀌는 것은 강조 표시뿐.
2. **Shared with me = 폴더 공유.** 자식은 **공유 루트**: `myRights.mayRead`가 true이고 `parentId`가 null이거나 부모가
   `mayRead: false`인 Directory. 조상 체인은 `mayRead: false` 노드를 따라 내려가며 찾는다(읽을 수 없는 노드의 자식 query는
   발견 가능한 자식만 돌려준다, §6). 이름은 **폴더 이름**, 공유한 사람은 툴팁·둘째 줄. 정렬은 폴더 이름.
   "Shared with me" 자체를 누르면 Drive 공유 문서함처럼 공유 루트 전부를 평평한 목록(이름·공유한 사람·수정 시각)으로.
3. **Shared accounts = Account 전체 접근.** 최상위가 읽히는(`mayCreateTopLevelFileNode` true 또는 최상위 노드 `mayRead` true)
   Account는 My files와 같은 급의 **트리 루트**로 둔다 — 이름은 Account 이름, 비어 있어도 보인다(복사·업로드 대상).
   Account를 루트 폴더로 취급하는 것은 여기서만.
3a. **여러 루트를 동시에 펼친다.** 지금은 다른 Account에 들어가면 My files 트리가 접히고(자식이 안 보임) 그 Account만
   펼쳐지며, 그 Account의 자식(`2`)이 Account와 같은 들여쓰기로 붙는다 — 깊이가 틀렸고, 두 트리를 나란히 펼 수 없어
   Account 간 복사·이동 대상 고르기가 어렵다(2026-12-14 소유자 실측). 규칙:
   - 루트(My files, Shared with me, 각 Shared account)는 모두 깊이 0. 그 아래 폴더는 깊이 1부터 일관되게.
   - 펼침 상태는 루트별로 독립이고 **이동해도 접히지 않는다**(위치는 강조로만). 여러 루트가 동시에 펼쳐진 상태가 정상.
   - 복사·이동 대상 선택기도 같은 다중 루트 트리를 쓴다(지금의 Account `<select>` + 단일 트리 대신). 쓰기 불가 루트는
     비활성으로 보인다. 나중의 끌어 놓기(drag and drop)와 Ctrl+C/V 붙여넣기도 이 트리를 대상으로 삼는다.
3b. **증거 없이 공유 유형을 추측하지 않는다.** 폴더 공유로 분류하려면 공유 루트 판정(2번: 읽을 수 없는 조상 아래의 읽을
   수 있는 Directory)이 성립해야 하고, Account 전체 접근은 `mayCreateTopLevelFileNode` true 또는 최상위 Directory의
   `mayRead` true가 근거다. 둘 다 아니면서 뭔가 읽히는 경우(예: Stalwart에서 최상위 File이 다른 사용자에게 보이는 사례 —
   File 자체 `shareWith`인지 Account 정책인지 미확인)는 Account 이름 루트 아래에 그대로 두고 "공유 폴더"라고 부르지 않는다.
4. **File은 사이드바 항목이 되지 않는다.** 최상위 File은 해당 루트를 열었을 때 목록에만.
5. **경로 표시:** "Shared with me › e2e-copy › …", "wordpress@localhost:8884 › 2". 읽을 수 없는 조상은 경로에 넣지 않고
   Details에 "위치: home › alice › shared" 문자열로만.
6. File에는 Share 컨트롤을 두지 않는다(Bulwark는 File에 Share를 보여 서버 오류 "shareWith is only defined for Directory
   nodes"를 받는다). Directory의 Share는 `myRights.mayShare`일 때만.
7. 서버 차이는 응답으로: WordPress는 FileNode 공유가 4단계 전이라 지금은 3번(Shared accounts)만 나온다 — 지금
   `wordpress@localhost:8884`가 "Shared with me"에 있는 것은 이 규칙으로 Shared accounts로 옮겨 간다. 2번은
   Stalwart(공유 폴더 `axismundi-gui-probe`)로 먼저 확인한다.

## 5. 서버 마이너 묶음 (WordPress 플러그인, 1–4와 별도 커밋)

같은 E2E·리뷰에서 나온 작은 것들. 각 항목 독립 커밋, wp-env 감사는 UID 33:33.

1. **"Storage unverified; verification required" 오표시.** 원인 둘:
   - FileNode 감사가 임시 저장소로 검증한 뒤 백엔드 옵션은 되돌리고 `ax_jmap_blob_verified`는 되돌리지 않았다(기록의 root가
     `/tmp/axismundi-jmap/filenode-…`로 남음). 저장소 옵션을 바꾸는 모든 감사가 `ax_jmap_blob_verified`까지 원래 값으로
     복원하게(`finally`). 감사 하나로 고정: 감사 전후 세 옵션(`ax_jmap_blob_backend`·`_root`·`_verified`) 동일.
   - 검증 기록 유효 기간이 10분이라 그 뒤 Settings › Media는 정상이어도 "unverified"로 보인다(다음 사용 때 재검증되는
     정상 동작). 화면은 "마지막 검증 시각 + 다음 사용 때 다시 확인함"으로 바꾸고 **Verify now** 버튼(admin-post, nonce,
     `manage_options`, 웹 요청에서 `verify_storage` 실행)을 둔다. 실패면 실패 이유를 그대로.
2. **blob/blob2 동시 사용 거절의 위치와 오류 이름.** `includes/engine/engine.php:94`가 두 URN을 직접 안다. 레지스트리에
   "함께 쓸 수 없는 capability 쌍" 등록을 두고 blobext 모듈이 등록하게. 오류 이름은 blobext-04 원문과 대조해 맞추고
   (지금 `unknownCapability`), 근거 절을 주석에.
3. **`FileNode/query` filter `parentId: null`.** 지금 빈 목록(`isTopLevel: true`는 정상). draft-ietf-jmap-filenode-22의
   FilterCondition `parentId` 정의를 대조해 null이 최상위를 뜻하면 맞추고, 아니면 `invalidArguments`인지 빈 목록인지
   초안대로. 감사 한 줄.
4. **감사 실행 방법 기록.** blob·FileNode 감사는 웹 서버 UID(33:33)로 돌려야 하고 저장소 검증은 웹 요청에서만 통과한다
   (CLI 컨테이너의 `localhost:8884`는 Apache가 아님). `tools/wp-env/AUDITS.md`나 각 감사 머리 주석에 적는다.

하지 말 것(5): FileNode 공유·push·5,000 스캔 한도 — 별도 단계.

## 검증

- `npm --prefix gui run build`, `cargo test --manifest-path gui/src-tauri/Cargo.toml --lib`, `cargo test`(core),
  `node --test "gui/src/**/*.spec.ts"` 모두 통과.
- **개발 창은 소유자 것이다.** 닫거나 다시 띄우지 않는다. `src-tauri`·`core` 변경은 창을 다시 빌드해야 하므로, 구현이
  끝나면 보고만 하고 멈춘다 — 소유자가 창을 다시 띄우고 Opus가 CDP로 E2E 한다(WP wp-env 먼저, Stalwart 다음).
- E2E 판정은 스크린샷(프레임 강제) 뒤 `textContent`로. 가려진 창의 `innerText`는 갱신 전 내용을 돌려준다.

## 하지 말 것

- 5번 목록 밖의 서버 코드 변경(필요하면 멈추고 보고).
- 공유(`shareWith`) UI — FileNode 서버 4단계 뒤.
- 폴링·push — 별도 작업.
- 커밋은 단계(1·2·3)마다 로컬로만. 푸시 금지.
