# `/radio` 첫 슬라이스 — APRS-IS 읽기 전용 지역 피드 (2027-01-01)

상태: **구현 대기(Codex)**. 작성·리뷰·실측: Opus. 소유자 결정: Mastodon 다음, Misskey 전에 가볍게 하나.

소유자는 콜사인·자격증·무선국 허가가 없다. 이 슬라이스는 **인터넷에서 수신만** 한다. 송신 UI,
콜사인 입력, 장비 연결은 화면에 두지 않는다(나중에 별도 작업).

## 0. 출처 (구현 전에 다시 읽을 것)

| 내용 | 출처 |
|---|---|
| 로그인 줄, 포트, 서버 이름, `# logresp`, 필터, 줄 규칙 | https://www.aprs-is.net/Connecting.aspx · https://www.aprs-is.net/javAPRSFilter.aspx · https://www.aprs-is.net/APRSServers.aspx · https://www.aprs-is.net/ServerDesign.aspx |
| 패킷 정보 필드(DTI 표 5장, 위치 6·8장, 압축 위치 9장, 메시지 14장, 상태 16장) | APRS Protocol Reference 1.2(비공식, WB2OSZ 정리) `APRS12c.pdf`, https://github.com/wb2osz/aprsspec — README가 APRS101.PDF는 구현에 쓰지 말라고 한다. aprs.org 원본은 자동 요청에 403 |

아래 규칙은 위 문서에서 직접 확인한 것만 적었다. 문서에 없는 것은 "명시 없음"으로 표시했다.

## 1. 범위

