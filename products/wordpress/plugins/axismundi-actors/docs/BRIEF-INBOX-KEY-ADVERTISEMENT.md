# BRIEF: inbox·publicKey 광고를 Bridge에서 떼기 (Codex용)

2026-12-14. 결정 소유자, 작성 Opus. **이번 0.3.1 릴리스 묶음에 들어간다**(Actors·Activities·OP 0.3.1 + Bridge).

## 0. 결정 (다시 묻지 말 것)

| 층 | 소유 |
|---|---|
| Actors | Actor 문서, `publicKey`(자체 서명 키 테이블 `signing-keys.php`) |
| Activities·OP | inbox·outbox 컬렉션 id 발급과 **광고**, GET, C2S POST, 로컬 addressing으로 로컬 inbox 아이템 채우기 |
| Bridge | 같은 inbox id에 **S2S POST 수신**(서명 검증) + 원격 배달 + `sharedInbox` 광고만 |

- 근거: AP §4.1은 Actor에 `inbox`·`outbox`를 MUST로 요구한다. 지금 Actors+Activities+OP만 설치한 사이트의 Actor 문서엔
  `inbox`·`publicKey`가 없다(2026-12-14 일회용 사이트 8890에서 실측, 핸들 유무와 무관). Bridge 없이도 C2S POST와 로컬
  배달은 되므로 광고하지 않을 이유가 없다.
- 공개키를 공식 ActivityPub 플러그인에 위임하지 않는다는 결정은 이미 내려져 있었다. `kind=actor` 바인딩은 서명이 이미
  Actors 키로 간다(`transport.php:29-60` → `axismundi_actors_signing_key_snapshot`). 남은 것은 **광고 경로**뿐이다.
- 새 설치 기준으로 판단한다(소유자: 아직 우리만 쓴다). 기존 사이트의 키 교체·원격 키 캐시 문제는 다루지 않는다.

## 1. 지금 구조 (Opus 실측)

- inbox 컬렉션: Activities `Axismundi_Act_Collections`가 Actor별 `kind=inbox` UUID를 이미 발급한다. URL은 OP
  `axismundi_op_actor_inbox_url()`, GET은 `axismundi_op_get_actor_inbox`.
- 광고: Actors `axismundi_actors_local_endpoints()`(`local-endpoints.php:118`)가 `axismundi_actors_local_endpoints` 필터로만
  값을 받는다. 그 필터를 채우는 건 Bridge `axismundi_activitypub_bridge_local_endpoints()`(`transport.php:85`)뿐이고,
  `axismundi_activitypub_bridge_actor_inbox_available()`(공식 플러그인 `Inbox_Controller` 존재 요구) 뒤에 있다.
- 공개키: Actors `axismundi_actors_local_public_key()`(`local-endpoints.php:172`)가 `axismundi_actors_local_public_key` 필터로만
  받고, Bridge가 `axismundi_activitypub_bridge_ready()`(공식 플러그인 요구) 뒤에서 채운다.
- 광고 조건: `local-endpoints.php:209`가 "inbox와 공개키가 **둘 다** 있을 때"라서 Bridge가 없으면 둘 다 빠진다.

## 2. 할 일

1. **Actors가 공개키를 직접 공급.** `kind=actor` 바인딩의 local public Actor는 자체 서명 키 테이블에서 `publicKey`
   (`id`/`owner`/`publicKeyPem`)를 만든다. 키 id 형식은 지금 Bridge가 쓰는 `sender['key_id']`와 같게(원격 검증이 그 id로
   키를 찾는다). 레거시 `upstream_user`/instance 바인딩만 필터로 Bridge에 남긴다.
2. **Activities(또는 OP)가 inbox·outbox를 직접 광고.** `axismundi_actors_local_endpoints` 필터에 `inbox`를 기본 공급자로
   붙인다. 어느 플러그인이 붙일지는 컬렉션 id·URL 소유에 맞춰 정하고 보고(Activities가 id, OP가 URL).
3. **Bridge는 S2S 수신만.** `local_endpoints` 필터에서 `inbox`를 빼고 `shared_inbox`만 남긴다. inbox id에 붙는 S2S POST
   수신(서명 검증, `inbox_route_actor`)은 그대로. Bridge가 꺼져 있으면 그 inbox에 대한 원격 POST는 거절되어도 된다 —
   C2S·로컬 배달은 Bridge와 무관하게 동작해야 한다.
4. `local-endpoints.php:209`의 광고 조건이 Bridge 유무에 기대지 않는지 확인.
5. 최소 버전 guard: Bridge가 새 Actors/Activities 동작을 전제하면 Bridge의 guard를 0.3.1로 올리고 Bridge도 버전 올림.

## 3. 감사 (known-positive 먼저)

- **Bridge 없음**(Actors+Activities+OP만): local Actor 문서에 `inbox`·`outbox`·`publicKey` 있음, 핸들 없는 Actor도 동일.
  `sharedInbox` 없음. C2S POST가 되고, 로컬 Actor 앞 addressing이 그 Actor inbox GET에 나타남.
- **Bridge 있음**: 같은 `inbox` URL, 같은 `publicKey`(fingerprint 일치), `sharedInbox` 추가. 기존 S2S 수신·배달·서명 감사 유지.
- 서명 헤더 `keyId`가 Actor 문서 `publicKey.id`와 일치(모의 HTTP 전송).
- 클린 설치 검증: 일회용 사이트에서 ZIP 설치 후 위 두 경우(Opus가 8890 일회용 wp-env로 재확인 예정).

## 하지 말 것

- 서명 알고리즘 변경(RSA-2048 유지; 연합 상호운용 때문). 키 교체·이전 경로.
- 공식 플러그인의 레거시 `upstream_user` 경로 제거.
- 시스템 Actor·감사 정리(보류 중).
