# Interop — WordPress REST (미디어 첫 슬라이스)

> [BRIEF-WP-REST-FIRST-SLICE.md](BRIEF-WP-REST-FIRST-SLICE.md)의 합격 흐름(목록 → 업로드 → 반환 id 로 다시 읽기)을 실제 사이트에서
> 잰 기록. 코어 동작의 근거는 wp-env 의 WordPress 7.1.2 소스, 사이트 상태는 SSH(읽기)·공개 REST 응답·클라이언트 IPC 로 확인했다.

2026-11-29 측정. 다시 재지 않은 값은 이 날짜의 값이다.

## 대상

```txt
사이트       https://designbusan.ai.kr — WordPress.com Atomic(nginx, X-ac 헤더), WordPress 7.1.5
퍼머링크     /%year%/%monthnum%/%day%/%postname%/  → REST 인덱스 https://designbusan.ai.kr/wp-json/ (Link 헤더로 발견)
계정         administrator, Application Password("Axismundi dev", 소유자가 만들어 앱에 직접 입력)
연결         WordPress 만(JMAP 체크 안 함). 같은 origin 에 axismundi/jmap 도 광고됨
업로드 한도  wp-admin "최대 업로드 파일 크기: 2 GB"(화면 표기). CLI php.ini 값은 웹 요청과 다를 수 있어 기록하지 않음
```

## 발견 (공개 GET /wp-json/, 자격증명 없음)

```txt
authentication.application-passwords.endpoints.authorization
             = https://designbusan.ai.kr/wp-admin/authorize-application.php   → Authorize Application 흐름 가능(후속)
namespaces   wp/v2 · axismundi/v1 · axismundi/activitypub · axismundi/nodeinfo · axismundi-dialogs/v1 · axismundi-geodata/v1
             · axismundi/jmap · axismundi-jmap/v1 · axismundi-media/v1 · jetpack/v4 · wpcom/v2 … (Jetpack·wpcom 다수)
크기         응답 본문 약 1 MB(라우트 목록 탓) — 발견 때 한 번만 읽는다. 다시 읽는 경로를 만들지 말 것
ap_session   REST 인덱스가 AP Session 을 광고하지 않음("ActivityPub Session: Not advertised"). 이 슬라이스와 무관, 메모만
```

## 목록 (`wp_media_list`)

```txt
헤더         X-WP-Total · X-WP-TotalPages 둘 다 옴. Link rel="next" 도 옴. CORS 는 세 헤더를 expose
             (공개 요청 실측: X-WP-Total 2838, per_page=2 → X-WP-TotalPages 1419)
페이지       per_page 25/50/100 그대로 쓰임(서버가 낮추지 않음). page=2 → "51 – 100 of 2836"
필터         media_type=application → 2건(gpx, pmtiles). media_type=image → 2824건. search=ai(이미지) → 163건
렌디션       media_details.sizes 의 source_url 이 사이트 도메인의 /wp-content/uploads/… 주소. 웹뷰가 바로 불러옴
```

### 관리자 화면과 개수가 다른 이유 — 비공개 첨부

wp-admin 미디어 목록 맨 위의 `axismundi-map.zip`(ID 10601)이 REST 목록에 없다.

```txt
상태         post_status=private, post_mime_type 비어 있음, post_parent 0, 2026-09-17 (SSH 로 읽음)
원인         /wp/v2/media 는 status 를 안 주면 inherit 만 돌려준다(class-wp-rest-attachments-controller.php 361행).
             wp-admin 목록은 private 도 보인다. WordPress Android 앱도 첫 항목이 ai-1 — REST 기본과 같은 결과
정체         wp-admin 플러그인 zip 업로드의 잔여물로 보인다: File_Upload_Upgrader 가 zip 을 private 첨부로 넣고
             2시간 뒤 upgrader_scheduled_cleanup → wp_delete_attachment 를 예약한다(class-file-upload-upgrader.php
             106·113행). 9월 것이 남은 걸 보면 그 정리가 돌지 않았다. 지울지는 소유자 판단(손대지 않음)
클라이언트   기본은 inherit 만(앱과 같음). 비공개를 보이려면 status=inherit,private — edit_posts 없으면
             400 rest_forbidden_status(sanitize_post_statuses). 권한 있을 때만 붙일 선택지로 후속
```

## 권한 (`wp_me`)

```txt
users/me?context=edit&_fields=id,name,capabilities → capabilities.upload_files = true (administrator)
```

`capabilities` 는 `$user->allcaps` 라 역할이 가진 권한만 담는다. 권한이 없는 역할(구독자)은 `false` 가 아니라 **키가 없다**.
`user_has_cap` 필터로 주는 권한·멀티사이트 슈퍼 관리자도 빠지므로, 키가 없으면 "모름"으로 두고 업로드 응답(403
rest_cannot_create)에 판정을 맡기는 구현이 맞다. 명시적 `false` 는 실제로 드물다. 구독자 계정 실측은 안 했다(사이트에
사용자를 만들어야 함).