**이 앱이 실제로 하는 일**: `/radio`는 무선 장비를 제어하지 않고 RF로 송신하지 않는다. APRS-IS 서버에 `pass -1`로
TCP 접속해 **받은 데이터를 화면(메모리)에 표시**하는 것까지다. 서버로 보내는 것은 로그인 줄과 필터 명령(`#filter`)
뿐이며, **APRS 패킷을 서버로 올리는 기능은 구현하지 않는다.** (APRS-IS는 "every packet … will be gated to or was
gated from RF"라고 가정하므로, 패킷 업로드는 송신과 같은 문제가 된다 — 이 슬라이스 밖.)

| 층 | 할 일 |
|---|---|
| core (`core/src/aprs_is.rs`, 새 모듈) | 로그인 줄 만들기, 한 줄 파싱(순수 함수), 최소 해석. 네트워크 없는 단위 테스트 |
| src-tauri (`gui/src-tauri/src/radio.rs`, 새 파일) | 수신 worker(TCP), 명령 `radio_start` · `radio_stop` · `radio_set_filter`, 이벤트 `radio-line` · `radio-status` |
| GUI (`gui/src/app/radio/`) | `/radio` 라우트 하나: 연결 상태, 지역 필터, 최신 패킷 목록, 행 펼침=원문 |

**빼는 것**: 지도, SQLite 저장, 송신, 콜사인·패스코드 입력, 장비(KISS/AX.25), Mic-E 해석, 압축 위치 해석,
객체·아이템·기상·텔레메트리 해석, 자동 재접속·백오프, 전체 피드(10152) 포트.

## 2. 접속 규칙 (출처 확인)

- 서버: 포트 **14580**(사용자 정의 필터 포트, "Recommended for Clients"). 10152 전체 피드는 쓰지 않는다.
  사용자가 **지역 프리셋에서 수동으로 고른다**(APRSServers.aspx 목록): Asia `asia.aprs2.net` · Europe/Africa
  `euro.aprs2.net` · North America `noam.aprs2.net` · South America `soam.aprs2.net` · Oceania `aunz.aprs2.net`.
  자동 위치 감지 없음.
  여기에 **`Worldwide (automatic server selection)` = `rotate.aprs2.net`** 하나를 **기본값이 아닌** 선택지로 더한다.
  콜사인 있는 사람 전용이 아니며 다른 프리셋과 똑같이 `pass -1`로 붙는다. 뜻은 "접속할 서버를 전 세계 풀에서
  고른다"이지 **전 세계 패킷을 받는다가 아니다**: 수신 범위 필터는 그대로이고, 가까운 서버로 붙는다는 보장도 없다
  (2027-01-01 부산에서 칠레 T2CHILE로 붙었다). 라벨·도움말 문구에 이 두 가지를 적는다.
  **접속 서버(어디로 붙나)와 수신 범위(어디 패킷을 보나)는 별개**다. 해외에서 부산 패킷을 볼 수도 있다.
- 로그인 줄 형식: `user mycall[-ss] pass passcode[ vers softwarename softwarevers[ servercommand]]`
  - `pass -1` = 수신 전용("-1 is used for receive-only"). 검증되지 않은 클라이언트는 패킷을 보낼 수 없다.
  - `vers`: 이름·버전 각각 **공백 없는 한 단어**. 이름은 `AxismundiClient`, 버전은 앱 버전(Tauri
    `app.package_info().version`).
  - 필터는 로그인 줄 끝에 `filter r/<lat>/<lon>/<km>`로 붙인다(문서가 로그인 줄을 선호).
  - 줄 끝 CR LF, 한 줄 최대 512바이트(CR LF 포함).
- **로그인 이름 = `AXISMUNDI`(소유자 결정 2027-01-01)**. 사용자 콜사인이 **아니라** 읽기 전용 접속에 쓰는
  **앱 식별자**이며, 지금은 **개발 검증용 접속 이름**이다. 상수 `RECEIVE_ONLY_LOGIN` 옆 영어 주석에 그렇게 적는다. 근거와 한계:
  - 문서는 `mycall`을 "your unique callsign-SSID"라고만 하고, 콜사인 없는 수신 전용 클라이언트가 무엇을 써야 하는지는
    **명시 없음**(aprs-is.net, aprsc 문서 모두). 로그인 규칙: 영숫자 ASCII, SSID 포함 9자 이하, 콜사인 부분 3자 이상,
    SSID 1–2자, `-0` 명시 금지. 규칙 검사 테스트를 붙인다.
  - `N0CALL`은 쓰지 않는다(소프트웨어의 미설정 자리표시로 알려진 이름. aprsc도 기본 ServerId `NOCALL`, 기본 송신국
    거절 `N0CALL*`·`NOCALL*`): aprsc 운영자 설정(`DisallowLoginCall`)으로 거절하는 서버가 있다(관측: T2CHILE 거절,
    T2HK 허용). aprsc 내장 금지 이름은 `pass` 하나뿐이다(`src/login.c`).
  - `AXISMUNDI`는 T2CHILE·T2HK 두 서버에서 `unverified`로 받아들여졌다. **관측일 뿐, 모든 서버가 허용한다는
    규칙이 아니다.**
  - 같은 이름의 unverified 접속이 여럿이어도 aprsc는 끊지 않는다(`login.c`: 중복 정리는 validated 클라이언트만).
- **동시 접속 미확인**: 여러 사용자가 같은 `AXISMUNDI`로 동시에 붙어도 모든 서버가 허용하는지는 확인하지 않았다.
  이 슬라이스는 **개발용 기본값**으로 쓴다. 배포(Store·릴리스) 전에 서버 운영 정책과 동시 접속을 따로 확인한다(§7).
- **로그인 거절**: `# Login by user not allowed` 등 `logresp` 대신 온 서버 주석을 `radio-status`의 `error`로 그대로
  화면에 보이고 연결을 닫는다. 다른 이름·다른 서버·임의 콜사인으로 **자동 재시도하지 않는다.**
- **자동 접속 없음**: 앱 시작이나 `/radio` 진입만으로 붙지 않는다. 사용자가 범위·서버를 보고 **Connect를 누를 때만** 연결한다.
- 서버 응답: 접속 직후 `# softwarename softwareversion` 한 줄, 로그인 뒤 `# logresp <call> <verified|unverified>, server <servercall>`.
  `#`으로 시작하는 줄은 주석(활동이 없을 때 주기적으로도 옴). keepalive 주기는 **명시 없음**.
- 필터 바꾸기: 연결 중에 `#filter r/<lat>/<lon>/<km>` 한 줄을 보낸다(문서 허용). 다시 접속하지 않는다.
- `r/lat/lon/dist`: 거리 km, 위경도 부호 있는 십진수(서·남 음수).
- 재접속 간격·연결 수·유휴 타임아웃: **명시 없음**. 그래서 자동 재접속은 하지 않는다(사용자가 버튼).
- 이용 규칙: 필터 포트 사용, "respect the resources of your fellow hams". 연결은 **화면이 열려 있는 동안 하나만**.

## 3. 한 줄 파싱 (core, 순수 함수)

입력은 서버가 보낸 한 줄(CR LF 제거 후 바이트). 패킷이 UTF-8이 아닐 수 있다(aprs-is.net WebSocket 절이
"non-UTF-8 packets" 때문에 바이너리로 보낸다고 함). **원문은 버리지 않는다.**

```rust
pub enum Line {
    Comment { text: String },          // starts with '#'; logresp parsed separately
    LoginResponse { call: String, verified: bool, server: String },
    Packet(Packet),
}
pub struct Packet {
    pub raw: String,            // lossy UTF-8 of the whole line, shown on expand
    pub lossy: bool,            // true if any byte was replaced
    pub source: String,         // before '>'
    pub destination: String,    // first element after '>'
    pub path: Vec<String>,      // remaining comma-separated elements before the first ':'
    pub info: String,           // after the first ':'
    pub kind: Kind,
}
```

- 헤더는 `SRC>DEST,PATH...:info`(TNC2 형식). `>`나 `:`가 없으면 `Packet`이 아니라 `Kind::Unparsed`로
  원문만 가진 패킷으로 낸다(줄을 버리지 말 것).
- 경로의 q construct(`qAC`, `qAR` …)와 그 뒤 게이트웨이는 **해석하지 않고** `path` 그대로 보여 준다
  (q construct 문서 미확인).
- `Kind`는 정보 필드 첫 글자 = Data Type Identifier(1.2 §5 표)로 정한다:

| DTI | Kind | 첫 버전 해석 |
|---|---|---|
| `!` `=` | `Position { messaging: bool(=), timestamp: None, .. }` | 비압축이면 위경도·심볼·주석 |
| `/` `@` | `Position { messaging: bool(@), timestamp: Some(7자 원문), .. }` | 같음, 시간 7자는 문자열 그대로 |
| `>` | `Status { timestamp: Option<7자>, text }` | 앞 7자가 `\d{6}z`면 timestamp |
| `:` | `Message { addressee, text, id: Option }` / `Ack` / `Rej` | 아래 |
| `` ` `` `'` `0x1c` `0x1d` | `MicE` | 해석 안 함 |
| `;` `)` | `Object` / `Item` | 해석 안 함 |
| `_` `#` `*` `$` | `Weather` / `RawGps` | 해석 안 함 |
| `T` | `Telemetry` | 해석 안 함 |
| `}` | `ThirdParty` | 해석 안 함 |
| `<` `?` | `Capabilities` / `Query` | 해석 안 함 |
| 그 밖 | `Other(char)` | — |

- **위치(비압축, 1.2 §6·§8)**: DTI(+timestamp 7자) 뒤가 `ddmm.hhN` 8자 + 심볼 테이블 1자 + `dddmm.hhE` 9자 +
  심볼 코드 1자 + 주석. 위도 첫 글자가 **숫자**일 때만 비압축으로 본다. 심볼 테이블 자리에 `/`·`\`·영문자로
  시작하면 압축 위치(13자 `/YYYYXXXX$csT`, §9)이므로 `Position { coords: None, compressed: true }`.
  위치 모호성(§6: 자리 숫자 대신 공백)은 공백을 `0`으로 바꿔 계산하고 `ambiguous: true`.
  위도 0–90, 경도 0–180, 분 < 60이 아니면 `coords: None`(원문 유지).
- **메시지(1.2 §14)**: `:` + 수신자 **9자(공백 채움)** + `:` + 본문. 본문 끝 `{xxxxx`(1–5자)는 메시지 번호.
  본문이 `ack<번호>`면 `Ack`, `rej<번호>`면 `Rej`. 수신자는 trim해서 저장.
- **상태(1.2 §16)**: `>` 뒤 선택적 `DHMz` 7자, 나머지 본문.

## 4. Tauri

- 선례는 `gui/src-tauri/src/mail_push.rs`의 `Worker`(취소 플래그 + `Drop`에서 멈춤). 같은 모양으로 std 스레드 +
  `std::net::TcpStream`, 읽기 타임아웃(예: 1초)마다 취소 플래그 확인. async 런타임을 새로 들이지 않는다.
- 서버 프리셋 목록은 **Rust에 둔다**(enum `Region { Asia, Europe, NorthAmerica, SouthAmerica, Oceania, Worldwide }` → 호스트).
  GUI는 region 이름만 넘긴다. 임의 호스트·포트를 받는 명령은 만들지 않는다(`gui/AGENTS.md`: GUI에 일반 네트워크 접근을 주지 않음).
  GUI 프리셋 라벨은 `radio_regions` 명령으로 받거나 TS 상수로 두되, 이름이 Rust enum과 어긋나면 테스트가 깨지게 fixture로 묶는다.
- worker는 **앱 전체에서 하나**. `radio_start(region, lat, lon, km)`는 기존 worker를 멈추고 새로 만든다.
  `radio_stop`은 소켓을 닫는다(`shutdown(Both)`). `radio_set_filter`는 연결 중이면 `#filter` 줄을 쓴다.
- 이벤트:
  - `radio-status`: `{state: "connecting"|"connected"|"loggedIn"|"disconnected"|"error", server?: string, verified?: bool, error?: string}`.
    `connected`=TCP 연결됨(배너 수신), `loggedIn`=`# logresp` 수신(이때 `server`·`verified`). logresp 전에 다른 `#` 줄이
    오고 서버가 닫으면 그 줄을 `error`로.
    서버가 연결을 닫거나 읽기 에러면 `disconnected`/`error`를 보내고 worker는 끝난다(재접속 없음).
  - `radio-line`: core `Line`을 직렬화한 모양(camelCase). 주석 줄도 보내되 GUI는 목록에 넣지 않는다.
- 512바이트 넘는 줄은 잘라서 `lossy`처럼 `truncated: true`를 붙여 낸다.
- 반환·이벤트 모양은 `Serialize` 구조체로 선언하고, 저장소 관례대로 Rust 테스트가 fixture JSON(`gui/src/app/radio/radio-line.fixture.json`)을
  쓰고 `*.spec.ts`가 같은 파일을 읽는다(`gui/AGENTS.md` "Verify").

## 5. GUI

- 라우트 `/radio`, 연결(connection) 없이 열린다(가드 없음). 레일 `destinations`에 항상 `Radio`(아이콘
  `cell_tower`)를 넣는다(소유자 결정 2027-01-01: 무선국·중계기 탑, 나중 송신까지 맞음).
- 이름: 레일·라우트는 `Radio`·`/radio`(나중에 우주기상·AIS·ADS-B 등 아마추어 무선이 아닌 수신 기능도 들어올 묶음).
  화면 제목은 `APRS-IS`, 부제는 **`Amateur radio · receive only`**. "Ham radio"는 쓰지 않는다(속칭; 정식 이름은 Amateur radio).
- 수신 범위(중심 위도·경도, 반경)와 서버 프리셋은 기존 GUI 설정처럼 `localStorage`에 저장한다
  (`settings/privacy-settings.ts` 선례: 저장 실패를 삼키지 말고 표시). 이 값은 **어디의 패킷을 볼지**이지 사용자의
  위치를 방송하는 것이 아니다 — 서버에는 필터로만 보낸다. 화면 문구에도 그렇게 적는다.
- **검증 프리셋 = 부산 50km + Asia 서버**. 저장된 값이 없을 때의 초기값으로 쓴다. 배포 기본값은 별도 결정(§7).
- 상단: 상태 칩(연결 중/TCP 연결됨/로그인됨·unverified·서버 이름/끊김/오류+서버 응답 원문), 서버 프리셋 선택, 위도·경도·반경(km) 입력(초기값 = 검증 프리셋 부산 `35.18`, `129.08`, `50`),
  연결/끊기 버튼(연결 중에는 서버 선택을 잠근다; 바꾸려면 끊고 다시 연결), 필터 적용 버튼(연결 중일 때 `radio_set_filter`). 입력 검증: 위도 −90–90, 경도 −180–180,
  반경 1–500km(상한은 우리 결정, 이용 규칙 취지).
- 목록: 최신이 위, **메모리에 최근 500개**(넘으면 오래된 것부터 버림 — 표시 범위 결정이지 거르기가 아님).
  행 = 받은 시각(로컬) · 송신국 · 종류 라벨 · 요약(위치면 위경도 소수 4자리, 메시지면 수신자:본문, 상태면 본문,
  나머지는 정보 필드 앞부분). 행을 펼치면 `raw` 전체와 path.
- 해석 못 한 종류도 목록에 넣는다(라벨 "Mic-E", "Object" …, 요약=정보 필드 원문).
- 상태 구분(`gui/AGENTS.md` "Every state is visible"): 연결 전 빈 상태, 연결 중, 로그인됐는데 아직 패킷 없음
  ("Logged in — no packets in this area yet"처럼 실패가 아님을 알 수 있게), 끊김, 로그인 거절(서버 응답 원문), 오류를
  각각 다른 문구로.
- 라우트를 떠나면 `radio_stop`(DestroyRef). 이벤트 listen은 onDestroy에서 해제(`files-page.ts:930` 선례).
- 문구는 영어(다른 라우트와 같음). Material 3, AXE 기준.

## 6. 테스트와 완료 기준

- core 단위 테스트(네트워크 없음), 줄 예시는 1.2 문서 예제를 헤더에 붙여 만든다:
  - `TEST1>APRS,TCPIP*,qAC,T2TEST:!4903.50N/07201.75W-Test 001234` → Position, 49.0583, −72.0292, 심볼 `/` `-`
  - `…:@092345/4903.50N/07201.75W>Test1234` → timestamp `092345/`, messaging true
  - `…:!4903.  N/07201.75W-`(§6 예제, 분의 100분위가 공백) → ambiguous true, 49.05·−72.0292. 모호성은 위도에서
    정해지고 경도에도 적용된다(§6). 경도에 숫자가 남아 있어도 허용
  - `…:=/5L!!<*e7>7P[`(§9 예제) 압축 위치 → compressed true, coords None
  - `…::WU2Z     :Testing{003` → Message, 수신자 `WU2Z`, id `003` / `::KB2ICI-14:ack003` → Ack
  - `…:>092345zNet Control Center` → Status with timestamp
  - 정보 필드가 `` ` ``나 `'`로 시작하는 줄 → MicE(해석 안 함, 예제는 실제 수신 줄에서 하나 골라 fixture로), `# aprsc 2.1.x` → Comment,
    `# logresp AXISMUNDI unverified, server T2HK` → LoginResponse, `# Login by user not allowed` → Comment(로그인 거절로 쓰임)
  - `>`나 `:` 없는 줄, 비 UTF-8 바이트가 섞인 줄 → 버리지 않고 `lossy`/Unparsed
  - 로그인 줄 생성: `user AXISMUNDI pass -1 vers AxismundiClient 0.1.0 filter r/35.18/129.08/50` + CR LF, `RECEIVE_ONLY_LOGIN`이
    로그인 규칙(9자, 영숫자, `-0` 금지)을 만족
- 세 스위트 모두 통과: `node --test "gui/src/**/*.spec.ts"`, `cargo test -q --lib --manifest-path core/Cargo.toml`,
  `cargo test -q --lib --manifest-path gui/src-tauri/Cargo.toml`. `ng build`은 `--output-path`를 스크래치로(
  `dist/gui`에 쓰지 말 것).
- **완료 = 실제 앱에서** 아래 단계를 따로 확인한다. 측정은 Opus가 CDP로 한다.
  1. TCP 연결 성공(배너 수신, 상태 `connected`)
  2. `# logresp AXISMUNDI unverified, server …` 수신(상태 `loggedIn`). 부산 50km에서 한동안 패킷이 없어도 여기까지면
     연결 실패가 아니다.
  3. 실제 패킷 수신. 부산 50km 기본값에서 안 오면 **확인할 때만** 반경을 넓힌다(기본값은 그대로).
  4. 필터를 바꾸면(예: 서울 `37.57/126.98/50`) 재접속 없이 들어오는 송신국이 바뀐다.
  5. 끊기·라우트 이탈 후 이벤트가 멈추고 소켓이 닫힌다.

## 7. 미결 (소유자)

1. ~~수신 전용 로그인 이름~~ → `AXISMUNDI`(앱 식별자) + `asia.aprs2.net`로 결정(2027-01-01). `N0CALL`은 일부 서버가 거절.
2. 반경 상한 500km가 적당한지.
3. **배포 기본값**: 저장된 값이 없을 때의 수신 범위·서버(지금은 검증 프리셋 부산 50km + Asia). 해외 사용자 기준을 따로 정한다.
4. **배포 전 확인**: `AXISMUNDI` 동시 접속과 서버 운영 정책(필요하면 aprs2.net 운영 측 안내 확인).

## 8. 작업 규칙 (Codex)

- 개발 창(`tauri dev`, CDP 9222)은 소유자 것이다. 닫기·재시작·새로 띄우기 금지. Rust를 바꿨으면 재빌드가 필요하다고
  보고만 한다.
- 커밋·푸시 금지(소유자가 말할 때만). 다른 라우트 파일은 레일 `destinations` 한 줄 외에 건드리지 않는다.
- 코드 주석 영어. 이 문서에 없는 해석(Mic-E, q construct 등)을 기억으로 채우지 않는다. 필요하면 범위 밖으로 남기고 보고.
- 이 슬라이스는 외부 서버에 **TCP 읽기 연결 하나**만 연다. 로그인 줄 외에 서버로 보내는 것은 `#filter` 줄뿐이다. 송신 기능은 넣지 않는다.
