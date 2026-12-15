# BRIEF: accountId를 Actor UUID 기반으로 · EventSource 사용자당 슬롯 (Codex용)

2026-12-15. 결정 소유자, 작성 Opus. 선행: `feba8c2`(제출 준비 검토표 `SUBMISSION-READINESS-REVIEW.md`). **제출 전 작업.**

## 0. 결정 (다시 묻지 말 것)

1. **accountId = Actor UUID 기반.** 지금 `'a' . <Actor identity 행 번호>`(`accounts.php:34`)는 저장소 행 키라서, Actor URI(UUID)는 그대로인데
   행 번호가 바뀌는 가져오기·병합·부분 복원에서 Account와 Actor가 어긋난다. Account는 Actor와 수명주기를 같이하므로 Actor의 실제
   정체성(UUID)에서 파생한다. 서수 노출도 없어진다.
   - 형식: `a` + 하이픈 뺀 소문자 UUID 32자(Todo `T`/`L`, Principal `P` + compact UUID 관례와 같게). RFC 8620 §1.2 Id 규칙
     (1–255자, URL-safe base64 알파벳) 안. 다른 형식이 낫다고 판단되면 근거와 함께 제안.
   - **불투명 id로 문서화**(클라이언트가 파싱하지 않음).
2. **EventSource 슬롯: 사용자당 1개 + 사이트 전체 상한.** 지금 `GET_LOCK` 키가 사이트 단위라 두 번째 사용자·기기는 503을 받는다.
   - 같은 사용자의 두 번째 스트림은 503 + `Retry-After`(지금과 같음).
   - 사이트 전체 동시 스트림 상한은 필터로 조정 가능한 작은 기본값(예: 4). 상한 초과도 503 + `Retry-After`.
   - 실제 값은 스테이징 측정으로 정한다(측정은 소유자 승인 뒤, 이 브리프 범위 아님).
3. 지금은 사용자가 우리뿐이다(wp-env·스테이징). 공개 전이라 하위 호환 별칭은 **만들지 않는다** — 옛 `a<숫자>`는 마이그레이션으로
   한 번에 바꾸고 끝낸다.

## 1. accountId 이전

검토표의 목록을 빠짐없이 옮긴다. Session 투영만 바꾸지 말 것.
- Account 바인딩 조회(`account_actor`, `account_id_for_actor`, `resolve_account_actor`), Blob 라우트 패턴(`upload/{accountId}`,
  `download/{accountId}/…`).
- 저장된 참조: Account 정책·한도(`ax_jmap_accounts`·`ax_jmap_account_capabilities`), 위임(delegates), Blob 업로드·권한 행,
  Todo account·Principal 매핑, **FileNode 테이블**(`axismundi-jmap-filenode`), 저장된 primary Account 설정.
- DB 버전 올리고 마이그레이션 1회. 재실행 안전(이미 새 형식이면 건너뜀), 중간 실패 시 원래 상태로.
- 클라이언트: 저장된 accountId(캐시 키·선택 상태)는 Session을 다시 받으면 새 id로 갈아끼워진다 — 클라이언트 코드 변경이 필요한지
  조사만 하고 보고(GUI는 Opus).

## 2. EventSource 슬롯

- `rest_pre_serve_request` 안의 단일 `GET_LOCK`을 사용자 슬롯 + 사이트 상한으로. MySQL `GET_LOCK`으로 상한 N을 구현할 때는
  슬롯 번호 0..N-1을 차례로 `GET_LOCK(…, 0)` 시도하는 방식 등, 락이 연결 종료(`finally`·연결 끊김)에서 반드시 풀리게.
- 감사: 같은 사용자 두 번째 스트림 503, 다른 사용자 동시 스트림 성공, 상한 초과 503, 종료 뒤 슬롯 반환.

구현의 사이트 상한은 `axismundi_jmap_event_source_site_limit` 필터로 조정한다(기본 4, 범위 1–32).
한 사이트의 모든 요청에 같은 값을 적용한다. 후속 opt-in 구현에서 슬롯 초과 응답은
`200`과 `retry:` 지시자로 변경했다.

## 3. 감사·보고

- JMAP 전체 감사(Session·Runtime·Todo·Blob·EventSource) + FileNode 감사 통과. 마이그레이션 전후로 같은 Account가 같은 Actor를
  가리키는지 대조.
- 감사가 실제 R2 버킷에 쓰는 S3 감사는 **돌리지 말 것**(소유자 승인 항목).
- 클라이언트 영향 조사 결과, 로컬 커밋만.
