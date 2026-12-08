# BRIEF: 공유 inbox `first`·`next` 를 정식 페이지 IRI 로

상태: 구현·배포됨(2026-12-09). Activities 0.3.1-dev.1 = `5be4d71`, 감사 23건 통과, staging 배포.
staging 확인: proxy 로 루트→1·2·3쪽 200·id 일치, tester 클라이언트 Shared inbox 60개(3쪽) 열림, Like 원장 기록(id 1179).
남음: Undo 확인, 500↔502 차이 기록, wp.org 0.3.1 정식 릴리스(SVN).

## 왜

클라이언트 Store 심사용 tester(@test)로 Shared inbox 를 열면 "ActivityPub proxy: HTTP 500".
staging 에서 서버 함수를 직접 불러 재현했다(2026-12-09):

```txt
루트 first   …/collections/20b584d1-…?page=1&cursor=s5654
그 IRI 의 응답 id   …/collections/20b584d1-…?page=1&cursor=s5654-5523-cdf8e44a98c152d1e614f539df3e15c2
OP proxy     요청 IRI ≠ 응답 id → ax_op_proxy_invalid, 502
```

공유 inbox 는 링크로 **짧은 커서**(`s<upper>`)를 내보내고, 그 링크를 GET 하면 **정식 페이지 id**
(양쪽 경계 + HMAC, `page_id()`)를 돌려준다. 브라우저·curl 은 상관없이 읽어서 지금까지 감사에 안 걸렸다.

- 고칠 곳은 **Activities 의 공유 inbox 페이지 생성부**(`includes/shared-inbox.php`: `first()` 149행,
  `page()` 의 `next_cursor` 193·201·206행). 정식 id 는 이미 `page_id( $upper, $lower )` 가 만든다.
- OP proxy 의 id 일치 검사는 **그대로 둔다**. 그것은 불일치를 발견한 쪽이지 원인이 아니다.

## 완료 기준

1. 공유 inbox 루트의 `first` 는 양쪽 경계와 HMAC 이 포함된 **정식 페이지 IRI** 다. 페이지의 `next` 도 같은 규칙.
2. `first` 와 `next` 를 각각 GET 하면 **요청 IRI 와 응답 `id` 가 바이트 단위로 같다**.
   기존 짧은 링크(`cursor=s<upper>`)는 이미 받아 둔 클라이언트를 위해 계속 읽힌다(응답 id 는 정식 IRI).
3. 감사: 루트 → first → next 몇 쪽을 따라가며 2 를 확인. known-positive 로 수정 전 코드에서 같은 감사가 실패하는 것을 먼저 본다.
4. staging(Opus): `tester` 로 클라이언트에서 Shared inbox 열기 → 다음 페이지 → Like → Undo.
   서버 수정만으로 통과하면 MSIX 는 다시 빌드하지 않는다.

## 범위

- Outbox · Following 등 다른 컬렉션은 **같은 불일치가 재현되는지만 확인**한다. 재현되지 않으면 이번 변경에 넣지 않는다.
- 클라이언트 화면은 "HTTP 500", proxy 는 502 — 어디서 숫자가 바뀌는지는 **별도로 기록만** 한다(이번 범위 밖).
- 버전: Activities 0.3.1(패치). 다른 플러그인 최소 버전 가드는 바뀌지 않는다.
