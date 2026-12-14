# BRIEF: 양자내성 키 교환 배지 (백로그)

2026-12-14. 결정 소유자, 작성 Opus. **백로그** — 우선순위는 AP 0.3.1 묶음 → FileNode → JMAP core 제출 뒤.
core 측정은 Codex, GUI 배지는 Opus.

## 0. 결정

- 로그인 화면·계정 연결 정보에 서버와의 TLS 키 교환이 양자내성(하이브리드)인지 **측정해서** 표시한다. 신뢰·홍보 목적.
- 문구는 범위를 넘지 않는다. **키 교환만** 양자내성이고 서버 인증(인증서·핸드셰이크 서명 ECDSA/RSA)은 고전 암호다.
  "양자내성암호로 보호됨"은 쓰지 않는다.
- 측정 근거에 따라 문구가 다르다:

| 근거 | 배지 | 툴팁 요지 |
|---|---|---|
| **실제 로그인/API 연결**의 협상 그룹 | 양자내성 키 교환 사용 | 이 연결은 X25519MLKEM768 하이브리드 키 교환. 녹화 후 나중에 해독하는 공격을 막음. 서버 인증서는 기존 방식 |
| 별도 탐색 연결만 측정 | 서버의 양자내성 키 교환 지원 확인 | 같은 설정으로 연결했을 때 서버가 지원함(확인 시각). 프록시 등 중간 장비가 있으면 실제 연결은 다를 수 있음 |
| X25519 등 고전 그룹 | 배지 없음(연결 정보에만 "기존 키 교환") | — |

## 1. 배경 (Opus 실측 2026-12-14)

- 클라이언트: rustls 0.23 `prefer-post-quantum`, 첫 kx 그룹 `X25519MLKEM768`(`core/src/http.rs:219` 테스트). HTTP는 ureq 3.5,
  WebSocket은 tungstenite(rustls).
- 서버: `openssl s_client -groups X25519MLKEM768:X25519` → designbusan.ai.kr(WP.com Atomic)·wordpress.com 모두
  `X25519MLKEM768` 협상. designbusan 인증서 키 ECDSA P-256, 핸드셰이크 서명 `ecdsa_secp256r1_sha256`, 사슬 GTS WR1→Root R1(RSA).
- 자체 호스팅 WordPress·Stalwart는 지원 여부가 서버마다 다름 → 가정 금지, 측정.

## 2. core (Codex)

1. **우선: 실제 연결에서 측정.** ureq 3의 connector/transport 체인에 rustls 연결을 감싸
   `ClientConnection::negotiated_key_exchange_group()`을 연결 단위로 기록할 수 있는지 조사하고, 되면 그 값을 세션
   (서버 origin별 마지막 관측값 + 시각)으로 GUI에 노출. JMAP WebSocket(tungstenite)도 같은 방식이 되면 포함.
2. **안 되면 탐색 명령.** 같은 crypto provider·`rustls-platform-verifier`로 핸드셰이크만 하고 그룹 이름을 돌려주는
   명령(인증서 검증 실패면 오류, 검증 우회 금지). 이 경우 GUI는 "지원 확인" 문구를 쓴다.
3. 반환값: `{ group: "X25519MLKEM768" | "X25519" | …, measured: "connection" | "probe", at }`. 어느 경로가 됐는지 보고.
4. 테스트: 그룹 이름 매핑, probe 경로의 검증 실패 처리. 네트워크 테스트는 로컬 TLS 서버 픽스처로.

## 3. GUI (Opus)

- 로그인 화면 서버 칸 옆, 계정 연결 정보(설정)에 M3 assist chip 또는 아이콘+라벨. 툴팁·접근성 라벨에 위 표 문구.
- `measured`에 따라 문구 분기. 값이 없거나 고전 그룹이면 배지 없음.
- ko/en 문자열. "인증서도 양자내성"으로 읽힐 표현 금지.

## 하지 말 것

- TLS 설정 변경(그룹 순서·X25519 폴백 제거 등), 인증서 검증 우회.
- 서명(ML-DSA) 관련 주장. AP HTTP 서명(RSA)은 이 배지와 무관.
- 개발 창 재빌드는 소유자에게 먼저 묻기.
