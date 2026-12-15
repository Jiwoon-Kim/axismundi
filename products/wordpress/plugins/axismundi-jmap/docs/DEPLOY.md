# 배포 절차 — 스키마 전환이 있는 업데이트

JMAP 플러그인 업데이트 중 저장소를 옮기는 것(이관)이 있으면 이 순서를 지킨다. 지금 해당하는
이관은 Principal 디렉터리 하나다.

## Principal 디렉터리 전환 (`modules/rfc9670`, 2026-12-16)

Todo PoC 테이블(`wp_ax_jmap_poc_principals`)의 Account Principal을 공통 디렉터리
(`wp_ax_jmap_principals`)로 옮긴다. id(`P` + UUID)는 바꾸지 않는다 — 클라이언트와 저장된
`shareWith`가 이미 들고 있다.

### 왜 순서가 필요한가

이관은 복사 → `(actor_id, id)` 쌍 대조 → 준비 완료 표시(`ax_jmap_principals_version` = `1`)다.
**구버전 코드가 옛 테이블에 쓰는 동안 돌리면** 대조 뒤에 생긴 행이 빠지고, 같은 Actor가 나중에
새 디렉터리에서 다른 id를 받을 수 있다. 요청마다 늦은 행을 흡수하는 방식은 흡수와 발급 사이
경합이 남아서 쓰지 않는다(Codex 리뷰 2026-12-16). 구버전 쓰기를 멈춘 상태에서 한 번에 한다.

### 순서

```txt
1. 백업          wp db export + 현재 플러그인 폴더 tgz
2. 쓰기 정지      wp maintenance-mode activate  (새 요청만 막는다 — 아래 확인 전에는 4로 가지 않는다)
   종료 확인      구버전 요청과 백그라운드 쓰기가 모두 끝났음을 직접 확인한다. 시간으로 대신하지 않는다.
                 - 진행 중 요청: SHOW FULL PROCESSLIST 에 이 사이트 DB 사용자의 쿼리가 없고,
                   PHP-FPM status(있으면)의 active processes 가 0
                 - WP-Cron: 실행 잠금 transient 가 없음(wp transient get doing_cron → 없음).
                   wp cron event list 는 예약 목록일 뿐 "지금 도는 작업"을 보여 주지 않으므로 확인 수단이 아니다.
                   웹 요청으로 도는 cron 은 위 PROCESSLIST·FPM 확인에 함께 잡힌다.
                 - 서버 cron·큐 워커·다른 wp-cli 등 이 사이트에 쓰는 별도 실행기: 각각 중지하고,
                   프로세스 목록(ps 등)에서 종료됐음을 확인한다.
                 하나라도 확인할 수 없으면 설치·이관으로 가지 않는다(확인될 때까지 기다리거나, 유지보수 모드를 풀고 배포를 미룬다 — 아직 아무것도 바꾸지 않은 단계다).
                 웹서버/PHP-FPM 재시작은 웹 요청만 끊을 뿐 별도 CLI·워커의 종료를 보장하지 않으므로 대체 수단이 아니다.
                 이관 잠금(GET_LOCK)은 이관끼리만 직렬화한다 — 구버전 코드는 그 잠금을 모르므로 이 확인을 대신하지 못한다.
3. 설치          wp --skip-plugins --skip-themes plugin install <zip> --force
4. 이관          wp eval '\Axismundi\Jmap\Principals\install();'
                 (다음 아무 요청의 plugins_loaded에서도 자동으로 돌지만, 정지 중에 명시적으로 돌린다)
5. 대조          wp option get ax_jmap_principals_version  → 1
                 옛 테이블의 actor 행이 새 테이블에 같은 (actor_id, id)로 모두 있는지
                 SELECT COUNT(*) FROM wp_ax_jmap_poc_principals l LEFT JOIN wp_ax_jmap_principals p
                   ON p.id=l.id AND p.actor_id=l.actor_id WHERE l.actor_id IS NOT NULL AND p.id IS NULL  → 0
6. 재개          wp maintenance-mode deactivate
```

옛 테이블이 없는 사이트(스테이징 designbusan 포함 — Todo 미설치)는 4에서 빈 디렉터리만 만든다.

### 실패하면

- 대조가 하나라도 어긋나면 준비 완료로 표시하지 않는다. 원인을 고친 뒤 4부터 다시 하면 된다.
  새 테이블에 이미 복사된 행은 같은 id로 남아 있고, 재시도는 덮어쓰지 않는다.
- 준비 전 동작(감사 `tests/audit-principals.php`가 실제 HTTP로 확인):
  - Session은 200으로 정상 응답하고, 최상위 `capabilities`·`accountCapabilities` 어디에도
    `principals`·`principals:owner`를 싣지 않는다.
  - 이전 Session을 들고 있는 클라이언트의 `Principal/get`·`/changes`는 `serverUnavailable`.
    `notFound`·`accountNotSupportedByMethod`처럼 "없다"는 영구 답으로 읽히는 응답을 내지 않는다.
  - Todo도 그동안 통째로 미준비다(공유가 Principal id로 저장돼 있어 누구의 권한도 판정할 수 없음).
    Session에 Todo를 싣지 않고, 소유자든 공유로만 접근하던 사용자든 Todo 호출은 `serverUnavailable`.
    공유 수신자에게 `accountNotFound`·`notFound`를 내지 않는다(같은 감사가 확인).
- 옛 테이블은 지우지 않는다. 롤백(이전 ZIP + 백업 덤프) 때 구버전이 그대로 읽는다.
