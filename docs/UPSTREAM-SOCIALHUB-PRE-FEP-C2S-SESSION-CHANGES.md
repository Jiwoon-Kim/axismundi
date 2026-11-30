# Pre-FEP C2S Session — 게시 이후 바뀐 결정

게시본: [UPSTREAM-SOCIALHUB-PRE-FEP-C2S-SESSION.md](UPSTREAM-SOCIALHUB-PRE-FEP-C2S-SESSION.md)
(SocialHub 2026-11-13 게시, post 31661, 되읽기 바이트 일치).

## 이 문서의 규칙

- **게시본은 고치지 않는다.** 그 파일은 "실제로 게시한 글"의 기록이고, 외부 글은 초안↔게시본을
  `tools/validators/verify_upstream_comment.py` 로 대조한다. 본문을 고치면 그 기록이 사라진다.
- 게시 이후의 결정은 여기에 쌓는다. 항목마다 **게시본이 말한 것 / 지금 / 근거**를 적는다.
- 정식 FEP 는 게시본을 다듬지 않고 **새로 쓴다** — 0.2.0 id 전환과 클라이언트 읽기 슬라이스가 실제로 돈 뒤,
  이 문서와 구현을 입력으로. 스레드에 중간 답글을 달지는 그때 정한다(외부 게시라 초안·검증 절차를 거친다).
- 구현 상태는 사실대로 적는다: "설계 확정" · "wp-env 구현(미커밋/미배포)" · "스테이징 배포"를 구분한다.

## 바뀐 것

### 1. 발견: 200 JSON → 307 리다이렉트 (소유자 2026-11-30)

```txt
게시본   GET /.well-known/activitypub → 200 application/json {"session": "<세션 URL>"}.  같은 오리진 MUST, 권한 비노출 MUST
지금     GET /.well-known/activitypub → 307, Location: <세션 URL>, 빈 본문.  인증 없이 응답하고 Actor·권한을 드러내지 않는다
         /.well-known/jmap 이 /jmap/session 으로 307 하는 것과 같은 모양(Stalwart 실측)
그대로   같은 오리진 MUST, 공개 응답에 권한 비노출 MUST
클라     3xx 면 Location 을, 200 JSON 이면 .session 을 쓴다(두 모양 다 받음).  자격증명을 붙여 리다이렉트를 따라가지 않는다
상태     wp-env 구현(미커밋).  스테이징 미배포
근거     products/axismundi-client/docs/BRIEF-AP-CLIENT-READ.md "세션은 JMAP Session 을 철저히 본뜬다" · 요청 1
```

게시본 Discussion 1 의 끝("If a well-known URL is useful here, is a redirect sufficient?")에 우리 쪽 답이 생긴 셈이다.

### 2. 세션 표현: AS2 확장 `c2s:Session` → JMAP Session 이름을 그대로 쓴 JSON-LD (소유자 2026-11-30)

```txt
게시본   type c2s:Session(as:Object 하위), url 있음·id 없음, application/activity+json,
         availableActors[] { actorRef, allowedOperations[] }, supportedOperations[] { activityType, objectType }, state(SHOULD)
지금     JSON-LD, application/ld+json.  JMAP Session(RFC 8620 §2) 프로퍼티를 이름 그대로 우리 어휘의 용어로:
           type "Session" · capabilities · accounts(키 = Actor URI, @container @id)
           accounts 항목: name(as:name) · isPersonal · isReadOnly · accountCapabilities
           primaryAccounts(capability → Actor URI) · username · state
         accounts 항목에는 type 을 붙이지 않는다 — 새 Account 객체가 아니라 "이 로그인에서 그 Actor 를 어떻게 쓸 수 있나"
그대로   Cache-Control: private, no-store.  세션은 C2S 전용이고 outbox 제출·inbox 배달 대상이 아니다
상태     wp-env 구현(미커밋).  JSON-LD 확장 검사(PyLD)로 accounts 키 → Actor @id, primaryAccounts 값 → Actor 참조 확인
근거     BRIEF-AP-CLIENT-READ.md "세션 응답 모양" · "대응" 표
```

게시본 Discussion 3("AS2 확장이 plain JSON 보다 값어치가 있나")에 대한 우리 쪽 답: **JSON-LD 는 쓰되 AS2 활동 어휘가 아니라
JMAP 이름**이다. Actor 참조는 IRI 로 풀리고(그래서 JSON-LD), 모양은 클라이언트들이 이미 아는 JMAP Session 을 따른다.

### 3. 어휘와 컨텍스트 위치 (2026-11-30)

```txt
게시본   "c2s": "https://example.org/ns/c2s#" (예시용, 안정 IRI 는 나중)
지금     컨텍스트 https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session/1.jsonld
         어휘 ns  https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session#
         @vocab "_:" (AS2 처럼 모르는 용어를 버리지 않음).  JMAP 을 @vocab 으로 두지 않는다 —
         JMAP 에는 어휘 IRI 가 없고 urn:ietf:params:jmap: 은 IANA 가 관리하는 이름 공간이라 우리 용어를 그 아래 만들 수 없다
         번호 붙은 URL 은 한 번 내면 바꾸지 않는다(schemas/README.md).  2 에서도 뜻이 같은 용어는 같은 IRI
상태     1.jsonld 는 저장소에만 있고 Pages 발행 전
```

