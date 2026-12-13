# Brief — WordPress JMAP FileNode 서버 (2026-12-13, Codex용)

읽을 것: `products/axismundi-client/docs/INTEROP-FILENODE.md`(기준 초안·Stalwart 실측 — 이 브리프의 벤치마크),
[BLOB-STORE.md](BLOB-STORE.md), [DESIGN-ACCOUNT-ENTITLEMENTS.md](DESIGN-ACCOUNT-ENTITLEMENTS.md) §4·§5.2a·§6,
[TODO-POC.md](TODO-POC.md)(공유 경로 선례), `products/axismundi-client/docs/DESIGN-SERVICES-AND-ACCOUNTS.md` §3,
`products/wordpress/AGENTS.md`.

## 왜

클라이언트 Files는 Stalwart에서 동작하고 "My files / Shared with me"(2a46071)와 Session 새로고침(3920b8e)까지 됐다.
같은 화면이 WordPress JMAP에서도 돌게 서버 쪽 FileNode를 새로 짓는다. Contacts·Calendar보다 먼저인 클린 빌드의 첫
서비스다(소유자 2026-12-13). Stalwart를 벤치마크하되, 초안 MUST를 Stalwart가 어기는 곳은 초안을 따른다.

## 배치 결정 — blob은 core, FileNode는 별도 플러그인

- **Blob 관리 확장은 `axismundi-jmap` core 모듈**(`modules/blobext/` 등). 근거: blob은 Account 수준이고 타입을 가로지른다
  (Blob/lookup은 Email·FileNode·ContactCard … 어디서 참조되는지 묻는다). 바이트 저장소·업로드·참조 테이블(`ax_jmap_blobs`,
  `_uploads`, `_refs`)도 이미 core가 소유한다. 데이터 타입 모듈은 **lookup 해석기와 참조 기록만 등록**한다.
- **capability.** filenode-22는 `draft-ietf-jmap-blobext`(capability `urn:ietf:params:jmap:blob2`)를 인용한다. 클라이언트는
  지금 RFC 9404(`urn:ietf:params:jmap:blob`)만 말한다(Stalwart가 그것만 광고). **엔진 하나에 capability 둘을 등록**한다 —
  `blob2`(초안 기준)와 `blob`(RFC 9404 호환). 한 요청의 `using`에 둘을 함께 넣으면 거절(초안 규정). 메서드 의미 차이는
  초안과 RFC를 대조해 표로 남긴다. 코드 주석 출처는 `draft-ietf-jmap-blobext-04 §x`, `RFC 9404 §x`.
- **FileNode는 새 플러그인 `axismundi-jmap-filenode`**(설계 §0의 이름). `axismundi-jmap`에 의존하고 없으면 fail closed.
  capability `urn:ietf:params:jmap:filenode`, 메서드, FileNode 테이블, blob 참조 등록, lookup 해석기를 소유한다.
  Todo PoC처럼 `axismundi-jmap/modules/` 안에 두지 않는다 — 출시 단위가 다르다.
- **WP Media Library와 섞지 않는다.** attachment를 만들지도 읽지도 않는다. AP uploadMedia도 아니다(업로드 3영역 분리).

## 기준

`draft-ietf-jmap-filenode-22`(RFC 번호 없음 — 주석은 초안 절 번호로), RFC 8620, RFC 9670(공유), RFC 9425(Quota, 후속).
객체·메서드·정렬·삭제 규칙은 INTEROP-FILENODE.md "기준" 표 그대로. 특히:

- 정렬 `id`·`name` **MUST**(Stalwart는 `id` 거절 — 우리는 지원), `tree`·`nodeType`·`size`도.
- 이름 NFC, 형제 간 유일(`alreadyExists`+`existingId`, `onExists: "rename"` → `a (2).txt`), `forbiddenNameChars`·
  `maxSizeFileNodeName`·`maxFileNodeDepth`를 accountCapabilities에 광고.
