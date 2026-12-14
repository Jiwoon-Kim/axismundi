# BRIEF: inbound 수신 기록과 inbox 가시성, Bridge 역할 정리 (Codex용)

2026-12-14. 결정 소유자, 작성 Opus. **0.3.1 릴리스 뒤.** 조사(1절) 보고를 먼저 받고 구현 범위를 정한다.

## 0. 결정 (다시 묻지 말 것)

1. **수신 기록 = Activities 소유 원장.** Bridge(S2S)든 로컬 C2S든 같은 함수로 한 테이블에 쓴다. 한 번 쓰면 지우거나 순서를
   바꾸지 않는다. Bridge를 꺼도 기존 기록·순서는 그대로, 새 S2S 수신만 멈춘다(지금도 그렇다 — `inbox.php`).
2. **테이블 이름 `wp_ax_activity_inbox` → `wp_ax_activity_inbound`.** inbox 컬렉션과 수신 원장을 구분한다. outbound 전송
   실패 기록은 Bridge delivery 테이블 소관.
2a. **원장 방향 이름도 재검토**(소유자 2026-12-14): 원장 `direction='outbound'`는 "밖으로 배달됨"으로 읽히지만 실제 뜻은
   "outbox로 POST됨"이다. 예: 서버가 시청 기록용 `View`를 addressing 없이 outbox POST로 받으면 원장에는 남지만 배달은 없고,
   outbox 컬렉션에는 주인의 인증 GET에만 보이고 익명 GET에는 안 보일 수 있다. 그러니 **원장 = 어느 엔드포인트로 POST됐나**
   (inbox / outbox), **배달 = Bridge delivery 기록**, **컬렉션 멤버·가시성 = 읽는 쪽(익명/인증/주인)별 판정**으로 세 사실을
   분리한다. 조사 때 `direction` 값의 사용처와 이름 후보(예: `posted_to = inbox|outbox`)를 함께 보고.
3. **inbox 가시성(읽을 때 판정, 받은 경로가 아니라 보이는 주소 to/cc 기준):**

   | 보이는 주소 | 판정 |
   |---|---|
   | 내 Actor가 있음 | 항상 보임 |
   | Public | 항상 보임(sharedInbox에도 있음) |
   | 발신자 `followers`만 있고 나는 없음 | **followers-only**: 지금 수락 상태로 팔로우할 때만 보임. 개인 inbox로 POST됐어도 같다(sharedInbox 없는 서버는 followers 배달을 개인 inbox로 함) |
   | 나·followers·Public 모두 없는데 내 inbox로 옴 | bto/bcc 수신으로 간주, 항상 보임 |

   - 언팔로우하면 followers-only를 숨기고, 다시 팔로우하면 **원래 자리에** 다시 보인다(새 행·새 id로 넣지 않음).
   - bto/bcc 별도 처리는 범위 밖(S2S 표백으로 검증 불가). 알려진 손실: followers 주소 + bto로 나도 지정된 글은 표백 뒤
     followers-only로 보여 언팔로우 시 숨겨진다 — 받아들인다.
   - 나중에 처음 팔로우한 경우도 같다: sharedInbox 수신 기록이 이미 있던 followers-only 항목이 원래 자리에 보인다.
     Activity 없이 객체만 있으면 Create를 지어내지 않는다.
3a. **아이템 투영(inbox·outbox 공통):** inbox·outbox는 Activity 컬렉션이다. object를 자세히 표현하지 않는다(소유자 2026-12-14).
   - Activity: `id`, `type`, `actor`, `published`(없으면 수신 시각), 주소 `to`·`cc`·`audience`.
   - object: 기본은 **IRI만**. `type`·`attributedTo`·`inReplyTo`는 저장된 payload에 이미 있을 때만 그만큼 쓴다(채우려고
     항목별 DB·원격 조회 금지). 본문(`content`·`attachment` 등)·받은 원문은 넣지 않는다 —
     클라이언트가 필요하면 object id로 따로 요청(proxyUrl·서명 GET)하고, 권한 판정은 그 읽기 한 곳에서 한다.
     아이템마다 메타 조회(객체 테이블 조인 등)를 하지 않는다.
   - Update를 받았다고 원문을 아이템에 그대로 싣지 않는다.
   - `bto`·`bcc`는 **작성자에게만**: outbox를 주인이 읽을 때만(지금 `axismundi_op_actor_collection_reader` 동작 유지),
     inbox 수신자에게는 없음.