### 4. 연산 광고: 활동×객체 쌍 → capability (2026-12-01 현재)

```txt
게시본   supportedOperations / allowedOperations — (activityType, objectType) 쌍, 생략은 거부가 아님
지금     capability 하나: https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session#core
         (JMAP urn:ietf:params:jmap:core 자리).  accounts 의 accountCapabilities 가 Actor 별로 같은 IRI 를 단다
         활동×객체 단위 광고는 구현하지 않았다 — 열린 문제로 남긴다.
         "이 서버가 어떤 타입을 어떻게 다루나"는 세션이 아니라 별도 API axismundi/activitypub/v1/types 가 답한다
         (타입의 정체성은 어휘 IRI, types 는 그 처리 방식 목록 — 세션은 목록을 싣지 않고 가리키기만)
isReadOnly  지금은 outbox 쓰기 권한을 통과한 Actor 만 accounts 에 들어가므로 항상 false.  "읽기만 가능한 Actor"를 넣을지는 미결
```

게시본 Discussion 2(서버 지원 vs 자격별 허용, 생략의 의미)는 **열린 채**다.

### 5. 경로와 버전: id 공간 ≠ API 공간 (소유자 2026-11-30~12-01)

```txt
게시본   예시 URL https://example.org/wp-json/axismundi/activitypub/session, Actor 예시 /actors/alice
지금     API(버전 있음, 깨고 옮김)   axismundi/activitypub/v1/session · v1/types · (후속) 메서드 엔드포인트
         id(영구, 버전 없음, 모델별) axismundi/activitypub/{actors,activities,objects,collections}/{uuid}
         id 를 REST 안에 두는 이유: 코어는 앱 비밀번호를 REST 요청에서만 받으므로, 프런트 경로 id 는 묻는 사람을 모른다 —
         REST 면 같은 id 가 묻는 사람에 따라 다른 본문(bto·bcc 는 발신 Actor 를 쓰는 principal 에게만)을 낼 수 있다
상태     0.2.0 에서 전환(진행 중).  기존 원격 연결은 끊는다(소유자 결정, 도메인 이전과 같은 결과)
근거     BRIEF-AP-CLIENT-READ.md "id 공간"
```

규범과는 무관한 예시지만, 정식 FEP 의 예시는 새 id 모양을 쓴다.

### 6. state: SHOULD → 구현 (2026-11-30)

```txt
게시본   SHOULD.  캐시 힌트일 뿐, 권한 회수는 outbox 가 매 제출마다 강제
지금     정규화한 세션 문서의 SHA-256.  같은 응답에서는 같고, 권한이 바뀌면 달라짐(감사로 확인).  저장하는 값이 없다
그대로   권한 회수는 outbox 가 강제한다.  sessionState 를 다른 응답에 싣는 문제(Discussion 4)는 열린 채
```

### 7. 구현 메모의 사실 관계 (2026-12-01)

게시본 "Implementation notes" 가 말한 것 중 바뀐 것:

```txt
게시본   "ActivityPub Session 은 구현되지 않았다"
지금     설계대로 구현 중(위 1·2·6, wp-env).  옛 모양의 c2s:Session 은 axismundi/v1/users/me 에 있고 스테이징에 배포돼 있다
         (Activities 0.1.7) — 클라이언트가 새 경로로 옮긴 뒤 지운다
게시본   "애플리케이션 Account 와 그 AP Actor 를 같은 실체로 다룬다 … 미래 JMAP 확장이 같은 Account·권한 모델을 쓸 여지"
지금     Actors 플러그인은 JMAP 을 모른다(05d959b — 계정 전환 화면에서 JMAP 이름·의존 제거).
         JMAP 플러그인이 Actors 의 identity 를 자기 Account 로 투영할 뿐이고(identity_id 기준), 반대 방향 의존은 없다.
         세션 설계에서도 JMAP Account 와 AP Actor 를 짝짓지 않는다 — 빌린 것은 이름과 모양이지 Account 모델이 아니다
```

## 열린 채인 것 (게시본 Discussion 기준)

```txt
1  발견      우리 답은 리다이렉트(위 1).  FEP-65ca 문서가 세션을 가리키게 할지는 여전히 열림
2  연산 광고  열림(위 4)
3  AS2 확장  우리 답은 JMAP 이름의 JSON-LD(위 2)
4  변경 알림  열림 — sessionState 를 다른 응답에 실을지
5  Update(Actor) 쓰기 가능 속성  열림
```

## 정식 FEP 를 새로 쓸 때의 입력

- 이 문서의 1~7 과, 그때까지 실제로 돈 구현(0.2.0 전환, 클라이언트 읽기 슬라이스)의 실측.
- 쓰기 슬라이스의 ActivitySubmission 조회(BRIEF-AP-CLIENT-READ.md "후속: ActivitySubmission 조회")는 세션과 별개 FEP 감일 수 있다.