- 자식 있는 삭제 `nodeHasChildren`, `onDestroyRemoveChildren`. role 있는 Directory는 삭제·이름변경·이동 forbidden.
- `@type`은 immutable, 다른 타입의 속성은 생략(null 아님). `created`·`modified`·`changed` server-set.
- File 생성 시 `blobId` 필수 — 우리 blobId는 내용 해시라 업로드 id가 곧 저장 id다(Stalwart는 다시 매김 — 둘 다 허용).
  `mediaType` 미지정이면 `application/octet-stream`.
- 메서드: `FileNode/get`(fetchParents), `/changes`, `/query`(depth, filter), `/queryChanges`, `/set`, `/copy`.
  Direct HTTP PUT(`webWriteUrlTemplate`)과 `Blob/convert`는 후속 — 광고하지 않는다(null).
- role 디렉터리 자동 생성 안 함(Stalwart와 같음). trash role은 후속.

## Account와 권한 — 복잡한 경우부터

- FileNode Account = JMAP Account(`a<identity id>`). `isPersonal`은 `actor_author`에서(BRIEF-ACTOR-AUTHOR-SESSION).
- **처음부터 공유를 포함한다.** Directory `shareWith`/`myRights`(RFC 9670) — 공유받은 사용자의 Session에 그 Account가
  `isPersonal:false`로, accountCapabilities에는 **filenode만** 나온다(설계 §5.2a·282행). Todo PoC의 S 경로를 그대로 쓴다.
  최상위 생성은 `mayCreateTopLevelFileNode`로 — 공유받은 사람에게는 false.
- 역할 권한(L1~L3)은 아직 미구현이다. 지금 접근 판정(작성자 + 객체 공유)을 쓰고, 메서드 실행 지점마다 동작 이름
  (`jmapFileNodeGet/Create/Update/Destroy/Copy`, `fileNodeShare`)으로 한 곳을 거치게 해 두어 나중에 L1~L3이 끼어들 자리를
  만든다.
- 저장 용량(Quota)은 후속. 광고하지 않으면 클라이언트는 "용량 정보 없음"을 정상으로 보인다.

## 단계 — 단계마다 커밋

1. **blob 엔진 + `blob2`/`blob` capability**(core). Blob/upload(inline·range 조합, `maxDataSources`·`maxSizeBlobSet`),
   Blob/get(range·digest), Blob/lookup(등록된 타입 해석기만, 확인 범위 밖은 "모름"). 기존 uploadUrl/downloadUrl 유지.
2. **`axismundi-jmap-filenode` 골격** — capability·스키마(트리, 형제 이름 유일 인덱스, state 카운터)·get/query/changes.
3. **set/copy** — 생성·이동·이름변경·삭제 규칙, blob 참조 기록(`_refs`)과 Blob/lookup 해석기.
4. **공유** — `shareWith`·`myRights`, 공유 Account의 Session 노출, 회수 시 Session에서 빠짐(`state` 변화 실측해 기록 —
   클라이언트 자동 갱신 2단계가 쓴다).

## 감사

### Blob 1단계 진행 상태

공통 바이트 계층(`modules/blobext/bytes.php`)은 저장소·Actor를 호출하지 않는다. 읽기의
범위 절단과 생성 소스의 엄격한 범위 검사, UTF-8/base64, 선택 범위 SHA-256, 조합 한도를
테스트한다. 아직 런타임이나 Session에 등록하지 않았다.

| 동작 | RFC 9404 | blobext-04 |
|---|---|---|
| 만들기 | Blob/upload, 생성만 | Blob/set, 생성과 만료 갱신·삭제, 같은 호출 내 생성 의존성 순서 처리 |
| 소스/결과 검증 | 인라인 인코딩, 원본 범위 | 인코딩·범위에 더해 크기와 digest 확인, 누락 원본은 blobNotFound |
| 읽기 | Blob/get, 선택 범위에 대한 표현과 digest | 같은 바이트 규칙을 공유. 응답 크기 제한도 적용 |
| 계정·객체 참조 | Blob/lookup은 읽을 수 있는 객체만 | 같은 경계 유지. 참조가 남은 blob 삭제 거절 |

