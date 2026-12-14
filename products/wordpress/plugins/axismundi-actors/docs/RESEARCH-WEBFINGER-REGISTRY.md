# WebFinger 원장 분리 검토

조사만. 이번 변경은 Actors의 `local_handle_key` UNIQUE와 주소 스키마를 유지한다.
Actor ID, 선택적 `preferredUsername`, 도메인이 소유하는 `acct:` 주소는 별개다.

## 결정됨 (소유자, 2026-12-14)

| 층 | 규칙 | 소유 |
| --- | --- | --- |
| [RFC 7565](https://www.rfc-editor.org/rfc/rfc7565.html#section-4) acct 레지스트리 | 로컬 `user@host`는 동시에 한 계정에만 대응한다. Actor의 user 부분은 `preferredUsername`이다. | Actors |
| [RFC 7033](https://www.rfc-editor.org/rfc/rfc7033.html#section-4) WebFinger JRD | 레지스트리가 준 subject·aliases에 각 플러그인이 링크를 보탠다. | 사이트 WebFinger 모듈(현행 코드는 Actors 안) |
| ActivityPub self | 같은 acct 안에서 `rel=self`이고 `type=application/activity+json`인 링크는 최대 하나다. | ActivityPub 링크 제공자 |

첫 규칙은 주소 소유권, 둘째 고유성 규칙은 AP 링크 상호운용에 관한 프로젝트 결정이다.
acct는 프로토콜과 무관한 서비스 계정 식별자이므로 같은 계정의 Actor와 JMAP Account가
이를 공유할 수 있다. AP self가 없는 acct도, acct 없이 IRI로만 조회되는 Actor도 가능하다.
JMAP `Account.name`은 표시 라벨이므로 전체 `user@host`를 유지하고 주소가 없으면 Actor
표시 이름으로 대체한다. RFC 7565의 user 부분 정의를 JMAP 라벨에 적용하지 않는다.

AP 클라이언트는 IRI만 다루고 `proxyUrl`은 WebFinger에 사용하지 않는다. 원격 WebFinger는
당분간 서버 측 WordPress 웹 UI에만 둔다. 로컬 중복 확인은 표준 WebFinger 조회를 쓰되,
404는 공개 조회에 없다는 뜻일 뿐 예약어 여부나 최종 저장 성공을 보장하지 않는다.
새 REST 경로, 별도 원장 구현, UNIQUE 이전은 이번 범위 밖이다.

| 용도 | 읽는 곳 | 쓰는 곳 |
| --- | --- | --- |
| 로컬 슬러그 | `repository.php`의 `get_by_handle`(Actors 경로·WebFinger), `handle_owner`(충돌 확인), 멘션 검색 | 로컬 생성·핸들 저장, 레거시 backfill |
| 로컬 acct | `primary_acct_address`(JMAP Account 라벨 등) | 생성·핸들 변경의 트랜잭션에서 `sync_local_acct_address`; WebFinger GET은 쓰지 않음 |
| 원격 검증 acct | `get_by_remote_acct`, 주소 검색·라벨 | `remote-discovery.php`가 검증한 뒤 기록; 원격 캐시는 타입별 키를 유지 |
| 예약 잔재 | 현행 조회 없음 | 현행 쓰기 없음; 업그레이드에서 로컬 과거 행만 정리 |

[RFC 7033 §4](https://www.rfc-editor.org/rfc/rfc7033.html#section-4)의 `resource`는
`acct:`로 제한되지 않는 URI다. 도메인이 권한을 가진 HTTPS Actor URI나 공개 프로필 URI도
조회 자원으로 삼을 수 있다. JRD의 `subject`·`aliases`·`links`는 따로 정하고 요청의 `rel`로
링크를 좁힐 수 있다. AP self 링크, 프로필 링크 외에 설계가 합의된 JMAP Session 발견 링크도
가능한 후보지만, 이 문서는 새 rel이나 JMAP 발견 경로를 정의하지 않는다.

1. **현행 유지:** Actor UNIQUE를 그대로 두고 조회와 주소 쓰기만 분리한다. 이관 위험은 적지만
   WebFinger에 노출하지 않는 Actor도 같은 슬러그를 못 쓰며, AP 밖의 링크는 다른 확장점이 필요하다.
2. **도메인 WebFinger 원장:** 정규화한 자원 URI에 도메인 범위 UNIQUE를 두고 Actor ID 또는 다른
   자원 참조와 JRD 투영을 둔다. 로컬 `acct:` 첫 확보가 우선이며 타입으로 나누지 않는다.
   원격 주소 캐시는 가져오지 않는다. Actor에 같은 preferredUsername을 허용하려면
   어떤 Actor가 공개 acct를 확보할지(미노출, 별도 주소)를 명시적으로 설정해야 한다.

이관한다면 먼저 도메인 원장에 살아 있는 로컬 매핑을 옮기고 중복과 불일치를 보고한다.
UI의 WebFinger 확인은 사전 안내이고 최종 저장은 원장의 UNIQUE로 판정한다. 슬러그 갱신과
새 acct 확보·옛 주소 해제는 같은 DB 트랜잭션에 넣어 충돌 시 모두 롤백한다.
이후 `/@slug`의 해소 규칙을 결정한 뒤에만 Actor UNIQUE를 뺀다. 멀티사이트에서 WebFinger가
꺼진 경우에도 `/@slug`가 작동한다면 그 사이트의 웹 경로 충돌은 별도로 막아야 한다.
웹 경로까지 제공하지 않는 슬러그에는 WebFinger 고유성을 강제할 이유가 없다.
