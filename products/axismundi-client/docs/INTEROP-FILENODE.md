# JMAP FileNode — 기준 초안과 Stalwart 실측

2026-11-28. Files 앱 착수 전 기록. 코드 주석·문서의 출처 표기는 아래 "기준"을 쓴다.

## 기준

```txt
문서     draft-ietf-jmap-filenode-22 "JMAP File Storage extension" (2026-11-18, B. Gondwana).  Active I-D, jmap WG,
         Standards Track 의도, "Updates: 8620 (if approved)".  **RFC 번호 없음** — 주석에는 RFC 번호 대신
         `draft-ietf-jmap-filenode-22 §x.y` 로 적고, RFC 가 나오면 번호로 일괄 바꾼다(지어낸 번호 금지)
capability  urn:ietf:params:jmap:filenode.  Session capabilities 값은 MUST 빈 객체, 실제 값은 accountCapabilities
메서드   FileNode/get(fetchParents) · /changes · /set(onDestroyRemoveChildren · onExists · compareCaseInsensitively) ·
         /copy · /query(depth) · /queryChanges.  Direct HTTP PUT/PATCH(webWriteUrlTemplate, If-Match MUST) · Blob/convert
         archive·extract 확장 · Blob/lookup(RFC 9404) 참조
객체     공통 @type(immutable) · id · parentId · name(NFC, 형제 간 유일) · created · modified · accessed · changed(server-set)
         Directory: isSubscribed · myRights(FileNodeRights) · shareWith · role(root·home·temp·trash·documents·…)
         File: blobId(생성 시 필수, 갱신=내용 교체) · size · mediaType(기본 application/octet-stream) · executable
         SymLink: target.  다른 타입의 속성은 null 이 아니라 생략
정렬     §3.6.2 "Servers MUST support 'id' and 'name'" + tree · nodeType · 속성명
삭제     자식 있으면 nodeHasChildren(onDestroyRemoveChildren 로 하위 전체).  role 있는 Directory 는 삭제·이름변경·이동
         forbidden.  trash 는 role 하나일 뿐 자동 생성 규정 없음
```

## 인용하는 다른 문서 (2026-11-28 확인)

```txt
JMAP Sharing     RFC 9670 (2024-11).  filenode-00(2024-11-22)은 아직 draft-ietf-jmap-sharing-09 로 적었지만 -22 는 RFC 9670
Quotas           RFC 9425.   Contacts  RFC 9610.   Metadata  draft-ietf-jmap-metadata-05(초안)
Blob 관리        -22 는 [JMAP-BLOBEXT] = draft-ietf-jmap-blobext-04 를 인용한다 — **RFC 9404 를 대체할 후속 초안**,
                 capability 가 urn:ietf:params:jmap:blob2 (RFC 9404 는 urn:ietf:params:jmap:blob).  Blob/get·Blob/lookup 도
                 새 capability 아래 다시 정의하고, 한 요청의 using 에 blob 과 blob2 를 함께 넣으면 안 된다.
                 Stalwart 는 blob 만 광고 → 우리 코드는 RFC 9404 경로(blob)로 쓰고 주석도 RFC 9404.  blob2·Blob/convert 는
                 서버가 blob2 를 광고할 때 별도 작업
```

## Stalwart 1.1.0 실측 (admin Account b, 시험 폴더 생성 후 삭제 — 남은 노드 0)