1단계 구현: 저장소 범위 읽기, schema 6의 pending 확정·정리, Blob 메서드 및 Session
등록. 두 capability를 한 요청에서 함께 쓸 수 없다. lookup 해석기는 아직 없으며
FileNode에서 처음 등록한다. S3 장애·범위 감사는 모의 프로바이더로 실행하며, 실제
R2 검증과 FileNode 플러그인은 후속 작업이다.

### 1단계에 더할 것 — 고아 객체 복구 (2026-12-13)

**책임은 JMAP 코어 저장소**(`blob-store.php`·`blob-s3.php`)다. FileNode나 `blob2` 메서드에 두지 않는다. WordPress
미디어 업로드는 임시 파일·실패 처리 정도만 참고하고 attachment 수명 모델(참조와 무관하게 남음)은 가져오지 않는다.

- 문제: 원격(R2) PUT 성공 후 DB 행 삽입이 실패하면 행이 없어 만료 cron이 객체를 모른다(BLOB-STORE.md "고아 객체").
- 방법: **PUT 전에 `pending` 행을 먼저 쓰고, PUT 성공 후 확정**한다. 실패하면 pending 행이 남고 기존 만료 경로가 그 행으로
  객체를 지운다(새 sweep 경로를 만들지 않는다). 파일 백엔드도 같은 상태 기계를 쓴다.
- pending은 **확정 전에는 보이지 않는다** — 다운로드·Blob/get·참조 생성·중복 제거(같은 내용 해시 재사용) 대상에서 제외.
- 정리는 **기존 blob별 named lock 안에서** 활성(확정·미만료) 업로드 행과 참조가 없는지 다시 확인한 뒤에만 바이트를
  지운다. 내용 주소라 같은 바이트를 다른 사람이 재업로드하는 중일 수 있다 — 그 정상 객체를 지우면 안 된다.
- pending의 유예는 업로드 한 번이 끝날 시간보다 넉넉하게(기본 만료와 같은 규칙이면 충분, 값은 문서에 적는다).
- R2 ListObjects 대조 sweep은 사고 복구용 도구로만 후속(상시 경로 아님).

**합격선(장애 주입 감사, fs와 S3 각각):** PUT 성공 직후 DB 확정을 강제로 실패시킨다 → 그 blobId는 다운로드·참조
불가 → 정리 실행 → 고아 객체만 사라지고, **같은 바이트로 이미 확정·참조된 blob과 다른 blob은 보존**된다. 확정과 정리가
겹치는 경합(정리 중 같은 바이트 재업로드)도 한 경우 넣는다. FileNode E2E는 정상 수명주기, 이 감사는 실패 경로를 따로 본다.

- fixture: A(작성자)의 트리, 폴더 P를 B에 `mayRead`, C에 `mayWrite`로 공유.
- B: Session에 A의 Account가 `isPersonal:false`·filenode만, P 하위 읽기 성공·쓰기 `forbidden`, 최상위 생성 불가.
- C: P 안 생성·이름변경 성공, P 밖 접근 불가. 회수 → 두 사람 Session에서 빠짐.
- 이름 충돌 `alreadyExists`/`rename`, `nodeHasChildren`, `onDestroyRemoveChildren`, 정렬 `id` 지원, 깊이·이름 상한.
- Blob/lookup: File의 blobId로 FileNode id가 나온다. `using`에 `blob`과 `blob2` 동시 → 거절.
- 다운로드 바이트 일치. Media Library attachment 수 불변.
- **클라이언트 E2E는 Opus가 한다**: 개발 창 Files를 wp-env 서버에 붙여 업로드·폴더·이동·삭제·Shared with me·새로고침.

## 하지 말 것

- 클라이언트 코드 변경(`blob2` 경로 추가는 별도 클라이언트 브리프).
- Media Library·attachment·uploadMedia 연결.
- 역할 권한(L1~L3)·Quota 구현.
- designbusan 스테이징 쓰기.
