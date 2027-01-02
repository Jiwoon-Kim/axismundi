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
| 답글 | `notes/children` | 상세 노트 30, 그 아래 단계는 5. 하나 더 요청하고(31·6) 이어 보기는 `untilId` |
| 리노트·인용 | `notes/renotes` | 30(31 요청), 이어 보기는 `untilId`. Renotes 탭을 처음 열 때 부른다 |

홈의 끝 판정은 Misskey Paginator 기본값(`safe`)대로 빈 페이지가 와야 끝이다.

스레드의 "더 있음"은 서버 응답으로만 정한다(2027-01-02, **NON-STANDARD**: Misskey 웹은 조상 10·답글 30·중첩 5에서
표시 없이 끊는다):

- **답글**: 보일 수보다 하나 더 요청해서 그 하나가 왔으면 더 있다(`Replies.more`). `notes/children`은 공개 범위·뮤트를
  쿼리에서 거른 뒤 개수를 자르므로 꽉 찬 페이지가 나중에 줄지 않는다. `repliesCount`로 끝을 정하지 않는다: 인용이 빠지고,
  이 계정이 못 보는 답글은 들어 있다(misskey.io 실측: 2인데 3개가 옴).
- **조상**: 보이는 맨 위 노트에 `replyId`가 있으면 그 위가 더 있다(`earlierNote`). 그 노트 id로 `notes/conversation`을
  다시 부른다. 그런데도 빈 답이 오면 "The note before this is not available."로 끝낸다.

### 리노트와 인용

Misskey API에는 둘의 타입이 따로 없다. 둘 다 `renoteId`가 있는 `Note`이고, 홈과 `notes/renotes`에 섞여 온다.
구분은 misskey-js의 `isPureRenote`와 같다: 글·CW·답글·파일·투표가 하나도 없으면 순수 리노트, 하나라도 있으면 인용.
(연합으로 나갈 때는 Misskey도 `Announce`와 `Create(Note)`로 나눈다. 조회 API만 합쳐져 있다.)

- **"더 있음"은 받은 페이지 그대로** 판단하고, `untilId`도 종류와 상관없이 마지막에 받은 노트다. 한 페이지가 인용뿐이어도
  순수 리노트가 더 있을 수 있다.
- **`renoteCount`로 끝이나 리노트 수를 정하지 않는다**: 인용이 들어 있고, 자기 리노트와 봇의 리노트는 빠진다
  (`NoteCreateService`; 로컬 실측: 35개를 만들었는데 18).
- **원본이 지워지면** 인용도 리노트도 남고 `renote`만 `null`이다(로컬 실측). 인용은 글을 그대로 보이고 상자 안에
  "Original note unavailable", 순수 리노트는 "Renoted by" 아래 "Original note unavailable".
- **문구는 "삭제됨"이라고 단정하지 않는다**(**NON-STANDARD**: Misskey 웹은 "Deleted note"): 앱이 아는 것은 `renoteId`는 있는데
  원본이 응답에 없다는 것뿐이다. 답하는 노트가 없을 때도 같은 문구를 쓴다.
- **승인과 무관하다**: 여기 인용은 Misskey가 준 참조일 뿐, FEP-044f의 인용 승인이 아니다. 카드 모양은 같아도 승인 상태를
  이 데이터에서 만들지 않는다(`/activitypub`은 참조와 검증된 승인을 따로 다룬다).

## 화면

- **홈**: 노트 카드(MkNote). 답글이면 답하는 노트를 위에 작게(MkNoteSub), 순수 리노트면 "Renoted by"
  줄과 리노트된 노트. 헤더의 시간이 노트를 연다(Misskey와 같음). 인용은 점선 상자 안의 작은 노트.
  "Renoted by" 줄 끝의 시간·공개 범위·로컬 전용 표시는 리노트한 노트가 아니라 **리노트 자체의** 것이다.
