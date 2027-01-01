# Misskey 노트 읽기 — 홈·노트·스레드

`/misskey` 라우트의 첫 읽기 흐름이다. 연결·권한은 [DESIGN-MISSKEY-CONNECTION.md](DESIGN-MISSKEY-CONNECTION.md)를 따른다.
기준 소스는 Misskey 2026.12.1 `packages/frontend`(MkNote, MkNoteDetailed, MkNoteSub, MkSubNoteContent,
MkMediaList, MkMediaImage, MkCwButton, MkPoll, `utility/paginator.ts`, `frontend-shared/js/collapsed.ts`)다.

## 경계

- Misskey 엔티티(`Note`, `UserLite`, `DriveFile`)를 그대로 읽는다. Mastodon `Status`나 ActivityStreams로
  바꾸지 않고, Mastodon 리더와 해석·렌더러를 나누지 않는다(`core/src/misskey_notes.rs`,
  `gui/src/app/misskey/notes/`).
- Mastodon 쪽에서 재사용하는 것은 검증된 표시 부품뿐이다: 미디어 뷰어, 비디오·오디오 플레이어, blurhash,
  `read_ap_image` 이미지 로더, 스크롤 anchor. 노트·스레드 구조는 Misskey 방식으로 간다.
- 권한은 `read:account` 하나로 충분하다. `notes/timeline`만 `read:account`를 요구하고, `notes/show`,
  `notes/conversation`, `notes/children`은 로그인이 필요 없는 공개 엔드포인트다(토큰을 붙여도 그대로 동작).

## API

| 화면 | 엔드포인트 | 인자 |
|---|---|---|
| 홈 | `notes/timeline` | 첫 페이지 15, 다음 페이지 30(`untilId`), `withRenotes: true` |
| 노트 | `notes/show` | `noteId` |
| 대화(조상) | `notes/conversation` | 노트가 답하는 노트의 id. 가까운 것부터 오므로 뒤집어서 위→아래 |
| 답글 | `notes/children` | 상세 노트 30, 그 아래 단계는 5 |

끝 판정은 Misskey Paginator 기본값(`safe`)대로 빈 페이지가 와야 끝이다.

## 화면

- **홈**: 노트 카드(MkNote). 답글이면 답하는 노트를 위에 작게(MkNoteSub), 순수 리노트면 "Renoted by"
  줄과 리노트된 노트. 헤더의 시간이 노트를 연다(Misskey와 같음). 인용은 점선 상자 안의 작은 노트.
- **노트 페이지**: 답하는 노트는 바로 보이고, 그보다 위 노트는 "Show conversation", 답글은 "Show replies"를
  눌러야 불러온다(MkNoteDetailed와 같음). 요청 중에는 "Loading…"을 보이고, 빈 결과만 "No replies"로 쓴다. 답글 아래 답글은 MkNoteSub처럼 자동으로 5개씩, 깊이 5까지 들여 쓴다.
- **위치 유지**: 홈 목록은 서비스(`MisskeyHomeFeed`)가 들고 있고, 스크롤할 때마다 맨 위 행과 그 오프셋을
  기록해 돌아오면 같은 자리에 놓는다. 노트 두 단계를 거쳐 돌아와도 같다(2027-01-01 개발 창에서 측정).
- **경고·민감**: CW는 MkCwButton("Show content" + 글자 수·파일 수·인용·투표). 민감 표시는 노트가 아니라
  **파일마다** 붙는다(`isSensitive`). 기본 설정(`nsfw: 'respect'`)대로 민감 파일만 blurhash 위
  "Sensitive / Click to show"로 가리고, 누르면 보이며, 보인 뒤에는 숨기기 버튼이 있다.
- **미디어**: 브라우저가 표시할 수 있는 형식(FILE_TYPE_BROWSERSAFE)만 그리드에, 나머지는 배너. 그리드는
  1·2·3·4·많음 배치(MkMediaList 스타일). 이미지를 누르면 공용 뷰어가 그 노트의 이미지들만 연다.
  Misskey의 lightbox가 이미지만 받듯, 비디오와 오디오는 제자리에서 재생한다.
- **Drive 필드 보존**: 노트의 파일은 `DriveFile` 모양 그대로 두고 `folderId`·`md5`·`size`·`createdAt`·
  `userId`도 직렬화한다. 나중 Drive 화면이 같은 타입을 읽는다. 폴더 탐색·업로드 모델은 아직 설계하지 않았다.

## MFM