```txt
capability      Session 값 {} (MUST 지킴).  Account 값: maxFileNodeDepth 64 · maxSizeFileNodeName 255 ·
                forbiddenNameChars "/<>:\"\\|?*" · supportedNodeTypes Directory/File/SymLink · mayCreateTopLevelFileNode ·
                caseInsensitiveNames false · webTrashUrl/webUrlTemplate/webWriteUrlTemplate 모두 null
                + 초안에 없는 forbiddenNodeNames(. .. CON PRN AUX NUL COM0-9 LPT0-9 — Windows 예약 이름, 벤더 확장)
정렬            fileNodeQuerySortOptions 에 "id" 없음, sort id → unsupportedSort.  §3.6.2 MUST 위반(Stalwart 쪽 문제).
                name·tree·size 는 됨.  tree: 이름순 + 디렉터리 바로 뒤에 그 자식
초기 상태       새 Account 에 노드 0 — root·home·trash role 디렉터리를 만들지 않는다(휴지통 없음)
Quota/get       list 비어 있음 — 이 서버는 Quota 를 내주지 않는다(용량 표시 불가가 정상 상태)
생성            @type 으로 받음(type 아님).  같은 요청 안 "#dir" 생성 참조 됨.  created 응답에 blobId 가 없다
blobId 바뀜     업로드 blobId(e…) ≠ 저장된 File 의 blobId(c…) — 서버가 첨부 시 다시 매긴다.  Blob/lookup 은 저장된
                blobId 로만 매칭(업로드 id 로는 FileNode [] ).  → 생성 뒤 FileNode/get 으로 blobId 를 다시 읽어야 한다
mediaType       생성 때 안 주면 application/octet-stream — 업로드 Content-Type 을 물려받지 않는다.  클라이언트가 명시
이름 충돌       기본 alreadyExists + existingId.  onExists "rename" → "a (2).txt"
이동            update parentId 로 됨(changed 갱신)
삭제            자식 있으면 nodeHasChildren("Cannot delete non-empty folder."), onDestroyRemoveChildren 로 하위까지 destroyed
myRights        Directory 에 초안의 6개 + maySetMetadata(JMAP Metadata 확장)
다운로드        downloadUrl 로 내용 그대로
changes         생성·이동이 created/updated 로 잡힘
```

## Files 앱에 주는 결론

2026-11-28 재검증: admin의 `isTopLevel: true` 조회, 임시 폴더 내 업로드 → 저장된 노드 재조회 →
폴더 목록 → 다운로드 바이트 일치까지 통과했다. 업로드와 저장 blobId는 달랐다. 임시 폴더는 하위 포함 삭제했고
admin 할당량 설정은 변경하지 않았다. `Quota/get`은 `ids: null`로 호출해도 빈 목록이었다.

- 이름 검증은 capability 로: forbiddenNameChars·maxSizeFileNodeName·(있으면) forbiddenNodeNames, 형제 간 유일은 서버
  alreadyExists 를 받아 onExists 선택("rename" 제안)으로.
- 업로드 = uploadUrl → FileNode/set create(mediaType 명시) → FileNode/get 으로 blobId·size 확정. 업로드 blobId 를 저장
  blobId 로 착각하지 않는다(첨부 원장·Blob/lookup 은 저장 blobId 기준).
- 휴지통은 role "trash" 디렉터리가 있을 때만. 없으면 삭제는 영구 — 확인 UI 필요(Stalwart 는 없음).
- 용량은 Quota/get 이 값을 줄 때만 표시. Stalwart 는 빈 목록.
- 정렬 기본은 nodeType + name(서버가 지원할 때), "id" 는 Stalwart 가 거절하므로 쓰지 않는다.
- 사용처(Blob/lookup)는 확인한 타입 범위 안에서만 "없음"이라고 말한다. 2026-11-28 실측(admin): blob capability 의
  supportedTypeNames 에 FileNode 가 없어 `files_usage` 는 Email 만 묻는다(types ["Email"]). 같은 바이트를 두 번
  올린 WordPress.webp·WordPress (2).webp 의 저장 blobId 가 서로 달랐다 — 노드마다 다시 매기므로 blobId 로 같은 내용의
  다른 파일을 찾을 수 없다. 상세 패널은 "Not attached to any email · Checked: Mail" 로 범위를 함께 적는다.
- `FileNode/query` 응답에 total 이 없다(calculateTotal 미요청 시 null). 페이지 끝은 응답 limit(서버가 줄였으면 그 값)보다
  짧은 페이지로 판정한다(files_list 가 limit 을 돌려준다).

## 커버리지 표 — 서버 지원 × 클라이언트 UI (2026-12-13)