- **노트 페이지**: 답하는 노트는 바로 보이고, 그보다 위 노트는 "Show conversation", 답글은 "Show replies"를
  눌러야 불러온다(MkNoteDetailed와 같음). 요청 중에는 "Loading…"을 보이고, 빈 결과만 "No replies"로 쓴다
  (`repliesCount`가 있는데 비면 "No replies to show"). 답글 아래 답글은 그 가지의 "Show replies"를 눌러야 5개씩 읽고, 깊이 5까지 들여 쓴다.
  더 있으면 "Show earlier notes"·"Show more replies"가 남고, 끝이면 사라진다. 위로 더 불러와도 읽던 노트는 화면에서
  제자리에 있다. 실패하면 받은 것은 두고 버튼으로 다시 시도한다.
- **Renotes 탭**: 순수 리노트는 계정 한 줄(리노트 아이콘·이름·시간), 인용은 글이 보이는 작은 노트. 탭을 처음 열 때
  한 번 읽고, 탭을 오가도 받은 것을 둔다.
- **위치 유지**: 홈 목록은 서비스(`MisskeyHomeFeed`)가 들고 있고, 스크롤할 때마다 맨 위 행과 그 오프셋을
  기록해 돌아오면 같은 자리에 놓는다. 노트 두 단계를 거쳐 돌아와도 같다(2027-01-01 개발 창에서 측정).
- **아바타 장식·접속 상태**: 노트에 딸려 오는 `user`의 `avatarDecorations`·`onlineStatus`를 쓴다(추가 요청·권한 없음). 장식은
  모든 아바타에, 접속 상태 점은 Misskey 웹과 같이 노트 페이지의 글쓴이와 Renotes 탭의 계정 줄에만 붙인다. 점은 노트를 읽은
  때의 값이라 실시간이 아니다. `unknown`(숨겼거나 서버가 활동 시각을 모름)은 Misskey 웹과 같이 회색 점과 "Unknown"으로, 오프라인(빨강)과 구분한다.
  같은 장식을 여러 줄이 쓰면 읽는 동안 요청 하나를 나눠 쓴다(`MisskeyEmojiBytes`).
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
  - APNG: Misskey 커스텀 이모지에 흔하다(misskey.io 199개). misskey.io 미디어 서버는 `.apng`를
    `application/octet-stream`으로 준다(2027-01-01 실측, Misskey 웹의 미디어 프록시도 리다이렉트로 같은 원본에 닿고
    브라우저 `<img>`가 바이트로 판별할 뿐). 로더는 `image/apng`를 받고, 형식 표시가 없거나 octet-stream일 때만
    바이트 서명으로 래스터 6종 중 하나를 정한다. 형식을 밝힌 응답은 그 형식과 바이트가 맞아야 하고, SVG는 어느
    경우에도 읽지 않는다(`core/src/activitypub/images.rs` `raster_type`).
  - 리다이렉트: Misskey가 준 이미지 URL(아바타·이모지·첨부 썸네일)은 리다이렉트를 따라간다(`followRedirects`).
    misskey.io의 `avatarUrl`은 미디어 프록시라 307로 원본에 가고, 원격 이모지 일부는 301이다(2027-01-01 실측:
    원격 리액션 이모지 147개 중 301 4개, 403·무응답 각 1개). 단계마다 HTTPS·공개 주소 확인·최대 3단계는 로더가 그대로 건다.
    첨부를 눌러 여는 공용 뷰어에도 Misskey만 `followRedirects: true`를 넘긴다: 원격 사용자 첨부의 `url`은 프록시(307)라
    (실측 29/29) 없으면 피드 썸네일은 보이고 확대만 실패한다. Mastodon 뷰어 기본값은 그대로 꺼짐.
  - 읽는 동안은 이모지 높이의 빈 정사각형(`role="img"`, 이름은 `:name:`)만 두고, `:name:` 텍스트는 실패했거나 URL이
    없을 때만 보인다. 인라인 한도 2MB를 넘는 이모지(misskey.io `blobcats_drive` 5.96MB)는 텍스트로 남는다.
    큰 이모지를 위한 옵션(Misskey 전용 상한·눌러서 미리보기)은 넣지 않는다(2027-01-01 결정: misskey.io 14,720개 중
    한도에 걸린 건 하나뿐).
- 리노트한 사람의 이름은 `MisskeyUserName`(MkUserName: plain MFM + 그 사용자의 `emojis`)으로 그린다.
- 커스텀 이모지: 로컬 작성자는 서버의 `emojis` 목록(공개, 연결마다 한 번), 원격 작성자는 노트의 `emojis`를
  쓴다. 모르면 `:name:` 글자로 둔다(mfm-renderer `emojiCode`와 같음). 리액션 칩은 파서 없이
  `app-misskey-custom-emoji`만 재사용한다.
