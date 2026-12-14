# BRIEF: Plugin Check ERROR — JMAP 정리 + AP 판정 (Codex용)

2026-12-15. 결정 소유자, 작성 Opus. 대상: `axismundi-jmap`(wp.org 신규 제출 예정) 정리, AP 코어 4종(로컬 `0.3.2-dev.1`) 판정.

## 0. 결정 (다시 묻지 말 것)

- **판단 기준은 실제 영향이다.** Plugin Check `ERROR`는 정적 검사라 런타임 오류가 아니지만, fatal 없이도 보안·권한 결함일 수 있다.
  반대로 `WARNING`이라도 실제 결함이면 미루지 않는다.
- **JMAP: 지금 정리.** 신규 제출은 심사자가 Plugin Check를 돌리므로 코드 `ERROR`는 제출 전에 없앤다.
- **AP 4종: 판정만 먼저.** 승인된 플러그인 업데이트는 재심사가 없고, 지적된 파일 상당수가 1.0 전에 크게 바뀐다(inbound 원장·inbox
  가시성·Collections CMS). **실제 결함만 바로 고치고**, 안전하다고 확인한 지적은 근거를 남겨 1.0 전 정리로 미룬다.
- `phpcs:ignore`/`phpcs:disable`를 새로 넣지 않는다. OP 첫 심사(2026-09)에서 지적 4건 중 2건이 우리가 ignore로 끈 것이었다.
- 검사 통과만을 위해 동작을 바꾸지 않는다. SQL 결과·응답 바이트가 같아야 한다.

## 1. JMAP 정리 (지금)

신규 제출용 ZIP 기준(docs/scripts/tests 제외)으로 Plugin Check를 돌려 코드 `ERROR`를 다시 센다. 8884 작업 트리 기준 Opus 실측(2026-12-15):
DirectDB/NotPrepared 10, Exception/OutputNotEscaped 14, 파일시스템 함수(`is_writable`·`touch`·`mkdir`·`readfile`·`rename`) 13, `parse_url` 2.

- **동적 SQL 조각**: 정렬 키·방향·컬럼은 고정 화이트리스트 map의 리터럴, 값은 `$wpdb->prepare()` 자리표시자, 식별자는 `%i`.
- **이스케이프**: 출력 지점에서 `esc_html`/`esc_attr`/`wp_kses_post`, 예외 메시지는 이스케이프하거나 고정 문자열.
- **`parse_url` → `wp_parse_url`.**
- **파일시스템(blob fs 백엔드)**: 바꿀 수 있는 곳은 `WP_Filesystem`. **스트리밍 다운로드(`readfile`)·원자적 교체(`rename`)처럼
  동작 보존이 중요한 곳은 바꾸지 말고** 위치·이유를 표로 보고 → 소유자 판단(그 자리만 ignore+사유가 될 수 있음, 임의로 넣지 말 것).
- readme 관련 지적(`no_stable_tag`·`no_license`·`missing_readme_header_tested`·비영어 설명)은 **범위 밖** — JMAP 제출 준비에서 readme.txt와 함께.
- 감사: 수정 파일마다 JMAP 감사 통과, SQL을 바꾼 곳은 전후 결과 행 대조.

## 2. AP 4종 판정 (코드 수정은 결함일 때만)

릴리스 ZIP 기준 최종 **24건**(보고서 `products/wordpress/_dist/plugin-check-0.3.1/*.txt`, `collections-cms.php:111`은 `8e1dc99`에서 이미 수정).

| 플러그인 | 건수 | 위치 |
|---|---:|---|
| Actors | 8 | `account-selection.php:146`(avatar 출력), `storage-debug.php:34`, `repository.php:2334`, `principals.php:260,289`, `moderators.php:122` |
| Activities | 11 | `collections.php:136,143,156,162,175`, `shared-inbox.php:60`, `cms-ledger.php:30,165,238,245` |
| OP | 5 | `admin.php:158`(translators 주석), `vocabulary-declarations.php:10,32`(예외 메시지), `objects-cms.php:143,162` |
| Bridge | 0 | — |

각 건마다:
- **SQL**: 조각이 어디서 오는가(상수·화이트리스트·`prepare` 결과 / 요청 입력·DB 값·필터 반환값). 외부 입력이나 필터가 닿으면 결함.
- **출력·예외**: 입력 출처와 **출력 맥락**(HTML 본문·속성·JSON·로그·wp_die). 이스케이프 없이 사용자 제어 값이 HTML에 닿으면 결함.
- 판정 결과: `결함(고침)` / `안전(근거)` / `불확실`. 결함은 이번에 고치고 감사로 확인. 안전은 근거 한 줄(어느 줄의 화이트리스트 등).
- `storage-debug.php`가 배포 ZIP에 있어야 하는지(디버그 전용이면 ZIP 제외 후보로 보고만).

## 3. 보고

- JMAP: ZIP 기준 코드 ERROR 수(전→후), 남긴 항목 위치·사유 표, 감사 결과.
- AP: 24건 판정 표(결함/안전/불확실 + 근거), 고친 결함과 감사 결과.
- WARNING은 JMAP만 코드별 개수 분류(정보성/고칠 것).
- 로컬 커밋만. 버전·readme·배포 건드리지 않음.
