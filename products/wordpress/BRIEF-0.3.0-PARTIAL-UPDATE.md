# BRIEF: 0.3.0 — 하나씩 업데이트해도 사이트가 살아 있게

상태: 확정(2026-12-08 소유자), 구현 대기. 서버 Codex, 릴리스(버전·readme·SVN)와 staging 확인은 Opus.

## 왜

0.3.0 은 코어 네 플러그인(Actors · Object Projections · Activities · S2S Bridge)을 함께 바꾼다
(컬렉션 id `/collections/{uuid}`, 공유 inbox 레지스트리 이전, Activities DB 17→19, ML 투영 제거).
wp.org 사용자는 플러그인을 **하나씩, 아무 순서로** 업데이트한다.

이미 한 번 사이트가 죽었다(2026-12-07 staging): 새 OP 가 옛 Activities 와 함께 로드되어
`Axismundi_Act_Collections::object_path()` 호출에서 fatal. 클래스는 있었고 메서드가 없었다 —
**`class_exists`/`function_exists` 로는 막을 수 없는 종류**다.

## 통과 조건 (이게 목표)

- 어떤 조합에서도 **fatal 0, 사이트 전체가 멈추지 않는다.** 프런트, wp-admin, REST 인덱스, Actor 문서가 뜬다.
- 맞지 않는 기능은 **쉬어도 된다**(등록하지 않음). 대신 관리자에게 이유를 말한다:
  "Object Projections 0.3.0 은 Activities 0.3.0 이상이 필요합니다" — 활성화된 플러그인에 "설치하세요"라고 하지 않는다.
- 맞는 버전이 들어오면 **다시 활성화나 수동 조치 없이** 기능이 돌아온다.
- 마이그레이션은 상대가 준비됐을 때만 돈다. 상대가 옛 버전이면 건너뛰고, 나중에 다시 시도한다(DB version 을 먼저 올려 버리지 않는다).

## 확인 매트릭스 — 실제로 띄워서

옛 버전 = wp.org 공개 **0.2.0**(SVN tags/0.2.0). 새 버전 = 이번 커밋.

```txt
새 X + 나머지 셋 옛       X ∈ {Actors, OP, Activities, Bridge}   4 조합
옛 X + 나머지 셋 새       같은 4 조합
전부 새 (0.2.0 데이터 위에 업그레이드)                           1
빈 DB 신규 설치                                                 1
아래층만 (새 Actors 단독, 새 Actors + 새 OP)                      2
```

각 조합에서: 프런트 1쪽, wp-admin 대시보드, `/wp-json/`, 로컬 Actor 문서, Actor Following 컬렉션,
공유 inbox GET, cron 1회 실행 → PHP 오류 로그에 Fatal 0. 쉬는 기능은 notice 가 보이는지.
결과를 조합별 표로 남긴다.

- known-positive: 가드를 하나 빼면(예: OP 의 Activities 최소 버전) 해당 조합이 다시 fatal 나는 것을 확인한다.
- 환경 주의: wp-env 마운트 플러그인을 wp-admin 으로 업데이트하지 말 것(마운트 디렉터리가 비워짐). 옛 ZIP 은
  별도 일회용 환경(Playground, 또는 마운트 없는 사이트)에 설치해서 조합을 만든다.

## 의존 방향 (소유자 2026-12-08)

```txt
Actors        행위자. 맨 아래, 혼자 선다
  ↑
OP            객체. Actors 위에 선다
  ↑
Activities    Actor 와 객체를 잇는다. Actors + OP 위
  ↑
S2S Bridge    위 셋 + 공식 ActivityPub 플러그인
```

가드의 기본은 이 방향이다: 위층은 아래층의 최소 버전을 요구하고, 아래층이 맞지 않으면 위층 기능이 쉰다.

**문제는 거꾸로 가는 호출이다(측정 2026-12-08).** 이게 2026-12-07 fatal 의 정체다.

```txt
OP → Activities     고유 심볼 52개, OP includes 29개 파일
                    예: Axismundi_Act_Collections::object_path/post_path, axismundi_act_get,
                        axismundi_act_activities_table, axismundi_act_public_payload
Actors → OP         3개 파일 (axismundi_op_register_vocabulary_group, axismundi_op_get_object_by_uri …)
Actors → Activities 0
```

- 아래층은 위층이 **없어도** 서야 한다. 거꾸로 가는 호출은 전부 "위층이 있고 버전이 맞을 때만 켜지는 부가 기능"이어야 한다.
  아래층이 위층 최소 버전을 확인하고, 맞지 않으면 그 부가 기능만 쉰다(아래층 본체는 계속).
- 이번 범위는 **가드까지**. 거꾸로 가는 호출을 hook/filter 로 뒤집는 재배치는 하지 않는다(별도 작업, 예산 밖).
  다만 매트릭스에서 OP 와 Actors 를 "위층 없음"으로도 한 번씩 띄워 본체가 서는지 확인한다.

## 구현 방향

- 선례: `axismundi-calendar/includes/dependencies.php` — `*_MINIMUM` 상수 + 상대의 `*_VERSION` 상수를 `version_compare`.
  같은 모양으로 코어 네 플러그인 사이에 둔다. 상대 상수가 없으면(옛 버전이나 미설치) 맞지 않는 것으로 본다.
- 판정은 **기능을 등록하기 전에**(hook 추가 전) 한 번. 호출 지점마다 흩뿌리지 않는다.
- 어느 기능이 어느 상대 버전을 요구하는지는 **측정해서** 정한다: 새 버전이 상대 플러그인에서 처음 쓰는 함수·메서드·hook·테이블을
  전역 grep 으로 목록화하고(0.2.0 태그와 diff), 그 목록이 가드 범위다. 추측으로 넓게 끄지 않는다.
- `-dev` 문자열 주의: `version_compare('0.3.0-dev.1', '0.3.0', '>=')` 는 false 다. 최소값은 출시 버전(`0.3.0`)으로 두고,
  staging dev 빌드는 매트릭스 대상이 아니다(출시 전 최종 확인은 0.3.0 문자열로).
- `Requires Plugins` 헤더는 이미 있다(있는지만 확인, 순서 강제는 못 함 — 그래서 이 작업이 필요하다).

## 범위 밖

- 버전 문자열 0.3.0 올리기, readme/changelog, Plugin Check, SVN — Opus 가 릴리스 때 한다.
- Media Library · Geodata · 그 밖의 선택 플러그인. 단 코어 넷 중 하나가 그들을 부르면 같은 규칙.
