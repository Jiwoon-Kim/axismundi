# Account 권한 슬라이스 1 기준선

2026-12-15. 서버 권한 구현 전, wp-env에서 UUID Account ID를 사용한다.
`AX_C2S_HTTP_ORIGIN=http://wordpress wp eval-file wp-content/plugins/axismundi-jmap/tests/audit-permission-crossing.php`
(CLI 컨테이너에서 UID 33:33). S3 감사와 HTTP 업로드는 실행하지 않는다.
실측 33개 중 26개 통과, 알려진 차이 7개.

| Fixture | 구현 전 실측 |
| --- | --- |
| A1 | 저자가 자기 Account에 쓸 수 있다. |
| A2 | 같은 Account에서 writer와 reader를 구분하고, 사이트 관리 권한만으로는 접근할 수 없다. 기존 위임은 개별 Destroy deny를 표현하지 못해 writer의 삭제가 실행된다. |
| A3 | 읽기 위임이 보이고 쓰기는 허용되지 않는다. Replace가 Account 상한을 넘지 못하는지에 대한 단언은 새 저장·판정이 필요하다. |
| A4 | 기준선에서는 공유 목록을 직접 조회할 수 있어도 미구독 공유 Account가 Session에는 나오지 않았다. 별도 투영 변경 이후 회귀 검사로 전환했다. |
| A5 | C2S 201이지만 Session 미노출, JMAP `accountNotFound`, Blob 접근 거부. 앞으로도 통과해야 한다. |
| A6 | 기존 설치의 구독자는 개인 Account를 유지하며 Todo가 자동으로 활성화되지 않는다. 새 설치의 빈 capability 검사는 별도다. |
| A7 | 기존 G 읽기와 S 쓰기를 함께 부여하면 L1만 수정된다. L2는 `forbidden`; S 회수 후에도 G 읽기와 Session 노출은 남는다. |
| A8 | 기존 G 쓰기의 JMAP 쓰기와 Blob 권한 판정은 성공한다. 같은 사용자의 C2S는 권한에서 403으로 거부된다. |
| 저장 API | 역할 저장·삭제, Account 역할 지정, 접근 부여·회수에 필요한 공개 PHP 함수 다섯 개가 아직 없다. |

기준선의 알려진 차이는 `[BASELINE]`으로 출력한다. 회귀 검사가 실패하면 명령도 실패하며,
새 접근 부여 API가 들어오면 알려진 차이도 더 이상 허용하지 않는다.

## 이관과 Session 노출 검증

기준선 Session은 공유 Account 후보를 수집할 때 구독된 목록만 봤다. 메서드 인가는 구독 여부와
독립이다. 설계의 `G ∨ S`를 미구독 공유에도 적용하면 기존 사용자 Session 바이트가 달라진다.
저장소 준비 커밋에서는 기존 투영을 보존했다. 별도 투영 커밋에서 미구독 공유 Account도
노출하고, A4 Session 단언을 회귀 검사로 옮겼다. 객체 조회 인가와 구독 값은 그대로 둔다.
공유만으로 노출되는 Account의 capability를 해당 공유 타입으로 제한한다. 이미 구독한
공유 Account에도 이 제한이 적용되지만, 직접 접근(G)이 있는 Account의 투영은 그대로다.
변경 후 교차 감사 36개 중 30개 통과. 남은 기준선 차이 6개는 저장 API 5개와 A2의 개별 삭제 거부다.

이관 전후에 같은 로컬 DB와 호스트 설정을 사용한다. 구독자·저자·관리자, Todo가 켜진
Account와 꺼진 Account, 미구독 공유 수신자를 포함한 픽스처 사용자 ID를
`AX_JMAP_COMPAT_USER_IDS`에 지정하여 `wp eval-file wp-content/plugins/axismundi-jmap/tests/entitlement-session-fingerprints.php`를
양쪽 리비전에서 실행한다. Session JSON의 필드 순서와 `state`를 포함한 SHA-256 지문이
모두 일치해야 한다. 이 도구는 Session 원문이나 자격 증명을 출력하지 않고 DB를 바꾸지 않는다.