기능은 프로토콜이 정하고 서버가 capability·메서드로 광고한다. GUI 개선은 새 기능이 아니라 **서버가 이미 하는 것 중
어디까지 UI 컨트롤을 붙이느냐**(클라이언트 지원 범위 확대)다. Bulwark는 기능 출처가 아니라 같은 프로토콜 위 UX·정보
구조 선례로 본다(코드가 아니라 동작을 참고). GUI 개선 브리프는 이 표의 빈칸을 채우는 것으로 쓴다.

WP 서버 = `axismundi-jmap` + `axismundi-jmap-filenode` 3단계(b7f7717, local/development opt-in 미리보기).

| FileNode 기능 | WP 서버 | Stalwart 1.1.0 | 클라이언트 UI (WP 대상, 2026-12-14 실측) |
|---|---|---|---|
| 업로드·폴더 생성·목록·다운로드 | ✓ | ✓ | ✓ 다운로드 바이트 SHA-256 = blobId |
| 이동·이름변경 | ✓ | ✓ | ✓ 목록·트리 즉시 갱신 |
| 하위 포함 삭제(`onDestroyRemoveChildren`) | ✓ | ✓ | ✓ 확인 대화상자, 하위 파일까지 삭제 |
| 이름 충돌 → Keep both(`onExists: "rename"`) | ✓ | rename 확인 | ✓ `… (2).png`, 같은 blob 참조 |
| 이름 충돌 → Replace(`onExists: "replace"`) | ✓ | 미측정 | 버튼 표시만 확인, 실행 결과 미검증 |
| 같은 Account 복사 / 다른 Account 복사 | ✓ (blob 바이트 복제 없음) | 미측정 | 컨트롤 없음 |
| `mediaType` 수정·`executable` | ✓ | 미측정 | 컨트롤 없음 |
| 정렬 `id` | ✓ (초안 MUST) | ✗ (unsupportedSort) | 쓰지 않음 |
| 사용처(Blob/lookup `FileNode`) | ✓ | ✗ (Email만) | 서버 응답 확인(삭제 후 참조 해제 포함), 상세 패널 표시는 미확인 |
| 공유(`shareWith`·`myRights`) | 4단계 | ✓ | Shared with me 읽기만 |
| push(StateChange·EventSource) | ✗ (core 후속) | ✓ | 자기 쓰기는 응답 직후 재조회, 다른 경로 변경은 수동 Refresh |

### 2026-12-14 wp-env E2E (로컬 fs) — 기록

- 환경: wp-env, blob 백엔드 fs 기본 경로(`uploads/axismundi-jmap/blobs`, 검증 모드 `static-denied`), FileNode opt-in
  미리보기, 개발 창 tester Account(`a2`). **R2는 미검증**(같은 시나리오를 백엔드만 바꿔 다시 돌린다).
- 끝난 뒤 시험 노드 전부 삭제(FileNode 0개). 남은 blob은 참조 0이라 24시간 유예 후 만료.
- 측정 주의: 개발 창이 다른 창 뒤에 있으면 렌더링이 멈춰 `innerText`가 갱신 전 내용을 돌려준다. "생성 후 목록이 안
  뜬다"는 첫 판정은 이 착시였다 — 클라이언트는 `mutate()`·`batch()` 뒤 `refresh()`로 이미 재조회한다(push 무관).
  판정은 `textContent`나 스크린샷(프레임 강제) 뒤에 한다.
- 검증 경로 주의: 저장소 검증(정적 URL 차단 확인)은 웹 요청에서 돌아야 한다. CLI 컨테이너의 `wp eval`에서는
  `localhost:8884`가 Apache가 아니라 "could not reach the static URL"로 실패한다.

### GUI 개선 후보 (우선순위 순)

1. **충돌 처리에서 바이트 재전송 제거.** Keep both·Replace가 3 MB를 처음부터 다시 올렸다. 충돌은 업로드가 끝난 뒤
   `FileNode/set` 단계에서 나므로 그 blobId로 `set`만 재시도하면 된다(WP는 내용 주소라 같은 id가 유효, Stalwart도
   업로드 blob은 일정 시간 유효 — 만료됐으면 그때만 다시 올린다).
2. 복사 컨트롤(같은 Account·다른 Account). 서버는 지원.
3. `mediaType`·`executable` 편집.
4. Replace 실행 결과 실측.
