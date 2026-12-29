# 설계 — 플랫폼 전용 라우트(Mastodon·Misskey·Lemmy·PeerTube)와 ActivityPub 라우트 (2026-12-17)

상태: 방향 결정(§1). 구현 없음. 다른 세션에서 ChatGPT와 나눈 대화를 정리했다. **소유자 결정**(§1)과
**대화에서 나온 제안**(§3 이후)을 나눠 적는다. 제안은 채택되지 않았고, 외부 사실(§6)은 대화 출처라
구현 전에 공식 문서·소스로 확인해야 한다.

대체: [DESIGN-CONNECTION-DISCOVERY.md](DESIGN-CONNECTION-DISCOVERY.md)의 "Mastodon 계정 추가는 별도
어댑터이고 지금 범위 밖"(2026-11-22)은 이 문서로 바뀐다. 범위 밖이던 것이 계획이 됐다. 그 문서의
"추가 계정은 클라이언트에만 둔다(OS 키체인)"는 그대로다.

## 0. 왜

- Mastodon·Misskey·Lemmy는 ActivityPub 서버지만 **클라이언트에는 AP C2S가 아니라 자체 API**를 준다
  (Mastodon REST, Misskey RPC형 HTTP, Lemmy HTTP). 응답도 JSON-LD가 아닌 일반 JSON 엔티티다
  (Status/Account, Note/User, Post/Comment/Community). 그래서 우리 AP 라우트로는 이 서버의 사용자를
  받을 수 없다.
- 우리 AP 라우트는 **로그인한 로컬 Actor의 `proxyUrl`로 객체 그래프를 탐색**한다. Mastodon에 로그인해도
  C2S 세션이나 `proxyUrl`은 생기지 않는다.
- 반대로 이 플랫폼들은 검증된 사용자 경험과 운영 모델을 갖고 있다. 그것을 구현하면서 얻는 컴포넌트를
  AP 라우트가 재사용한다(§2).

## 1. 소유자 결정

1. **통합 `social` 라우트를 만들지 않는다.** Mastodon으로 로그인하면 `/mastodon`, Misskey면 `/misskey`,
   Lemmy면 `/lemmy` 라우트가 열린다. Mail·Contacts·Files·Todo·WordPress·Stalwart와 같은 층의 독립된
   라우트다(Stalwart 라우트 결정과 같은 원칙: Settings 아래가 아니라 서비스 라우트).
   - 한 로그인은 한 플랫폼이다. 이 세 플랫폼은 한 연결에서 동시에 함께 켜지지 않는다.
2. **AP 라우트는 `proxyUrl` 기반 탐색을 유지한다.** 플랫폼 라우트의 객체를 AP 라우트로 넘기는 연결
   (예: Mastodon Status의 `uri`를 AP 라우트에서 열기)은 하지 않는다. 그 URI를 따라갈 `proxyUrl`이
   그 로그인에는 없다.
3. **Actor 타입별 참조 플랫폼**: Person Actor 모델은 **Mastodon·Misskey**를, Group Actor 모델은
   **Lemmy·PeerTube**를 참조한다. PeerTube도 라우트 후보에 들어온다.
4. **레이아웃**: 플랫폼 라우트는 레이아웃을 **고정**한다(그 앱의 정체성). AP 라우트는 **가변**이다
   (객체와 탐색 맥락이 레이아웃을 정한다).
5. **각 플랫폼 라우트는 일반 사용자 앱 레이아웃과 관리자 API 기능을 함께 갖는다.** 관리자 화면은
   권한이 있는 세션에서만 보인다.
6. **정체성**: 플랫폼 간 차이를 하나의 최소공통분모로 줄이지 않고, 차이를 보존한 채 아래의 실행 기반
   (네트워크·캐시·실시간·자격증명·디자인 시스템)을 공유한다. 소유자: "이게 바로 axismundi 정체성".