4. **페이지:** 경계는 수신 기록 id(`r{id}` 커서)로 고정. followers-only 가시성 변화로 한 페이지의 아이템 수가 줄거나 늘 수
   있다 — 이 경우에 한해 "페이지 id=고정 멤버" 원칙을 "경계 고정"으로 완화한다(소유자 2026-12-14).
5. **followers 판정:** 문자열로 추측하지 않는다. Activity의 주소가 **검증된 발신 Actor의 `followers` 프로퍼티**(Actors
   레지스트리)와 일치할 때만 followers 주소로 본다. 관계는 Activities의 수락된 Follow 원장에서 찾는다(following 컬렉션 URL을
   다시 조회하지 않음).
6. **Bridge 역할:** 공식 플러그인을 S2S 전송로(서명 검증·발송)로만 빌린다. Bridge가 하는 일은 서명·발신자 검증, 원장 기록,
   **어느 inbox로 POST됐는지**(per-Actor / shared) 전달까지. 배분·가시성은 Activities.
   **공식 기능이 우리 구현과 겹치면 Bridge가 공식 쪽을 끈다** — 공식이 우리 구현을 덮으면 우리 구현은 쓸모없다.

## 1. 조사 (먼저 보고)

1. Bridge 안에 남은 배분·관계 판정 로직 목록(어느 함수가 수신자 Actor를 정하는지, followers 판정을 어디서 하는지).
2. 공식 플러그인 기능 중 우리 구현과 겹쳐 서빙되는 것 목록. 실측된 것 하나:
   - 8890 클린 설치(AP 9.5.0 + Bridge 0.3.1)에서 `/wp-json/activitypub/1.0/actors/1`이 user 1의 **두 번째 Person**(id
     `?author=1`, 공식 inbox·공식 키)을 200으로 서빙. WebFinger(`acct:admin`)는 not_found라 발견은 막혀 있음.
   - 그 밖에 공식 블로그/Application Actor, 공식 inbox·outbox·followers 라우트, 공식 콘텐츠 협상(`?author=`, 글 URL에
     `Accept: application/activity+json`) 등을 같은 방식으로 표로.
   - 각 항목이 레거시 `upstream_user`/instance 바인딩에 아직 필요한지.
3. 테이블 이름 변경의 영향 범위(코드·감사·마이그레이션, DB 버전).

## 2. 구현 (조사 보고 뒤 범위 확정)

- `activity_inbound` 이름 변경 + 마이그레이션.
- `axismundi_act_get_actor_inbox_page`에 3번 가시성 필터. 커서·경계는 수신 기록 id 유지.
- 겹치는 공식 기능 끄기(조사 표에서 소유자가 고른 것만).

## 3. 감사

- followers-only 항목: 팔로우 중 보임 → 언팔로우 숨김 → 재팔로우 같은 자리에 보임(같은 커서 경계).
- public 항목은 언팔로우 뒤에도 보임. 직접 주소·내 inbox POST 항목은 관계와 무관하게 보임.
- 주소가 followers처럼 생겼지만 발신 Actor의 `followers` 프로퍼티와 다르면 followers로 취급 안 함.
- Bridge 비활성화 전후 inbox 첫 페이지·커서 동일.

## 하지 말 것

- 수신 기록 삭제·재정렬. 클라이언트 쪽 필터링(서버 책임).
- 0.3.1 묶음에 섞기.