- 이름은 `parseSimple`(글자·이모지만, 한 줄)로 그린다. URL 4개 이상 접기 규칙도 이제 센다.

## 리액션

- 근거: MkReactionsViewer(.reaction).vue, MkReactionIcon.vue, use-note.ts(toggleReact·undoReact),
  use-note-capture.ts(onReacted·onUnreacted), check-reaction-permissions.ts, frontend-shared의 emoji-name.ts·emojilist.ts.
- 보기는 노트 읽기 권한만으로 된다(`reactions`, `reactionEmojis`, `myReaction`). 쓰기는 `write:reactions`가 있어야
  하고(새 연결의 기본 권한), Rust가 요청 전에 막는다(`misskey_react`·`misskey_unreact`). Access에서 뺀 연결은
  **리액션을 그대로 보여 주고 추가·삭제만 막는다**: 칩은 누를 수 없고, +/−/하트는 클릭·피커 없는 비활성 버튼이며
  이유(`MisskeyReacting.blocked`)를 툴팁(마우스·키보드 포커스 모두, `disabledInteractive`로 포커스 유지)과 aria-label로 보인다. 확인창도 재승인 권유도 없다(일부러 뺀 권한일 수 있음).
  권한 변경은 Access 한 곳에서만.
- **권한 없는 기능의 공통 규칙**(리액션이 첫 사례, Drive가 다음): 기능은 필요한 권한 이름만 안다. 요청 목록에 없으면
  그 동작만 막고 이유를 보인다. 화면 전체가 그 권한을 요구할 때만(예: `read:drive` 없는 Drive) 화면에 Access 안내.
- **서버가 거절했을 때**는 Misskey `error.code`로 나눈다(core `misskey::refusal`, src-tauri `WriteFailure`):
  `PERMISSION_DENIED` → `token`("The current token does not have …", 스낵바에 Access. 재승인하면 풀린다고는 안 함:
  승인 페이지가 그 버전이 모르는 이름을 버렸다면 같은 목록으로 다시 승인해도 같다), `ROLE_PERMISSION_DENIED` → `role`,
  `YOUR_ACCOUNT_SUSPENDED` → `suspended`, `RATE_LIMIT_EXCEEDED` → `rateLimited`, 나머지 → `failed`. Access는 `token`만.
- 연결: 누른 순간의 연결 id를 잡고, 변경·삭제 확인창을 거친 뒤에도 그 연결이 보이는 중일 때만 쓴다.
- 칩: 보이던 칩은 자리를 지키고, 나머지는 많은 순(같으면 jsonb 키 순서: 짧은 키 먼저, 그다음 바이트).
  타임라인은 16개, 상세는 전부. 내 리액션은 항상 보이고 표시된다. 누를 수 있는 칩은 이 서버의 커스텀 이모지(목록에
  아직 있는 것)와 Misskey 목록에 있는 유니코드 이모지뿐이다. 다른 서버의 이모지는 누를 수 없다. 커스텀 칩에도
  피커와 같은 사용 조건(local-only·민감·역할)을 적용한다(`canUseChip`). **NON-STANDARD**: Misskey 웹은 칩에서 이
  검사를 TODO로 남겨 둬서, 권한 없는 칩을 누르면 서버는 ❤로 바꿔 저장한다.
- 누르기: 내 리액션이 없으면 바로 추가. 있으면 "Really change/delete your reaction?"을 묻고 delete(→ 다르면 create).
  푸터 −는 묻지 않고 지운다. `likeOnly` 노트는 하트 버튼(❤️)과 개수만, 칩 없음.
- 이미지: 로컬 `:name@.:`는 서버 목록, 원격 `:name@host:`는 노트의 `reactionEmojis["name@host"]`. 이름이 같아도
  서버가 다르면 다른 이미지다. URL은 http/https만. 이미지 바이트 요청은 (연결, URL)마다 진행 중인 것 하나를
  같이 쓰고, Blob URL은 그리는 컴포넌트마다 만들고 해제한다.