**Known-positive (wp-env):** 임시 저자 Account의 Todo를 켜자 저자의 지문만 바뀌었다.
임시 구독자와 편집자의 지문은 같았다. 정책·Todo Account·Principal 픽스처 행을 원복하자
세 지문이 모두 처음 값으로 돌아왔다. 이 단언은 `audit-permission-crossing.php`에 있다.

**Session `state`:** 사용자 ID와 `state`를 넣기 전 Session의 canonical JSON을 SHA-256으로
해시한다. DB 버전과 Account revision은 직접 입력되지 않으므로, 투영의 값이 같다면 이관
자체가 `state`를 바꾸지 않는다. 별도의 바이트 지문은 필드 순서까지 검사한다.

**저장소 이관 실측:** 격리한 wp-env DB 복제본에서 Account 233개를 검사했다. `read`를
가진 WP 역할 5개를 `user`로 매핑하고, 기존 위임 1행을 기록했다(유효 quota 원본 0행).
업그레이드 시드에서는 기존에 opt-in이었던 Todo와 그 Principal 디렉터리를 기본 역할에서 뺀다.
이로써 초기 3,369개 덮어쓰기가, Todo가 켜져 있던 9개 Account의 허용 144행으로 줄었다.
Todo가 꺼져 있던 224개 Account에는 거부 행을 만들지 않았다. 새 설치의 기본 역할은 별도다.
두 번째 실행은 버전 마커를 보고 건너뛰었다.
관리자·저자·구독자와 기존 위임 수신자를 포함한 사용자 5명의 전후 Session 지문이 모두 일치했다.

이 검증은 **저장소 준비 단계**다. 라이브 인가와 Session 투영은 기존 데이터를 계속 읽고,
새 저장소 이관은 자동 실행하지 않는다. 판정 엔진을 전환하는 작업은 쓰기를 멈춘 상태에서
최신 기존 데이터를 이관하고 같은 비교를 다시 통과시켜야 한다. 그때는 양쪽에 동일한
공유 노출 규칙을 적용한 채 비교한다.

역할 고정·상속, Replace, 새 설치와 업그레이드 전후 비교, 실제 업로드 quota는 아직 이 기준선의
합격 판정 범위가 아니다.

**Quota 사용량 기반:** `Blobs\account_quota_bytes()`는 Account의 유효한 업로드와 참조에
포함된 blob ID의 합집합을 계산한다. 같은 Account의 중복 업로드·참조는 한 번만 세지만,
다른 Account는 자기 몫을 센다. 만료된 미참조 업로드와 미완료 데이터는 계산에서 빠진다.
`audit-blob-quota-accounting.php`는 바이트 저장이나 외부 연결 없이 이 규칙을 검사한다.
이 내부 집계는 접근 권한을 부여하지 않으며, 아직 JMAP Quota 메서드나 업로드 거부를 켜지 않는다.
이관 권한 목록에서 `Blob/set destroy`는 `jmapBlobReleaseUpload`이다. 사용자의 업로드
기록 해제와 서버의 물리 회수를 구분하며, 회수 자체에는 역할에 부여할 메서드 권한이 없다.

`Blobs\usage()`도 인가 성공 후 같은 집계를 호출한다. 집행 시에는 목적지 Account의
`with_account_quota_lock()`으로 한도 확인과 바인딩 기록을 함께 보호한다. Blob 내용 잠금보다
Account 잠금을 먼저 잡고, FileNode 복사처럼 바깥 트랜잭션이 있으면 커밋 또는 롤백까지
유지해야 한다. 감사에서는 서로 다른 DB 연결로 같은 Account에 두 증가분이 경합하는 경우를
재현한다. 이는 내부 잠금·경계값 검사이며, HTTP 업로드에 집행이 연결됐다는 뜻은 아니다.