- `/misskey`에서만 해석한다. Misskey API가 준 노트의 `text`·`cw`와 이름이다. `/mastodon`은 서버가 준 HTML을,
  `/activitypub`은 자기 규칙을 쓰고, 서버 이름이나 글 모양만 보고 MFM이라 추측하지 않는다. 나중에
  `/activitypub`이 `text/x.misskeymarkdown`으로 명시된 원문을 다루게 되면 그때 이 렌더러 재사용을 본다.
- 파서는 Misskey가 고정한 `mfm-js@0.28.0`(의존성 `@misskey-dev/emoji-data@17.0.3`)이다. npm 무결성 해시가
  Misskey 2026.12.1의 `pnpm-lock.yaml`과 같은 것을 확인했다.
- 파서 노드를 Angular 템플릿으로 그린다(`mfm/mfm.html`). 원문을 HTML로 넣지 않는다. 링크는 http/https이면서
  사용자 정보가 없을 때만 `openUrl`로 연다. 이모지 이미지는 `read_ap_image`로 읽는다.
- 커스텀 이모지: 로컬 작성자는 서버의 `emojis` 목록(공개, 연결마다 한 번), 원격 작성자는 노트의 `emojis`를
  쓴다. 모르면 `:name:` 글자로 둔다(mfm-renderer `emojiCode`와 같음). 리액션 칩은 파서 없이
  `app-misskey-custom-emoji`만 재사용한다.
- 이름은 `parseSimple`(글자·이모지만, 한 줄)로 그린다. URL 4개 이상 접기 규칙도 이제 센다.

## NON-STANDARD(지금 빠진 것·다른 것)

- **MFM 효과**: 효과(`$[spin]`, `$[x2]` 등 모든 `$[…]`)는 그리지 않고 안쪽 글만 보인다. `$[x2` 때문에
  접힌 노트가 한 줄일 수 있어 접힌 상자에 최소 높이를 줬다. 멘션·해시태그는 아직 링크가 아니다(프로필·태그
  화면이 없음). 이 서버로 가는 링크도 시스템 브라우저로 연다. 수식은 원문, 고양이 계정 nyaize 없음.
  URL 미리보기 없음.
- **리액션 없음**: 리액션 칩과 Renotes·Reactions 탭은 리액션 단계에서 붙는다. 푸터는 숫자만 보이고 버튼은
  아직 아무것도 쓰지 않는다.
- **스트리밍 없음**: 새 노트는 Refresh로만 온다. 받아 둔 목록과 겹치지 않으면(중간이 비었을 수 있음) 목록을
  새로 시작한다. Misskey는 스트림이 있어 이 빈틈이 생기지 않는다.
- **홈 탭만**: Local·Social·Global 탭, "이 사용자의 이전/다음 노트" 버튼, 원격 노트 경고는 아직 없다.
- **첨부 배너는 정보만**: 미리보기 안 되는 파일(ZIP, 텍스트 등)은 Misskey에선 이름을 누르면 내려받는다. 앱에서
  파일을 저장하려면 Rust 쪽에 따로 경로가 필요해서, 지금은 이름·형식·크기만 보인다. 민감 파일을 먼저 가리는
  것은 Misskey와 같다.
- **플레이어**: 비디오·오디오는 Mastodon 라우트에서 검증한 플레이어를 쓴다(Misskey 자체 플레이어 아님).
- **아이콘**: Tabler 대신 Material Symbols(`home`, `lock`, `mail`, 로컬 전용은 `public_off`).
- **깊이 한도 요청**: MkNoteSub는 깊이 한도에서도 답글을 요청하고 보이지 않는다. 여기서는 그 요청을 하지
  않는다.

## 검증 데이터

로컬 Misskey(2026.12.1, https://localhost:18892)에서 2027-01-01에:

- admin이 bob·alice를 팔로우했다(홈 타임라인이 비어 있었음). 되돌리려면 언팔로우하면 된다.
- bob이 CW "Beach photos" + 이미지 2장(첫 장 민감) 노트와, 민감 표시한 텍스트 파일 노트를 올렸다.
- 컨테이너의 `/misskey/files`가 root 소유라 Drive 업로드가 EACCES로 실패해서 `misskey`(991) 소유로 바꿨다.
  볼륨을 새로 만들면 다시 필요하다.
- admin이 커스텀 이모지 `axistest`를 등록하고, bob이 MFM 요소를 모은 노트("MFM check: …")를 올렸다.
- 3단계 스레드는 처음 시드한 것(bob → alice 답글 → bob 답글)을 쓴다. 팔로우의 `withReplies`가 기본값
  false라서 남에게 단 답글은 홈에 나오지 않는다(서버 동작).
