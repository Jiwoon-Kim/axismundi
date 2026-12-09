# Microsoft Store listing — Korean (Korea)

<!-- Paste source for Partner Center > Store listing > 추가 Store 목록 언어 > 한국어. A listing language
     only, not a package language: the app's UI is English, so the manifest keeps en-us alone.
     Same claims as STORE-LISTING-en-US.md; screenshots are the same PNG files. -->

## 설명

```txt
Axismundi Client는 열린 소셜 웹을 위한 데스크톱 클라이언트입니다. Axismundi 플러그인을 쓰는 WordPress 사이트, ActivityPub 서버, JMAP 메일 서버 등 사용자가 고른 서버에 연결합니다. 앱 자체의 계정이나 서버는 없습니다.

앱 화면은 영어로 제공됩니다.

ActivityPub
• ActivityPub client-to-server로 내 Actor로 로그인합니다.
• Actor의 inbox, outbox, following, followers, liked 컬렉션과 사이트의 shared inbox를 둘러봅니다.
• 객체를 읽기 쉬운 카드나 원본 JSON-LD 문서로 엽니다.
• 게시물에 좋아요를 누르고 취소합니다.
• 초안을 내 컴퓨터에 보관했다가 outbox로 제출합니다.

WordPress
• WordPress REST API로 글, 미디어, 사용자, 댓글을 둘러봅니다.
• 미디어를 업로드합니다.
• Axismundi 플러그인이 관리하는 Actor, Activity, Object, Collection을 둘러봅니다.

메일, 연락처, 파일 (JMAP)
• Stalwart 같은 JMAP 서버의 메일을 읽고, 검색하고, 쓰고, 정리합니다.
• 연락처를 보고 편집하며, 파일을 둘러봅니다.

로그인에는 WordPress 애플리케이션 비밀번호나 JMAP 비밀번호를 쓰며, Windows 자격 증명 관리자에 보관합니다. 사용 통계는 수집하지 않습니다.

ActivityPub 클라이언트의 개념 증명으로 만든 초기 버전입니다. 읽기가 가장 완성된 부분이고, 쓰기는 제한적입니다.
```

## 제품 기능

```txt
ActivityPub client-to-server로 내 Actor로 로그인
Actor 컬렉션과 사이트의 shared inbox 피드
모든 문서를 카드와 원본 JSON-LD로 보기
게시물 좋아요와 취소
로컬 초안을 ActivityPub outbox로 제출
WordPress 글, 미디어, 사용자, 댓글
WordPress 미디어 업로드
JMAP 메일, 연락처, 파일
Windows 자격 증명 관리자에 로그인 보관
사용 통계 수집 없음
```

## 간단한 설명

```txt
ActivityPub, WordPress, JMAP 데스크톱 클라이언트. 고른 서버에 연결해 Actor와 컬렉션, 게시물을 둘러보고, 좋아요를 누르고, WordPress 미디어를 관리하고, 메일과 연락처, 파일을 읽습니다. 앱 화면은 영어입니다.
```

## 스크린샷 캡션

```txt
01  ActivityPub client-to-server로 읽은 내 Actor 프로필과 컬렉션
02  WordPress Actors 화면의 Actor와 식별 정보, 원장 기록
03  Activities 원장에 기록된 좋아요와 변경 불가 페이로드
04  WordPress 글과 스레드 댓글
05  사이트가 알고 있는 로컬·원격 Actor
06  JMAP 서버의 스레드 메일
07  연결 추가: WordPress, ActivityPub, JMAP 서비스 자동 발견
```

## 키워드

```txt
Fediverse
페디버스
ActivityPub client
WordPress ActivityPub client
JMAP mail client
Email client
Self-hosted
```

## 저작권 및 상표 정보

```txt
© 2026 Jiwoon Kim. GPL-3.0-or-later 라이선스. WordPress는 WordPress Foundation의 상표입니다.
```

## 추가 사용 조건

```txt
이 앱은 GNU General Public License 버전 3 이상으로 배포되는 자유 소프트웨어입니다. GPL이 표준 응용 프로그램 사용 조건보다 넓은 권리를 주는 경우 GPL이 적용됩니다. 소스 코드: https://github.com/Jiwoon-Kim/axismundi
```

## 개발자

```txt
Jiwoon Kim
```
