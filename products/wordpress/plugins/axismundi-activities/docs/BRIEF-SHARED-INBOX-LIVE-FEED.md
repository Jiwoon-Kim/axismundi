# BRIEF: 공유 inbox = 로컬 라이브 피드(순번 투영 테이블)

상태: 설계 확정(2026-12-08 소유자), 구현 대기. 구현은 Codex, 검토·배포는 Opus.

## 왜

공유 inbox(`endpoints.sharedInbox`)의 GET 은 **우리 클라이언트가 CMS 없이** 서버가 가진 공개 항목을 읽는 로컬 라이브 피드다.
원격 서버가 읽으러 오는 걸 전제로 하지 않는다. 지금 리더(`axismundi_act_get_shared_inbox_page`, `includes/inbox.php`)는
로컬 inbox 멤버십이 있는 Public Activity만 내고 커서는 inbox 행 id 다. 이것을 아래 네 출처 전체로 넓힌다.

## 결정 (소유자)

1. **출처 넷, 색인 없이 원본에서.** `ax_object_index` 는 쓰지 않는다.
   | 출처 | 원장 | 출처 키 | 공개 판정(읽을 때) |
   |---|---|---|---|
   | `wp_posts` | `wp_posts` | `ID` | OP 공개 투영 판정(post=공개 투영 통과, attachment=`axismundi_op_core_attachment_visible`) |
   | 로컬 객체 | `wp_ax_local_objects` | `local_uuid`(또는 `id`) | `publicly_readable`·`object_status`·`deleted_at` + 문서 주소 |
   | Activity | `wp_ax_activities` | `id` | 감사 가능한 주소에 Public(`axismundi_act_audience_is_public`), **방향·inbox 멤버십 무관**(보낸 것 포함) |
   | 원격 객체 캐시 | `wp_ax_remote_objects` | **`object_uri_hash`** | 캐시 행이 현재 있고 활성, 문서 주소에 Public |
   - 원격 캐시의 행 `id` 는 만료 후 다시 가져오면 바뀐다. 그래서 키는 URI 해시다(Update 로 내용이 바뀌어도 URI 는 같다).
   - Activity 와 그 `object` 는 **각각 별도 항목**이다. 한쪽이 다른 쪽을 흡수하지 않는다.
   - wp_posts 객체는 Create 없이 **객체 그대로** 항목이 된다(`publish` = Public 주소로 본다).
2. **unlisted 포함.** `to` 든 `cc` 든 Public 이 명시돼 있으면 넣는다. 이 표면은 추천 타임라인이 아니라 서버가 기록한
   공개 항목을 읽는 곳이다. 탐색용 피드에서 unlisted 를 숨기는 것은 나중에 별도 정책으로 둔다.
3. **순서 = 서버에 기록된 순서.** `published`·`post_date(_gmt)` 는 순번에 관여하지 않는다(WP 는 발행일을 나중에 바꿀 수 있고,
   원격 `published` 는 2077 이 먼저, 1996 이 나중에 올 수 있다). 발행 시각 정렬은 나중에 CMS 층의 일이다.
4. **얇은 순번 투영 테이블.** 담는 것은 `seq`(AUTO_INCREMENT), 출처 종류, 출처 키뿐. 본문·상태·주소·`published` 를 복사하지 않는다.
   `(source_kind, source_key)` UNIQUE — 같은 출처 항목은 한 번만 순번을 받는다.
5. **순번은 위치만 정한다. 공개 여부는 읽을 때 원본에서 다시 판정한다.**
   - 비공개 전환·원본 행 삭제는 순번 행을 지우지 않고 읽을 때 걸러진다. 원격 캐시는 보존 시각이 지나도 purge가 삭제하기 전까지 읽는다(lease로 보존된 행도 포함). 순번을 다시 매기지 않는다.
   - 다시 공개되거나 같은 원격 URI 를 다시 가져오면 **원래 위치로** 돌아온다(UNIQUE 키 때문에 새 순번을 받지 않는다).
   - 영구 삭제된 wp_posts 는 원본이 없으니 자연히 안 나온다. 행 정리는 선택(남겨도 무해).
