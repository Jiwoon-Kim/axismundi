# 클라이언트 릴리스 체크리스트

Store 제출(0.1.0 통과, `9PGJP91CH0GM`) 다음 릴리스부터 쓰는 목록. 인증 문구는 [STORE-CERTIFICATION-NOTES.md](STORE-CERTIFICATION-NOTES.md).
항목은 "배포 전에 확인"으로 미뤄 둔 것만 모은다. 검사하는 명령은 없다(convention).

## 라이선스 고지

- [ ] 앱에 들어간 브랜드 아이콘의 출처·라이선스를 **배포물 안에서** 볼 수 있게 한다(앱 정보 화면 또는 동봉 고지 파일). 지금은 소스 주석(`gui/src/app/app.config.ts`)에만 있다.
  - `misskey.svg`: Misskey Hub 브랜드 자료 "Monochrome SVG", © syuilo and Misskey Project, **CC BY-SA 4.0** — 저작자 표시와 라이선스 링크가 조건.
  - `mastodon.svg`: joinmastodon.org/branding 로고, 상표 지침 https://joinmastodon.org/trademark.
  - `wordpress.svg`: wordpress.org/about/logos, WordPress Foundation 상표(보증·제휴로 보이면 안 됨).
- [ ] 번들 폰트·라이브러리(Noto 이모지 서브셋, MapLibre 등)의 고지도 같은 곳에 모을지 함께 정한다.
  - `mfm-js@0.28.0`(MIT)과 의존성 `@misskey-dev/emoji-data@17.0.3`(**MIT AND CC-BY-4.0 AND Unicode-3.0**, 이모지 데이터): 이 둘도 고지 목록에 넣는다.

## 외부 서비스

- [ ] OpenFreeMap 이용 조건을 다시 읽는다(`/radio` 기본 배경지도).
- [ ] MapLibre를 올렸다면 `dist` 구조와 패키징된 앱의 worker 로드를 다시 확인한다(6.23.1에서 검증).
