# BRIEF: Blob 메서드는 `blob2`를 먼저 (Codex용, 클라이언트 core)

2026-12-14. 결정 소유자, 작성 Opus.

## 결정

Blob 확장 메서드(`Blob/upload`·`Blob/get`·`Blob/lookup`)를 부를 때 **대상 Account의 `accountCapabilities`에서
`urn:ietf:params:jmap:blob2`를 먼저 보고, 없으면 `urn:ietf:params:jmap:blob`(RFC 9404)를 쓴다.** 서버 이름으로 분기하지 않는다.

- FileNode 초안(draft-ietf-jmap-filenode-22 §9)의 Blob 연동은 `blob2`(draft-ietf-jmap-blobext-04) 기준이다. Stalwart는 지금
  `blob`만 광고하고, WordPress(wp-env 실측 2026-12-14)는 두 URN을 모두 광고한다.
- blobext-04 §2.1: 두 URN을 **같은 요청의 `using`에 함께 넣지 않는다**(WordPress는 함께 오면 `unknownCapability`).
- 일반 업로드·다운로드는 지금처럼 Session `uploadUrl`·`downloadUrl`. `blob2`가 있다고 GUI 업로드를 `Blob/upload`로 바꾸지 않는다.

## 할 일 (`core/src/jmap/blob.rs`)

1. capability 선택 함수 하나: `(session, accountId) -> &'static str` — Account가 `blob2`를 광고하면 `blob2`, 아니면 `blob`,
   둘 다 없으면 지금과 같은 오류. 지금 `CAPABILITY` 상수를 쓰는 곳(`account_blob`, `blob_call`의 `using`)이 이 결과를 쓴다.
   `account_blob()`이 읽는 Account capability 객체(`maxSizeBlobSet`·`maxDataSources`·`supportedTypeNames`·
   `supportedDigestAlgorithms`)도 선택된 쪽에서 읽는다.
2. `Blob/lookup`: 선택된 capability 객체의 `supportedTypeNames`에 요청한 타입(예: `FileNode`)이 있는지 확인하고, 없으면
   보내지 않고 오류. `using`에는 선택된 blob URN + 타입의 capability(`FileNode` → filenode)를 넣는다(지금 `type_capability`).
3. GUI·Tauri 명령 시그니처는 바꾸지 않는다(선택은 core 안에서). 응답 shape이 같으므로 fixture 변화 없음이 기대값 —
   바뀌면 보고.

## 테스트

- Session 픽스처 3종: `blob`만(Stalwart형) → `using`에 `blob`만, `blob2`만 → `blob2`만, 둘 다(WordPress형) → `blob2`만.
  어느 경우에도 두 URN이 함께 가지 않음.
- `supportedTypeNames`에 `FileNode` 없는 쪽이 선택되면 lookup을 보내지 않음.
- 기존 `blob.rs` 테스트 유지. `cargo test`(core, gui/src-tauri) 통과.

## 검증 (가능하면)

wp-env 연결에서 Files의 "Used in"(Blob/lookup)과 Keep both·Replace(업로드 blob 재사용)가 그대로 동작하는지. 개발 창은 소유자
것이므로 재빌드 전에 소유자에게 묻는다.

## 하지 말 것

- 업로드·다운로드 경로 변경, blobext의 새 메서드(변환·아카이브 등) 도입, 서버 코드 변경.
