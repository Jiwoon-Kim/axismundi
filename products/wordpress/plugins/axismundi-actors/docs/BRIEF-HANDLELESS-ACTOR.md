# BRIEF: 핸들 없는 Actor가 정상 (SV 마무리, Codex용)

2026-12-14. 결정 소유자, 작성 Opus. 다음 Actors release train의 선행 작업이다(소유자: 릴리스 전에 이것부터).

## 0. 결정 (다시 묻지 말 것)

1. **구현 기준: WebFinger 없이 ActivityPub 프로토콜만으로 정상 처리된다.** 객체는 URI로 가리킨다. C2S Follow·Block 등은
   URI만 쓰고 핸들은 필요 없다. Mastodon 상호운용(핸들 없는 Actor는 찾기·표시가 어렵다)은 나중에 클라이언트 툴팁 가이드로
   다룬다 — 서버 조건으로 막지 않는다.
2. **User 가입 = 핸들 없는 공개 Person 자동 생성.** id·inbox·outbox·publicKey가 있고, 서명·배달·C2S 행동이 된다.
   핸들 등록은 온보딩에서 권하는 단계(필수 아님). 등록 후 변경은 되고 제거는 안 된다(BRIEF-HANDLE-SLUG-WEBFINGER 6절).
3. **Actor는 비공개 상태로 만들어지지 않는다.** 상태는 `public | disabled | tombstone`(V1, 2026-10-27 구현). 생성·가입·활성화
   어느 경로도 `disabled`를 고르게 하지 않는다. `disabled`는 생성 후의 명시적 정지(Disable 버튼)로만 남긴다.
4. "핸들 등록 = 활성화" 모델은 없어진다. `handle_locked_at`/`is_handle_locked()`를 **권한·행동·공개 판정 조건으로 쓰지 않는다.**
   (값 자체는 핸들 등록 시각 기록으로 남아도 된다 — 지울지는 조사 후 제안.)

## 1. 확인된 남은 자리 (Opus 실측, 2026-12-14)

| 자리 | 지금 | 바뀔 것 |
|---|---|---|
| `admin.php:172`, `:710` | 관리 화면이 `is_handle_locked()`인 Actor에만 열림, 아니면 활성화 폼 | 모든 살아 있는 Actor에 관리 화면. 핸들 칸은 비어 있을 수 있음(등록 권함 문구) |
| `admin.php:1190` 활성화 핸들러 | 핸들 등록 + Public/Disabled 선택 | 활성화 개념 제거. 핸들 저장은 핸들만 바꿈, 상태는 건드리지 않음 |
| 서명 | IMPLEMENTATION-VOCABULARY-REDUCTION: "핸들 없는 Actor는 서명 스냅샷도 거부" | 핸들 없는 공개 Actor도 키 공개·서명·배달 |
| `axismundi-activities/includes/follow-block.php:52` | 대상에 `is_handle_locked()`·핸들 요구 | 대상은 URI·상태(public)만 |
| `community-migration.php:15-16` | 핸들 요구 | Forum 제거와 같이 정리되면 삭제, 남으면 핸들 조건 제거 |
| 표시 `'@' . preferredUsername` | `acting-actor.php:158`, `admin-account-directory.php:66`, `admin.php:283/285/358/365/554`, `mention-search.php` | 핸들 없으면 `@` 없이 표시 이름, 그것도 없으면 Actor id(URI) |
| 가입 흐름 | 확인 필요 | User 생성 시 공개 Person이 생기는지, 생기지 않는 경로가 있는지 |

전역 bare-token grep으로 이 목록 밖의 `is_handle_locked`·`handle_locked_at`·`preferred_username` 조건 사용처를 먼저 모두 찾고,
각각 "조건(바꿈)/표시(바꿈)/기록(유지)"으로 분류해 보고서에 표로 남긴다. Calendar·Contacts의 사용처는 **분류만 하고 고치지
않는다**(재빌드 대상).

## 2. 감사 (known-positive 먼저)