6. **최초 백필은 고정 순서 한 번.** `wp_posts` → 로컬 객체 → Activity → 원격 객체, 각 출처 안에서는 원장 ID 오름차순.
   - 이유: WP 객체가 코어라 먼저. 로컬은 객체 URI 가 있어야 Activity id 와 `object` 가 채워지니 객체 → Activity.
     원격은 보통 Activity 를 받고 그 `object` 를 나중에 가져오니 Activity → 원격 객체.
   - **과거의 실제 기록 순서를 복원하는 게 아니다.** 직접 가져온 원격 객체처럼 예외가 있다. 문서·주석에 "최초 1회 고정 순서"로 적는다.
   - 원격 캐시의 "ID 오름차순"은 백필 시점 행 `id` 기준(키로는 쓰지 않음).
   - 백필 대상은 **그 시점에 공개인 것만**이 아니라 출처 항목 전부여도 된다(읽을 때 거르므로). 단 아래 제외는 지킨다.
7. **백필 후에는 출처와 무관하게 등록되는 순서대로** 공통 순번. 같은 seq 공간 하나.

## 제외

- **업그레이더 ZIP 첨부**: `post_status=private` + `_wp_attachment_context=upgrader`. 코어가 이 메타를 `add_attachment`·`save_post`
  훅보다 먼저 쓴다(core `post.php` 5130 vs 5209 부근) → 등록 시점에 메타를 보고 건너뛴다. 백필에서도 제외.
- 리비전·자동저장·`auto-draft`, 공개 투영 대상 post type 이 아닌 것(지금은 post 와 attachment).
- 순번 등록은 공개 판정과 별개지만, **공개된 적이 없을 게 확실한 것**(위 둘)은 애초에 등록하지 않는다.

## 소유와 기록 지점

- **테이블과 리더는 Activities 소유**(Activities 가 OP 를 요구하므로 네 원장을 다 볼 수 있다).
- **주소는 이미 `/collections/{uuid}` 다.** 광고되는 `endpoints.sharedInbox` 는 `Axismundi_Act_Collections::fixed_path('/inbox')` →
  `/collections/{ax_ap_shared_inbox_uuid}`(GET·POST 둘 다 그 라우트), 옛 `/inbox` 는 별칭으로 남아 있다(스테이징 2026-12-08 둘 다 GET 200).
  GET 은 `axismundi_act_collection_shared_inbox_read` 필터 → OP `axismundi_op_get_shared_inbox` → Activities 리더. 새 리더는 이 경로에
  그대로 꽂으면 되고, **정식 주소와 별칭이 같은 페이지·같은 커서**를 내야 한다(감사에 포함). 컬렉션·페이지 `id` 는 정식 주소 기준.
  옵션 `axismundi_activitypub_bridge_shared_inbox_public`(GET 공개 여부)은 그대로.
- 기록 지점(새 순번):
  - Activity: `axismundi_act_activity_recorded`(repository.php).
  - 원격 객체: `axismundi_op_remote_object_observed`·`axismundi_op_remote_object_fetched`. 그 밖에 캐시에 쓰는 경로가 더 있으면 찾아서 같이(관리자 fetch 등). proxy 는 저장하지 않으니 해당 없음.
  - 로컬 객체: 생성 시점 hook 이 지금 없다 → OP `local-objects.php` 에 `do_action` 추가(전역 이름은 먼저 grep).
  - wp_posts: 새 행이 생길 때(`wp_insert_post` 계열, attachment 는 `add_attachment`). **처음 공개될 때가 아니라 원장에 생길 때** 순번 —
    순서 기준이 wp_posts ID 이기 때문. draft 도 순번을 받고 읽을 때 걸러진다.