## 업로드 (`wp_media_upload`, multipart)

| 파일 | 크기 | 결과 | 걸린 시간 | 저장 |
|---|---|---|---|---|
| `별빛 천문의 여신과 황금 아스트롤라베.png` (소유자가 고름) | 2.98 MB, 941×1672 | ready, ID 11003 | 재지 않음 | `2026/11/별빛-천문의-여신과-황금-아스트롤라베.png` |
| `큰 이미지 테스트.png` (노이즈 PNG) | 12.97 MB, 2400×1800 | ready, ID 11004 | 4.6 s(전송 + 다시 읽기) | `2026/11/큰-이미지-테스트.png` |

```txt
파일명       multipart 파트의 filename 에 UTF-8 그대로 → 한글 보존, 띄어쓰기만 "-" 로(sanitize_file_name).
             title.rendered 는 원래 이름(띄어쓰기 포함, 확장자 제외)
다시 읽기    업로드 직후 Rust 가 GET media/{id}?context=edit 로 확정 → ready. 상세 시트는 wp_media_get 으로 한 번 더 읽음
렌디션       두 파일 모두 sizes 7~8개가 응답에 있지만 **디스크엔 원본만 있다**: _wp_attachment_metadata 의 각 size 에
             "virtual": true. Atomic 은 서브사이즈 파일을 만들지 않고 요청 때 만들어 준다(메모리: Photon 렌디션 공백).
             그래서 12.97 MB 도 4.6 s — 서버 쪽 이미지 후처리가 거의 없다
```

### 30초 제한 — Atomic 은 4.6 s, 자체 호스팅(wp-env)은 18.4 s

`Client` 의 `timeout_global(30s)` 는 전송·서버 후처리·응답을 모두 묶는다(리뷰 P2). Atomic 은 렌디션을 가상으로 만들어 후처리가
짧으므로, 13 MB 로도 30 s 에 한참 못 미쳤다. 같은 파일을 자체 호스팅 WordPress 에서 다시 쟀다.

```txt
대상     로컬 wp-env http://localhost:8884 (WordPress 7.1.4, 환경 local, 앱 비밀번호 켜짐), admin, 테스트용 앱 비밀번호를
         wp-cli 로 만들어 연결(값은 기록하지 않음, "이 기기에 저장" 끔)
결과     ready, ID 43031, 18.4 s(전송 + 렌디션 생성 + 다시 읽기). 디스크에 실제 파일 6개 생성:
         150x150 · 300x225 · 768x576 · 1024x768 · 1536x1152 · 2048x1536 (2048 짜리만 8.8 MB)
```

2400×1800 하나로 30 s 의 60 % 를 썼다. 더 큰 이미지(2560 px 를 넘으면 `-scaled` 사본까지 만든다), 느린 호스트, 느린
업로드 회선이면 30 s 를 넘겨 응답 헤더를 못 읽고 `unknown` 이 된다 — 서버엔 저장됐는데 클라이언트는 결과를 모르는 경우다.
이 실측을 근거로 WordPress 미디어 업로드에만 30 s 전체 제한을 풀었다. 대신 연결 15 s, 요청 본문 전송 300 s, 응답 헤더 대기
180 s를 각각 적용한다. 전송 제한은 서버의 파일 크기 한도와 별개다. 예를 들어 실효 전송 속도가 1 MB/s면 약 300 MB를
전송하는 데 이미 300 s가 걸리므로, 서버가 더 큰 파일을 허용해도 클라이언트에서 먼저 시간 초과가 날 수 있다.
전송 중 시간 초과로 응답을 받지 못하면 `unknown`으로 표시하고 자동으로 재전송하지 않는다.

## 연결 전환 (GUI, 가짜 IPC 응답으로)

```txt
파일 선택 중 전환   선택 응답을 3 s 늦추고 그 사이 다른 연결로 → 핸들 해제, wp_media_upload 0회(두 번 확인)
상세 조회           행 클릭 → wp_media_get {connectionId, id} 1회, 같은 항목 다시 열면 0회
WP→WP 전환          WordPress 연결이 하나뿐이라 실측 못 함(목록을 즉시 비우는 코드만 있음)
```

## 정리할 것

- 테스트 첨부 ID 11004(`큰 이미지 테스트.png`, designbusan)와 ID 43031(같은 파일, wp-env)은 지운다 — 영구 삭제라 소유자 확인 후.
  ID 11003 은 소유자 이미지라 둔다.
- wp-env 의 "Axismundi client dev" 앱 비밀번호는 로컬 테스트용 — 필요 없어지면 wp-env 에서 폐기.
- `axismundi-map.zip`(ID 10601) 잔여물은 소유자 판단.