7. 개인 의견으로 남긴 불만: Mastodon이 클라이언트 쪽에서 AP를 쓰지 않는 점. 그래서 Mastodon을 AP 클라이언트
   API의 참조로 삼지는 않는다. 관리 REST(계정·역할·가입) 쪽 참조로는 Lemmy·Misskey보다 우선이다.

## 2. 재사용의 방향

플랫폼 라우트가 먼저 구체 컴포넌트를 만들고(`MastodonStatusCard` 등), 두 번째 플랫폼에서 같은 패턴이
필요해질 때 공통 컴포넌트로 뽑는다. 처음부터 범용 인터페이스를 설계하지 않는다.

- 공유하는 것: UI 컴포넌트와 레이아웃, 클라이언트 인프라.
- 공유하지 않는 것: 도메인 모델, 인증 세션, 탐색 방식, 캐시 테이블. 각 라우트가 소유한다.
- 컴포넌트는 이벤트만 낸다. 실행은 라우트가 한다. 예: 프로필 헤더의 팔로우 버튼은 AP에서는 outbox에
  `Follow` POST, Mastodon에서는 `/api/v1/accounts/:id/follow`, Misskey에서는 `following/create`.
- 플랫폼 데이터를 AS2로 변환해 저장하지 않는다. Misskey 리액션, Lemmy 투표, Mastodon 필터처럼
  고유한 의미를 잃는다.

| 라우트 | 탐색 | 식별자 |
|---|---|---|
| `/activitypub` | Actor의 `proxyUrl` | 글로벌 URI |
| `/mastodon` · `/misskey` · `/lemmy` · `/peertube` | 플랫폼 API | 서버 로컬 id |
| `/wordpress` | WP REST | 리소스 id |
| Mail·Contacts·Files·Todo | JMAP | accountId + 객체 id |

## 3. 대화의 제안 — 레이아웃 (미채택)

- AP 라우트에만 레이아웃 선택기를 둔다. 순서: 사용자 설정 → 객체 타입과 속성 → **어느 속성으로
  도달했는지**(`inbox`면 Feed, `replies`면 Thread, `following`이면 Actor 목록) → 기본 정책 → 범용 Inspector.
- 같은 타입에 레이아웃을 여럿 허용한다. `Group`도 Lemmy형(커뮤니티, 여럿이 제출하고 Group이 `Announce`로
  배포)과 PeerTube형(채널, 소유자 Person이 만들고 Group이 `Announce`, Group의 `attributedTo`가 소유자)이
  다르고, `type`만으로는 구분되지 않는다. 판단할 수 없으면 사용자가 수동으로 바꾼다.
- AP 라우트도 관리자 화면은 작업 목적이 분명하므로 고정 레이아웃.
- 레이아웃의 출처 후보: Feed(Mastodon), Deck(Misskey), Thread(Lemmy), Channel·Player(PeerTube),
  Media Browser(Misskey Drive), List Detail(JMAP Mail).

## 4. 대화의 제안 — 관리자 API와 운영 모델 (미채택)

플랫폼마다 권한 표현이 다르므로 `isAdmin` 하나로 관리 화면을 열지 않는다. OAuth scope, 사용자 권한,
서버의 기능 지원, 대상 리소스 권한을 따로 본다. 웹 관리 화면의 기능이 모두 공개 API에 있지는 않으므로
관리 화면은 **실제 API 범위**로 짓는다.

| 플랫폼 | 권한 모델(대화 출처) | 참조할 운영 모델 |
|---|---|---|
| WordPress | Roles + capabilities(boolean map) | 사용자·콘텐츠 |
| Stalwart | Roles + permission sets, 상속, CRUD API | 역할 레지스트리·프로비저닝·quota |
| Mastodon | Role + permission bitmask, 역할 우선순위 | 가입·승인, 연합, 신고·제재, 감사 로그 |
| Misskey | Roles + policies, 역할 CRUD·할당 API | 역할·정책·사용량 제한 |
| Lemmy | 사이트 관리자 + 커뮤니티 모더레이터 | 커뮤니티 운영 |
| PeerTube | 사용자 역할 + user rights | 채널·작업 큐·모더레이션 |