- 피커: 작성 창의 피커(`EmojiPicker`)를 Misskey 출처(`MisskeyPickerEmojis`)로 연다. 커스텀 이모지는 열린 노트
  기준으로 거른다: local-only는 로컬 노트(리노트면 양쪽 다)에서만, 민감 이모지는 `nonSensitiveOnly` 계열에서 빼고,
  역할 제한은 내 역할이 맞을 때만. Recent는 연결별로 이 기기에(`axismundi.misskey.reaction-recent.{id}`).
- 이모지 팔레트(`emojiPalettes`·`emojiPaletteForReaction`)는 구현하지 않는다(2027-01-01 결정). Misskey 웹의 기기
  설정이고 API가 아니다: 레지스트리 백업·동기화는 앱 토큰이면 영역이 토큰 id로 고정돼(`i/registry/get.ts:46`)
  사용자가 Misskey 웹에서 만든 팔레트를 읽을 수 없다. 앱 자체 팔레트도 만들지 않는다.
- **피커의 크기**(2027-01-01 misskey.io 실측: 커스텀 이모지 14,720개·549그룹, 로컬은 1개라 안 보였음):
  - 피커는 메뉴를 열 때만 만든다(`matMenuContent`). mat-menu에 바로 넣은 내용은 메뉴를 안 열어도 노트마다 만들어져
    렌더러가 4.7GB까지 불고 창이 멈췄다.
  - 커스텀 그룹은 접힌 채 시작하고 펼칠 때만 그 그룹 타일을 그린다(`customFolded`, MkEmojiPicker의 폴더와 같음).
    유니코드 그룹을 그룹별 JSON으로 나눠 접어 둔 것과 같은 이유. Mastodon 작성 창은 지금처럼 펼친 채.
  - 검색은 커스텀 결과를 100개로 끊는다(`customSearchLimit`, MkEmojiPicker의 `max = 100`).
- 화면 반영: 서버가 받은 뒤 같은 노트의 화면 속 사본 모두에 적용한다(onReacted·onUnreacted). 쓰기가 끝나면(중간
  단계가 실패해도) 노트를 다시 읽어 서버가 실제로 저장한 리액션으로 덮는다(`read` 이벤트). 서버는 보낸 것과 다른
  값을 저장할 수 있다: `likeOnly`·권한 없는 이모지·민감 이모지는 ❤(ReactionService.ts 127–160행). 다시 읽기가
  실패하면 가정한 값이 남는다. 그 뒤에 읽어 온 사본은 서버 값에 이미 들어 있으니 다시 적용하지 않는다. 다른 계정의 리액션은 스트리밍이 없어 다음 읽기에 보인다.

## NON-STANDARD(지금 빠진 것·다른 것)

- **MFM 효과**: 효과(`$[spin]`, `$[x2]` 등 모든 `$[…]`)는 그리지 않고 안쪽 글만 보인다. `$[x2` 때문에
  접힌 노트가 한 줄일 수 있어 접힌 상자에 최소 높이를 줬다. 멘션·해시태그는 아직 링크가 아니다(프로필·태그
  화면이 없음). 이 서버로 가는 링크도 시스템 브라우저로 연다. 수식은 원문, 고양이 계정 nyaize 없음.
  URL 미리보기 없음.
- **리액션**: 누가 리액션했는지 툴팁(details)이 없고, 칩 애니메이션·효과음이 없다. 16개를 넘을 때 "More"는
  Misskey의 리액션 페이지 대신 노트를 연다(상세는 칩을 다 보임). "사용 가능한 리액션 먼저" 설정은 없다(Misskey
  기본값도 꺼짐). 피커는 앱의 피커다(MkEmojiPicker 레이아웃·고정 리액션·서버 쪽 기록 없음, 별칭 검색 없음).
  Reactions 탭은 아직 없다. 답글·리노트 버튼은 숫자만 보인다.
- **Renotes 탭의 인용**: Misskey 웹은 인용도 계정 카드로만 그려 리노트와 구별되지 않는다. 여기서는 글을 보인다. 둘을
  다른 탭으로 나누지 않고 서버 순서대로 한 목록에 둔다(나누면 인용뿐인 페이지가 "리노트 없음"처럼 보인다). 인용은
  Misskey와 같이 Replies에도 나온다(`notes/children`이 인용을 포함). 계정 줄은 프로필 화면이 생기기 전까지 링크가 아니다.
