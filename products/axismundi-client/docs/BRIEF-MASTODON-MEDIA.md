# `/mastodon` 첨부 보기·재생 — 완료 범위와 백로그 (2026-12-31)

상태: **첫 슬라이스 완료**(푸시: `2b457e6` … `a7e94e5`). 참조는 Mastodon 5.0.4 웹 UI 소스
(`app/javascript/mastodon/components/media_gallery.jsx`, `components/status/attachments.tsx`,
`features/audio`, `features/video`, `features/ui/components/media_modal.tsx`). 아래 백로그는 **범위 밖으로
남긴 것**이다. `/mastodon`을 Mastodon 전용 클라이언트처럼 세부까지 복제하지 않기 위해 멈춘 지점이고,
결함 목록이 아니다.

## 1. 완료한 범위

| 첨부 | 피드 | 눌렀을 때 |
|---|---|---|
| 이미지 | `preview_url` 미리보기. 1장은 원래 비율, 2–4장은 3:2 | 라이트박스(원본은 여기서만 받음, srcset 없음) |
| 영상 1개 | 카드 안 플레이어. 누르기 전엔 파일 요청 없음, 포스터=`preview_url` | "Expand video" → 라이트박스에서 이어 재생(한 곳에서만 재생) |
| GIFV | 정지 미리보기 + "GIF" 배지 | 캐러셀에서 무음 반복 |
| 이미지·영상·GIFV 여러 개 | 갤러리. 영상 타일엔 길이 배지 | 누른 항목부터 캐러셀. API 배열 순서 유지 |
| 오디오 1개 | 카드 안 플레이어. 비주얼라이저는 CORS가 될 때만 | — |
| 여러 오디오, 섞인 첨부의 오디오 | 커버 + 음표 타일 | 외부 열기 |

결정과 근거:

- **첨부 순서**: AS2 `attachment`는 `@list`가 아니라 스펙상 순서가 없지만, Mastodon은 받은 배열 순서를
  `ordered_media_attachment_ids`로 저장하고 REST도 그 순서로 낸다. 배열 순서 = 표시 순서로 다룬다.
- **오디오는 캐러셀에 넣지 않는다**: Mastodon 미디어 모달도 `audio`는 그리지 않고(`return null`), 다른
  SNS 캐러셀 관례(이미지+영상만)와도 맞다.
- **여러 첨부는 첫 종류와 관계없이 최대 4개를 갤러리에 표시한다**: Mastodon은 첫 첨부가 영상·오디오면
  그것만 보여 주지만(나머지는 카드에서 사라짐), 연합으로 들어온 글의 첨부를 잃지 않으려고 갤러리로 둔다.
  캐러셀은 전체 배열에서 이미지·영상·GIFV를 가져오므로, 5번째 이후의 오디오·일반 파일은 이 UI에서 열 수
  없다(아래 `+N` 백로그).
  Mastodon 서버는 직접 올린 글에서 이미지와 영상·오디오를 섞지 못하게 막으므로(`images_and_video`),
  섞인 글은 다른 서버에서만 온다.
- **볼륨**: 오디오·영상 플레이어가 한 값을 공유한다(Mastodon `playerSettings`, `player-volume.ts`).

## 2. 미검증

- 실제로 섞인 첨부가 있는 원격 글에서의 타일 클릭. 카드의 `openMedia` 경로로는 확인했다(이미지 → 오디오 →
  영상 → GIFV, 영상에서 시작). 로컬 Mastodon은 섞인 글을 만들 수 없다.
- `play()`의 `NotAllowedError` 경로.
- 원본 이미지 실패 시 미리보기 폴백, 실제 RTL 동작.

## 3. 백로그 (범위 밖)

| 항목 | Mastodon 5.0.4 동작 | 지금 | 메모 |
|---|---|---|---|
| 피드 GIFV 재생 | 갤러리 타일의 `<video loop muted>`. 자동재생 설정이면 자동, 아니면 마우스를 올릴 때 재생 | 정지 미리보기 + "GIF" 배지 | 동작 줄이기·절약 모드 정책과 같이 정할 것 |
| 영상 전체 화면 | `requestFullscreen` + `f` 키 | 버튼 없음. WebView가 요소 전체 화면을 `not granted`로 거절 | Tauri 창 전체 화면(capability `core:window:allow-set-fullscreen`)으로, 복귀 동작까지 검증. Rust 재빌드 필요 |
| PiP | 페이지 안 자체 PiP(`deployPictureInPicture`). 브라우저 PiP는 별개 | 없음 | OS PiP(`requestPictureInPicture`)는 이 WebView에서 열리는 것까지 확인. 자체 PiP와 묶지 않는다 |
| 영상 프레임 이동 | `meta.original.frame_rate` | 25fps 고정 | core가 `frame_rate`를 읽어야 함 |
| 단축키 안내 토스트 | `HotkeyIndicator` | 없음 | |
| `unknown` 첨부 열기 | `remote_url \|\| url` | `url ?? preview_url`(연결 서버 프록시) | 여는 주소가 프록시 → 원격 서버로 바뀌는 동작이라 실제 샘플로 따로 확인 |
| 일반 파일 첨부(ZIP 등) | `unknown` 타일(BlurHash만) | 같은 수준 | REST에 `mediaType`·파일 이름·크기가 없다. 파일 행 UI는 `/activitypub`에서 `Document`를 직접 읽을 때 먼저 |
| 5개 이상 첨부의 `+N` | 해당 없음. 서버가 원격 글도 4개까지만 저장한다(`MEDIA_ATTACHMENTS_LIMIT = 4`, `activitypub/activity/create.rb`) | 피드는 4개까지(`slice(0, 4)`), 표시 없음 | Mastodon API 호환 서버용. 네 번째 타일 위에 `+N`(N = 캐러셀에서 볼 수 있는데 피드에 안 보이는 수, 오디오·파일 제외), 누르면 그 항목부터 캐러셀. 네 번째 타일이 오디오면 `+N`은 외부 열기와 구분해 첫 번째로 숨겨진 이미지·영상부터 캐러셀을 연다 |
| 여러 오디오 | 첫 번째만 재생 | 외부 열기 | 필요해지면 WordPress 7.1 `core/playlist`처럼 "트랙 목록 + 플레이어 하나". 여러 오디오를 실제로 자주 다루는 라우트에서 검토 |