우리 서버 쪽과의 관계: JMAP Account 역할(`axismundi-jmap` DESIGN-ACCOUNT-ENTITLEMENTS.md)은 Stalwart를
참조해 이미 진행 중이다. Mastodon의 **역할 우선순위**(자기보다 낮은 역할만 관리)와 **가입 승인 흐름**은
아직 우리 쪽에 대응이 없다. 참고 후보로만 둔다.

## 5. 대화의 제안 — 실시간과 개발 환경 (미채택)

- 실시간: Mastodon은 WebSocket·SSE 스트리밍과 Web Push, Misskey는 WebSocket 채널과 **개별 Note 구독**
  (`subNote`). 연결은 Rust 쪽이 소유해 라우트 전환과 무관하게 유지하자는 제안. 우리 클라이언트의 기본
  동기화는 폴링이라는 결정(2026-12-15)이 있으므로, 이것은 플랫폼 라우트 안의 기능으로만 본다.
- 개발 환경: 사용자 경험은 **실제 운영 서버의 일반 계정**으로, 관리자 API는 **로컬 Docker**로 검증하는
  이원화. 서버별 Compose 프로필로 필요할 때만 띄우고, 테스트 페르소나(대기·일반·작성자·그룹 소유자·
  모더레이터·관리자·제한·정지)를 둔다. API 명세 범위와 UI 구현 범위를 따로 관리한다.
  - 소유자는 Mastodon을 로컬 Docker로 설치할 생각이다. 그 전에 Docker 디스크를 D:로 옮긴다.
- 서버 쪽 Mastodon 호환 API는 기본 구조가 아니라, 하게 되면 **어댑터 층**으로 붙이자는 제안.

## 6. 구현 전에 확인할 외부 사실 (대화 출처, 미검증)

| 주장 | 확인할 곳 |
|---|---|
| Mastodon 관리자 계정 API(`/api/v2/admin/accounts`, `/api/v1/admin/accounts/:id/action`·approve·reject 등), `role_ids[]` 필터 | docs.joinmastodon.org methods/admin/accounts |
| Mastodon `Role` 엔티티(`permissions`는 문자열 bitmask, `collection_limit`은 4.6부터), 플래그 값 | docs.joinmastodon.org entities/Role, 소스 `user_role.rb` |
| Mastodon 역할 CRUD·할당·우선순위 변경은 공개 REST에 없음 | `config/routes/api.rb` |
| Mastodon 5.0에서 `POST /api/v1/accounts` 가입이 deprecated, OAuth `prompt=create`로 대체(2026-11-26 블로그) | blog.joinmastodon.org, 소스 |
| Mastodon 스트리밍 주소는 Instance API에서 발견(REST와 다른 호스트일 수 있음) | methods/streaming, methods/instance |
| Misskey 역할 API(`admin/roles/*`)와 정책 | misskey-hub API 문서 |
| Misskey Push 등록(`/api/sw/*`)은 내부 API로 분류 | misskey-hub |
| Lemmy 0.19(v3)와 1.0(v4)의 로그인 경로 차이, 0.18에서 WebSocket 제거 | join-lemmy.org |
| PeerTube의 Group(채널) `attributedTo` = 소유 Person, 동영상을 Group이 `Announce` | docs.joinpeertube.org api/activitypub |

## 7. 열린 것

- 플랫폼 라우트의 첫 대상과 순서(대화 제안: Mastodon → Misskey → Lemmy, PeerTube는 이후).
- 한 클라이언트에 같은 플랫폼 계정을 여럿, 또는 서로 다른 플랫폼 계정을 동시에 연결해 둘 수 있는가
  (연결은 여럿, 라우트는 로그인별).
- 플랫폼 라우트의 시작 환경: 운영 서버 계정부터인지, 로컬 Docker부터인지.
- 관리자 화면의 첫 범위(어느 플랫폼의 어느 API부터).