- 등록은 멱등(`INSERT IGNORE` 또는 동등). 실패해도 원래 쓰기를 막지 않는다.
- 백필은 업그레이드 루틴에서 한 번(DB 버전 올림). 대량이면 배치로 나눠 재개 가능하게. 백필이 끝나기 전 생긴 새 항목이 백필 뒤 순번을
  받아야 하는지 앞서야 하는지: **백필 완료 후 실시간 등록 시작**이 단순하다. 동시에 돌려야 한다면 그 순서 규칙을 보고할 것.

## 읽기

- 커서는 seq 기반(내림차순, 최신 먼저). 지금 `r{id}` 커서 형식은 바뀌어도 된다(클라이언트 외 소비자 없음). 형식을 바꾸면 클라이언트 영향 보고.
- 한 페이지를 채울 때 걸러진 행은 건너뛰고 더 읽는다(지금 리더의 100행 스캔 방식처럼). 커서는 마지막으로 **본** seq.
- 항목 본문:
  - Activity: 지금처럼 `axismundi_act_collection_payload`(bto/bcc 제거 포함).
  - wp_posts·로컬 객체: OP 공개 투영 문서.
  - 원격 객체: 캐시 문서. 비공개 주소 필드는 지금 원격 표면 규칙대로.
  - 임베드 vs URI 만: 지금 컬렉션 기본 멤버 임베드 규칙을 따른다.
- 페이지 id 규칙(`ap-page-id-stable-members`): 같은 페이지 id 는 같은 멤버. 경계를 양쪽 다 페이지 id 에 넣는다.

## 확인 (끝났다고 볼 기준)

- 백필 후 네 출처의 공개 항목이 고정 순서대로 나온다(wp_posts 그룹 → 로컬 객체 → Activity → 원격 객체, 각 안에서 ID 오름차순).
- 이후 새 항목은 출처 무관 기록 순서로 맨 앞에 붙는다. `published` 를 과거·미래로 둔 항목도 기록 순서대로.
- 글 발행일을 바꿔도 위치 그대로.
- 공개 글을 비공개로 → 사라짐 → 다시 공개 → **같은 위치**. 만료된 원격 캐시 행이 lease로 남으면 표시. 행 삭제 → 사라짐 → 다시 fetch → 같은 위치.
- unlisted(cc 에만 Public) 항목이 나온다. bto/bcc 는 노출 안 됨.
- 업그레이더 ZIP 첨부는 순번 테이블에 없다.
- 감사는 known-positive 로 먼저 깨 볼 것(예: 키를 원격 `id` 로 바꾸면 재fetch 위치 테스트가 실패해야 함).

## 범위 밖

- 발행 시각 정렬·탐색 피드·unlisted 숨김 정책.
- CMS `/collections?context=edit` 보기, Bridge 송수신 기록 REST.
- 클라이언트 렌더(첨부 Image 항목으로 하는 렌더 작업은 이 피드가 나온 뒤).

## 구현 메모

- Activities DB v19의 `ax_ap_shared_feed`는 순번과 출처 키만 저장한다. 첫 백필은 잠금과 단일 트랜잭션으로 네 출처를 순서대로 넣는다. 실행 중 들어온 쓰기는 백필 완료 후 멱등 등록한다.
- Shared Inbox GET의 새 커서는 `s…`이다. 루트의 first와 next는 열린 경계, 응답 페이지 id는 서버가 서명한 양쪽 경계를 쓴다. 경계는 고정되지만 구간 안의 현재 공개 항목만 보인다. 이전 `r…` 링크는 루트부터 다시 열어야 하며, 개인 Actor Inbox의 커서는 바뀌지 않는다.
- 한 요청에서 최대 1,000개 후보를 스캔한다. 공개 항목이 드문 구간에서는 페이지가 덜 차거나 비어 있어도 next로 계속 갈 수 있다.
- 사이트 소유 `shared_inbox` 레지스트리 행으로 UUID를 옮기는 일은 별도다. 이 구현은 기존 옵션, IRI 및 POST 배달을 바꾸지 않는다.
