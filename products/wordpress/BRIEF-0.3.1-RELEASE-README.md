# BRIEF: AP 코어 4종 0.3.1 readme·Stable tag 정리 (Codex용)

2026-12-14. 결정 소유자, 작성 Opus. 대상: `axismundi-actors`, `axismundi-activities`, `axismundi-object-projections`,
`axismundi-s2s-bridge-for-activitypub`. 코드·버전 헤더는 이미 0.3.1(`25c7f0d`, 푸시됨). **이 브리프는 readme와 ZIP만.**

## 0. 결정·전제 (다시 묻지 말 것)

- 버전은 네 플러그인 모두 **0.3.1**(Actors도 0.4.0 아님 — 소유자: 1.0 전엔 크게 벌리지 않음).
- 기준선은 `f072ce4`(네 readme의 `Stable tag: 0.3.0` 시점). changelog는 **`git log f072ce4..HEAD -- <plugin>` 실제 diff에서**
  쓴다. 아래 3절 목록은 Opus가 아는 것일 뿐 — 빠진 것을 diff로 채우고, 목록에 있어도 diff에 없으면 빼라.
- 기존 changelog 관례 유지: 버전별 항목을 쌓는다(이전 버전 삭제 안 함). 사용자 관점 문장, 내부 이름·함수명 금지.
- 배포(스테이징·SVN)는 하지 않는다. 소유자 승인이 단계마다 따로 필요하다.

## 1. 할 일

1. 네 readme `Stable tag: 0.3.0` → `0.3.1`.
2. `== Changelog ==` 맨 위에 `= 0.3.1 =` 항목. Activities는 이미 0.3.1 항목(shared inbox 링크)이 있으니 거기에 더한다.
3. **설명 정합**: 본문(Description·FAQ)이 바뀐 동작과 어긋나는 문장을 고친다. 특히 Actors —
   "핸들을 등록해야 활성화/행동 가능", "Disabled로 생성", "Forum·Note" 언급 등.
4. **외부 요청 고지**(wp.org 체크리스트 3단 규칙, 메모리 `axismundi-wporg-submission-checklist`): 이번에 생긴 외부 요청 경로를
   해당 플러그인 readme에 적는다. 확인된 것:
   - C2S Follow·Block이 처음 보는 원격 Actor IRI를 받으면 그 Actor 문서를 가져온다(사용자 요청으로 촉발, 보내는 Actor 키로
     서명, `d6047a4`). Activities가 촉발하고 Actors가 가져온다 — 두 readme 어디에 어떻게 쓸지 기존 remote-follow 고지 문장과
     맞춰 정하고 보고.
5. `Requires Plugins` 헤더가 실재 슬러그만 가리키는지 확인(바꾸지 말고 보고만).
6. ZIP 4개를 `products/wordpress/_dist/`에 다시 만든다(제외: `docs/`, `scripts/`, `tests/` — 기존 규칙). 각 ZIP의
   readme `Stable tag`·헤더 `Version`이 0.3.1인지, 파일 수, sha256을 보고.
7. Plugin Check(stable wp-env 8885에 있음)로 네 ZIP을 돌려 ERROR 0을 확인. WARNING은 목록으로 보고(새로 `phpcs:ignore` 추가 금지 —
   리뷰어에게 먼저 보이는 신호).

## 2. 확인된 0.3.1 변경 (Opus 목록, diff로 검증·보충)

**Actors**
- 핸들은 선택. 가입하면 핸들 없는 공개 Person이 자동으로 생기고, 핸들 없이도 행동·서명·배달 가능. 핸들은 WebFinger 발견용 슬러그로
  바꿀 수 있지만 지울 수 없다. 새 Actor는 Disabled로 만들 수 없다.
- WebFinger acct가 현재 핸들을 따르고, 업그레이드 때 로컬 acct 주소를 다시 맞춘다(DB 42). 삭제된 Actor는 핸들을 남기지 않는다.
- 관리 화면: 핸들 중복 확인(자기 현재 핸들은 "현재 핸들"), `@도메인` 표시, WebFinger 링크. 핸들 없는 Actor도 관리 화면이 열린다.
- Actor 문서가 자체 서명 키의 `publicKey`를 Bridge 없이 싣는다.
- 핸들 없는 Actor는 프로필 URL·`preferredUsername`을 내보내지 않는다.
- (diff 확인 필요) 관리 메뉴 이름 Accounts→Actors, Actor 작성자 귀속 열·이관, 컬렉션 연결 관리, 시스템 Actor 역할.

**Activities**
- C2S Follow·Block을 Actor IRI만으로 받는다(핸들 불필요). 처음 보는 원격 IRI는 Actor 문서를 가져와 그 inbox로 배달.
- Bridge 없이도 로컬 Actor에게 직접 주소 지정된 Activity를 그 Actor의 inbox에 기록.
- 최소 Actors 버전 0.3.1.

**Object Projections**
- Bridge 없이도 로컬 Actor의 inbox를 광고(AP가 요구하는 `inbox`). 최소 Actors 0.3.1.
- 핸들 없는 Actor 투영에서 `preferredUsername`·`url` 생략.
- 폐기된 Note 연동 제거(사용자에게 보일 변화가 있으면).

**S2S Bridge**
- Actor `inbox`·`publicKey` 광고를 코어 플러그인에 넘기고, S2S 수신·원격 배달·`sharedInbox`만 맡는다. 서명 키·inbox 주소는 그대로.
- 최소 코어 버전 0.3.1.

## 3. 보고

- 네 changelog 최종 문장, 설명 문단 수정 전후, 외부 요청 고지 문장.
- ZIP 경로·sha256·파일 수, Plugin Check 결과.
- 로컬 커밋만(푸시·배포·SVN 없음).