- **리노트 접기 없음**: Misskey 웹은 기본값(`collapseRenotes`)으로 내가 한 리노트, 내 노트의 리노트, 이미 리액션한 노트의
  리노트를 한 줄로 접는다. 여기서는 모두 펼쳐 보인다.
- **고양이 귀 없음**: `isCat` 계정의 아바타에 귀를 그리지 않는다.
- **스트리밍 없음**: 새 노트는 Refresh로만 온다. 받아 둔 목록과 겹치지 않으면(중간이 비었을 수 있음) 목록을
  새로 시작한다. Misskey는 스트림이 있어 이 빈틈이 생기지 않는다.
- **홈 탭만**: Local·Social·Global 탭, "이 사용자의 이전/다음 노트" 버튼, 원격 노트 경고는 아직 없다.
- **첨부 배너는 정보만**: 미리보기 안 되는 파일(ZIP, 텍스트 등)은 Misskey에선 이름을 누르면 내려받는다. 앱에서
  파일을 저장하려면 Rust 쪽에 따로 경로가 필요해서, 지금은 이름·형식·크기만 보인다. 민감 파일을 먼저 가리는
  것은 Misskey와 같다.
- **플레이어**: 비디오·오디오는 Mastodon 라우트에서 검증한 플레이어를 쓴다(Misskey 자체 플레이어 아님).
- **아이콘**: Tabler 대신 Material Symbols(`home`, `lock`, `mail`, 로컬 전용은 `public_off`).
- **중첩 답글은 펼칠 때만 읽는다**: MkNoteSub는 보이는 답글마다 그 답글을 자동으로 요청하고, 받은 답글도 같은 일을
  한다. 답글 30개·5갈래·5단계면 한 번에 2만 건이 넘을 수 있고, 로컬 310개 스레드(10×3×3×1×1)에서 "Show replies"
  한 번에 311건·18초였다(2027-01-02 실측). 여기서는 누름 한 번에 요청 한 번이다. 대신 대화를 따라 내려갈 때 가지마다
  눌러야 한다.
- **펼치기 버튼과 깊이 한도 링크**는 `repliesCount`가 있을 때만 보인다(MkNoteSub의 링크는 늘 보임). 이 숫자는 권유일
  뿐이라, 펼쳤는데 비면 "No replies to show"로 쓴다. 인용만 달린 답글에는 버튼이 없다.

## 검증 데이터

로컬 Misskey(2026.12.1, https://localhost:18892)에서 2027-01-01에:

- admin이 bob·alice를 팔로우했다(홈 타임라인이 비어 있었음). 되돌리려면 언팔로우하면 된다.
- bob이 CW "Beach photos" + 이미지 2장(첫 장 민감) 노트와, 민감 표시한 텍스트 파일 노트를 올렸다.
- 컨테이너의 `/misskey/files`가 root 소유라 Drive 업로드가 EACCES로 실패해서 `misskey`(991) 소유로 바꿨다.
  볼륨을 새로 만들면 다시 필요하다.
- admin이 커스텀 이모지 `axistest`를 등록하고, bob이 MFM 요소를 모은 노트("MFM check: …")를 올렸다.
- 2027-01-02 스레드 확인용으로 alice·bob이 "[thread test]" 노트를 올렸다: 직접 답글 65개, 답글 8개가 달린 답글,
  15개짜리 체인, 310개짜리 갈래 많은 스레드(10×3×3×1×1).
- 2027-01-02 리노트 확인용 "[renote test]" 노트: 순수 리노트 3개 뒤에 인용 32개(첫 페이지가 인용뿐), 리노트 없는 노트,
  원본을 지운 인용과 리노트.
- 2027-01-02 아바타 장식 확인용으로 장식 `axistest`를 등록하고 bob이 기울기·뒤집기·위치를 준 채 착용했다.
- 3단계 스레드는 처음 시드한 것(bob → alice 답글 → bob 답글)을 쓴다. 팔로우의 `withReplies`가 기본값
  false라서 남에게 단 답글은 홈에 나오지 않는다(서버 동작).
