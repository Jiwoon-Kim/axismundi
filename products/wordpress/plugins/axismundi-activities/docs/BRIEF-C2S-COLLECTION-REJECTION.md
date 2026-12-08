# BRIEF: C2S 로 서버 관리 컬렉션을 바꾸려는 요청 명시적 거절

상태: 확정(2026-12-08 소유자), **보류** — 클라이언트가 Create·Delete(Collection)를 다룰 때 함께 본다(2026-12-08 소유자). 그 전엔 범위 밖.

## 왜

컬렉션 레지스트리(role 포함)가 생겼으니, C2S 로 그 컬렉션 자체를 고치거나 지우거나 멤버를 넣고 빼려는 요청에 **이유 있는 거절**을 돌려준다.
지금은 우연히만 실패한다. `Update`·`Delete` 는 전부 로컬 객체 처리로 가서(`c2s-outbox.php` 87행 부근) 컬렉션 IRI 를 "모르는 객체"로 거절한다.
`Add`·`Remove` 는 moderators·featured 로만 가는데, 다른 target 일 때 응답은 아직 측정하지 않았다.

myRights 같은 권한 광고(FEP 후보)는 별개다. 이 브리프는 광고가 없어도 서버가 지켜야 하는 경계만 다룬다. 나중에 권한 광고를 하면 이 규칙이 그 값의 근거가 된다.

## 먼저 측정 (구현 전 보고)

wp-env 에서 로그인한 C2S 세션으로 아래를 보내 지금 응답(상태 코드·에러 코드·원장 기록 여부)을 표로:
- `Update`·`Delete`, object = 자기 inbox·outbox·followers IRI, 공유 inbox IRI, 남의 글 likes IRI.
- `Add`·`Remove`, target = 자기 inbox·outbox·followers, 공유 inbox, 글 likes, (정상 대조) featured·moderators.

## 규칙

1. 대상 IRI 가 레지스트리 컬렉션으로 해석되면(`Axismundi_Act_Collections::resolve` 계열, 정식 `/collections/{uuid}`·별칭 둘 다)
   **로컬 객체 처리에 들어가기 전에** 거절한다. Activity 원장·delivery 에 아무것도 기록하지 않는다. Idempotency 영수증도 남기지 않는다.
2. `Update`/`Delete` 대상이 role 있는 컬렉션(inbox·shared_inbox·outbox·followers·following·liked·sent·featured·moderators·replies·likes·shares)
   → **403**, 에러 코드 예 `ax_c2s_collection_managed`, 메시지 "This collection is managed by the server."(영문 고정, 번역 아님).
3. `Add`/`Remove` 의 target 이 서버가 멤버십을 관리하는 컬렉션 → 같은 403. **featured·moderators 는 지금 동작 유지**(이미 C2S 로 관리하는 컬렉션).
4. 남의 컬렉션은 role 과 상관없이 지금 권한 거절 규칙 그대로(존재 은닉이 필요하면 404 유지). 403 "서버 관리"는 **요청자가 볼 수 있는 컬렉션**에만.
5. role 없는 사용자 컬렉션(아직 없음)은 생성 기능을 만들 때 허용 규칙을 따로 정한다 — 지금은 같은 403.

## 확인

- 측정 표의 각 경우가 새 규칙의 코드로 바뀌고, 원장 행 수·delivery 행 수 변화 0.
- featured·moderators Add/Remove 기존 감사 그대로 통과.
- 정식 uuid IRI 와 별칭 IRI 둘 다 같은 거절.
- known-positive: 레지스트리 판정을 끄면 감사가 실패.

## 범위 밖

- myRights/권한 광고(FEP), 사용자 컬렉션 생성.