- 새 User → Person `public`, 핸들 없음, Actor JSON-LD에 `publicKey` 있음·`preferredUsername`/`url` 없음.
- 그 Person이 C2S outbox로 Follow(대상 URI) → 수락 처리·배달 서명 성공(로컬 대상 두 Actor로).
- 핸들 없는 Actor를 Follow/Block 대상으로 → 성공.
- wp-admin: 핸들 없는 Actor 관리 화면 열림, `@`만 찍힌 표시 없음, 생성·활성화 경로에 Disabled 선택지 없음.
- 기존 핸들·WebFinger·소유권·JMAP Session 감사 유지.

## 하지 말 것

- C2S `Update(Person)` 구현(BRIEF-HANDLE-SLUG-WEBFINGER 7절, 별도).
- WebFinger 동작 변경, 핸들 제거 경로.
- Calendar·Contacts 수정.

## 3. Forum·Note 제거 뒤 참조 정리

소유자 결정(2026-12-14): `axismundi-forum`·`axismundi-note`는 폐기. Opus가 두 디렉터리를 git에서 지웠고(마지막 상태 태그
`archive/forum-note-2026-12-14`, 원격에 푸시됨), `.wp-env.json`·`tools/wp-env/stable/.wp-env.json`의 마운트도 뺐다.
이유: 클라이언트 C2S `Create(Note)`와 audience가 그 자리를 맡고, 두 플러그인은 감사와 판단에 드리프트만 낸다. **참고용으로
되살리지 말 것**(필요하면 태그에서 읽기만).

남은 참조를 정리한다(실측 목록, 전역 grep으로 빠진 것 확인):

| 종류 | 자리 | 할 일 |
|---|---|---|
| 실행 코드 분기 | Actors `includes/group-inventory.php:114`(forum 테이블), OP `includes/object-registry.php:377`(`axismundi_note_object_uri`), OP `includes/hashtag-archive.php:140-143`(`ax_note`) | 분기 삭제. 동작이 이미 `function_exists`/`post_type_exists`로 꺼져 있었는지 확인하고 보고 |
| 주석 | Calendar `includes/cpt.php:5`, Geodata `axismundi-geodata.php:30-33`·`includes/taxonomy.php:13`·readme, Bridge `axismundi-s2s-bridge-for-activitypub.php:208` | Calendar는 손대지 않음. 나머지는 사실과 다른 문장만 고침 |
| 릴리스 감사 | `tools/wp-env/audit-release-train.php:42`(Note DB 버전) | 항목 삭제 |
| 다른 플러그인 감사 | Activities `audit-audience`·`audit-c2s-outbox-http`·`audit-joint-attribution`·`audit-quote-outbound`, Actors `audit-actor-axis*`·`audit-principal-fixture-cleanup`·`audit-vocabulary`, Emoji `audit-emoji-outbound`·`audit-emoji-picker`, Notifications `audit-note-end-to-end`, OP `audit-collection-contracts`·`audit-hashtag*`·`audit-media-library`·`audit-object-registry`·`audit-object-relations`, Bridge `audit-community-review-admin` | Note·Forum을 **픽스처로만** 쓰면 OP 로컬 Object(C2S Create Note)나 Post로 바꾸고, Note·Forum **기능 자체**를 검사하면 그 감사나 케이스를 지운다. 바꾼 것·지운 것을 보고서에 표로 |
| 로컬 감사 등록 | `tools/wp-env/audits.json`(소유자 로컬, 커밋 안 함) | Forum·Note 항목을 빼되 **커밋하지 말 것** |
| 문서 | `docs/`·각 플러그인 `docs/`의 Forum·Note 언급 | 현재 구조를 설명하는 문서만 "제거됨(2026-12-14)" 한 줄. 기록성 문서는 그대로 |

- wp-env는 `.wp-env.json` 변경이 다음 `wp-env start`에 반영된다. 재시작이 필요하면 소유자에게 먼저 묻는다(클라이언트 E2E
  연결이 붙어 있을 수 있음). DB의 Forum·Note 테이블·글은 지우지 않는다.
- wp.org 공개 목록 처리(닫기 등)는 소유자 몫. 건드리지 않는다.
