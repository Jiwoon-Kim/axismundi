# NOTES — `/maps` 라우트 준비 메모

2027-01-01 대화에서 나온 키워드와 참고 링크를 모아 둔 것이다. 설계 문서가 아니고, `/maps`
라우트를 잡을 때 꺼내 볼 재료다. 표시한 것만 검증했다. 나머지는 대화에서 나온 주장이라, 구현 전에
원문을 다시 확인한다.

```txt
검증함       이 저장소에서 실측했거나 원문을 직접 읽은 것
확인 안 함   대화(GPT 답변)에서 나왔지만 원문을 읽지 않은 것
```

관련 문서:

- [DESIGN-CONNECTION-DISCOVERY.md](DESIGN-CONNECTION-DISCOVERY.md): OGC API는 레인 A. 제품 역할은 미정, 보류.
- [BRIEF-RADIO-APRS-IS.md](BRIEF-RADIO-APRS-IS.md): `/radio` 수신 범위.
- `products/wordpress/plugins/axismundi-geodata/docs/map-strategy.md`, `geodata-standards.md`:
  서버(플러그인) 쪽 지도 전략. 제공자는 `none`(기본)·`osm`(관리자 전용)·`custom_raster`·`pmtiles`.

## 0. 정해진 것

- **Radio는 신호, Maps는 공간.** APRS 수신국은 양쪽에 보일 수 있지만, 수신 연결은 Radio만 연다.
  Maps가 같은 피드를 또 열지 않는다.
- **서비스 중심 라우팅.** WordPress가 OGC API를 호스팅해도 표시는 `/maps`에서 한다. `/wordpress`는
  그 플러그인의 설정과, 글과 공간 객체의 연결만 다룬다.
- **Maps는 OGC 전용이 아니다.** 데이터 출처(OGC API, GeoJSON/JSON-FG, GPX/KML, GeoRSS, PMTiles,
  APRS, AIS/ADS-B, 위성 궤도)와 지도 표현(레이어)을 분리한다.
- **공용 뷰어는 이미 있다.** 위치: `gui/src/app/map/`.
  - 베이스맵·레이어·선택·톤·투영을 입력으로 받는다. 뷰어 자체에는 기본 베이스맵이 없다.
  - 커밋: 751f5ac(뷰어), 399e497(레이어 추가·삭제, 스타일 제한 시간), 5399be8(지구본).
  - 레이어를 새로 만들 때 `/radio`를 본보기로 삼는다.
- **첫 `/maps` 슬라이스 후보.** 공개 OGC API Features 서비스 하나를 URL로 등록 → 컬렉션 선택 →
  지도에 표시. 계정·인증·프로젝트 저장은 처음부터 설계하지 않는다.
- **하고 싶은 것(소유자).** 내 위치(GPS)와 지형. 둘 다 `/maps`에서 카메라 정책·위치 정책과 함께
  설계한다. `/radio`에 지형을 넣을지, 어느 DEM 공급자를 쓸지는 아직 후보다(§2, §3).

## 1. 내 위치(GPS)

정할 것:

- 요청 시점. 버튼을 누를 때만 요청하고, 자동으로 요청하지 않는다.
- 권한 흐름. Windows 위치 권한과 WebView2 `navigator.geolocation`. Tauri 안에서 어떻게 묻는지
  실측해야 한다.
- 좌표를 어디까지 쓰는지.
  - 지도 표시만 하는가?
  - 저장하는가?
  - `/radio` 범위에 적용하는가? **APRS-IS 필터는 좌표를 서버로 보낸다.**
  - 정밀도는 소수점 몇 자리에서 자르는가?
- 온라인 베이스맵이 켜져 있으면, 위치로 이동한 뒤의 타일 요청이 대략적인 지역을 공급자에게 드러낸다.
  `No basemap`에서도 버튼이 작동해야 한다.

## 2. 지형(Terrain)

- **표현 방식 네 가지.** 서로 독립이고 겹칠 수 있다.
  - Flat(없음)
  - Hillshade(음영)
  - 3D Terrain(표면 변형)
  - Contours(등고선)
- **베이스맵과 DEM 소스는 분리한다.** 지형을 켜도 OpenFreeMap에 가는 요청은 늘지 않는다. DEM 공급자에게
  새 요청이 생길 뿐이다. 기본은 끔이고, 켰을 때만 받는다.
- **DEM 타일은 무손실만 쓴다.** Terrarium 인코딩은 `h = R×256 + G + B/256 − 32768`이라, R 값이 1만
  틀려도 256 m가 틀어진다. PNG와 무손실 WebP는 되고, 손실 WebP와 JPEG는 안 된다.
- **공급자 후보.** 둘 다 확인 안 함. 라이선스와 이용 조건은 붙이기 전에 원문을 읽는다.
  - AWS Open Data Terrain Tiles: Terrarium, PNG, 256 px, 키 없음.
    - `https://s3.amazonaws.com/elevation-tiles-prod/terrarium/{z}/{x}/{y}.png`
    - https://github.com/awslabs/open-data-registry/blob/main/datasets/terrain-tiles.yaml
  - Mapterhorn: Terrarium, WebP, 512 px, PMTiles도 제공. FAQ에 공개 엔드포인트의 상업·비상업 사용을
    허용한다고 적혀 있다고 함. 대량 다운로드에는 PMTiles를 권함.
    - `https://tiles.mapterhorn.com/{z}/{x}/{y}.webp`
    - https://mapterhorn.com/ · https://mapterhorn.com/examples/
  - 나중: Custom DEM URL, 로컬 DEM PMTiles, None.
- **원본 DEM 데이터.** 확인 안 함.
  - SRTM · Copernicus GLO-30 · ALOS AW3D30: 약 30 m
  - GEBCO · ETOPO 2022: 약 450 m, 해저 지형 포함
  - 원본이 공개돼 있다는 것과 무료 타일 호스팅이 있다는 것은 다른 얘기다.
- **MapLibre 6에서 확인할 것.**
  - `raster-dem` 소스 + `setTerrain({source, exaggeration})`를 지구본과 같이 쓸 수 있는지.
  - 6.23.1 릴리스 노트에 globe-terrain의 심볼·원 수정이 있었다.
  - 우리 뷰어는 스타일을 통째로 갈아끼운다(`setStyle(…, {diff: false})`). 그래서 DEM 소스와
    terrain도 투영처럼 `style.load`마다 다시 넣어야 한다.
- **실패 경로.** DEM을 못 받아도 벡터 지도와 점은 남아야 한다. `399e497`의 베이스맵 실패 처리와
  같은 원칙이다.
- **나중 용도.** 수신국 사이 지형 단면, 가시선, 산에 의한 차폐, 지상국–위성 가시성. 정밀한 전파
  예측에는 주파수, 안테나 높이, 건물, 굴절도 필요하다.

## 3. 카메라 정책

- 공용 뷰어는 조작을 제한하지 않는다. 라우트가 정책을 정한다. **아래 라우트별 정책은 후보이고 확정이 아니다.**
  - `/radio` 후보: 북쪽 고정, 기울기 낮게. 방향과 위치를 비교하는 화면이다.
    - **현행 동작과 다르다.** 지금 `/radio`는 MapLibre 기본 조작이라 드래그 회전과 지구본 돌리기가 된다.
    - 북쪽을 고정하면 그 동작을 바꾸는 결정이라 소유자에게 묻는다.
  - `/maps` 후보: 회전과 기울기 허용. 나침반을 누르면 정북으로 돌아온다.
  - Place 미리보기(Social 등): 따로 정한다.
- 지금 뷰어의 `NavigationControl`은 `showCompass: false`다. 회전을 허용하는 화면에서는 나침반을 켜야 한다.
- 이동 객체를 추적하는 것과 카메라를 옮기는 것은 분리한다. `5399be8`에서 선택이 바뀔 때만 카메라가
  움직이게 한 것과 같은 방향이다.

## 4. Sky(대기 표현) — 보류

- `setSky({...})`, `atmosphere-blend`를 줌에 따라 interpolate. 외부 요청은 없다.
- 스타일 규격에서 아직 **실험 기능**이라 나중에 고쳐야 할 수 있다. 그래서 보류했다(2027-01-01).
- 붙일 때도 `style.load`마다 다시 적용한다. 지구본 주변 "우주" 색(`map-view.css`)과 어울리는지 본다.
- 참고(확인 안 함):
  - https://maplibre.org/maplibre-gl-js/docs/examples/display-a-globe-with-an-atmosphere/
  - https://maplibre.org/maplibre-gl-js/docs/examples/sky-fog-terrain/
- 별도로 구현해야 하는 것: 낮과 밤 경계, 태양 위치 기반 조명, 별 배경, 구름.

## 5. 베이스맵과 공유지

- **OpenFreeMap.** 키 없음, 상업 사용 가능, 제한 없음, SLA 없음, 출처 표기 필요.
  - 스타일: `https://tiles.openfreemap.org/styles/{liberty,positron,bright,dark}`
  - https://openfreemap.org/ · https://openfreemap.org/tos/ · https://openfreemap.org/quick_start/
  - 오프라인 다운로드 조건(작업당 3,000 타일, 50 MB, 동시 4개)은 확인 안 함. **배포 전에 약관을 다시
    확인한다.**
- **OSM 공식 타일 서버는 기본값으로 쓸 수 없다.** 정책이 앱 고유 User-Agent와 Referer 없음을 요구하는데,
  WebView2로는 지킬 수 없다.
- **공유지 원칙.**
  - 지도를 열 때만 요청한다.
  - 백그라운드 사전 다운로드를 하지 않는다.
  - 실시간 객체가 바뀌면 GeoJSON 소스만 갱신한다.
  - 출처를 표기한다.
  - 사용자 정의 공급자를 지원한다.
  - 트래픽이 의미 있어지면 후원하거나 자체 인스턴스를 검토한다.
- **벡터 기본, 위성사진은 선택.** 벡터가 대체로 트래픽이 적고, 같은 데이터로 라이트·다크를 바꿀 수 있다.
  스타일이 달라도 같은 벡터 소스를 쓰면 전송량 차이는 작다.
- **Natural Earth.** 저배율(0~4)을 앱에 넣고 배율에 따라 출처를 바꾸는 안. 오프라인 지도를 할 때 같이
  설계한다. 지금은 하지 않는다. 투영(Flat/Globe)이 아니라 줌으로 바꾼다.
- **로컬 PMTiles.** 필요한 범위만 제자리에서 읽는다(복사하지 않음). opt-in.

## 6. OGC API와 WordPress 호스팅

- **Base URL에는 경로가 들어갈 수 있다.** OGC API Features Part 1(§5.5.4, §6)의 경로는 서비스 Base
  URL 기준이다. 절 번호는 확인 안 함. 그래서 `/wp-json/ogc/v1/`에 두어도 된다.
- **호스팅 위치 세 안.**
  - ① `wp-json` 안
  - ② 독립 `/ogc/`(rewrite)
  - ③ REST 인덱스(`rest_index` 필터)에서 독립 `/ogc/`를 발견
  - 장기적으로는 ③이 깔끔하다. 그때 쓰는 링크 관계는 Axismundi 자체 확장이라 **NON-STANDARD**로 표시한다.
  - 리디렉션을 쓰면 최종 URL 기준으로 상대 URI를 푼다. trailing slash에 주의하고, 절대 URI를 선호한다.
- **Account ⟂ Service ⟂ Data Source ⟂ Layer.** OGC는 계정 없이 공개로 쓰는 경우가 많다. 그래서 두 길을
  둔다.
  - 계정 연결(WordPress)에서 발견된 서비스가 자동으로 붙는다.
  - URL로 직접 등록한다.
- **인증 주체.**
  - WordPress Application Password는 WP User에 묶여 있다. Actor·JMAP Account와는 분리한다.
  - 인증을 공유한다고 권한까지 공유하는 것은 아니다.
  - 독립 `/ogc/`라면 Application Password 인증을 명시적으로 연결해야 한다.
- **`conformsTo`는 서버가 지키는 표준을 선언할 뿐, 사용자 권한을 알려 주지 않는다.** 인증 컨텍스트별로
  컬렉션 탐색 결과와 캐시를 나눈다(익명 / 계정 A / 계정 B).
- **비공개 데이터.** 개별 객체 URL과 타일 캐시에서도 권한을 검사한다.
- **같은 글의 세 가지 표현.** WP REST Post, AS Article/Place, OGC GeoJSON Feature. 서로 연결된
  리소스라는 것만 알고, id나 모델을 합치지 않는다.

## 7. 나중 데이터 출처 — 실제로 보고 싶을 때 하나씩

| 대상 | 규격·출처 | 메모 |
|---|---|---|
| 위성 | CelesTrak GP(OMM/TLE) + SGP4(Rust `sgp4`) | 그룹 `stations`·`amateur`·`starlink`·`gnss`·`weather`·`geo`·`active`. NORAD id 기준 DB, 그룹=레이어. 수천 개는 WebGL 레이어로 한 번에 |
| 선박 | AIS(161.975 / 162.025 MHz) | MMSI. MarineTraffic·VesselFinder·AIS Hub. SDR로 직접 수신도 가능 |
| 항공기 | ADS-B | SDR로 직접 수신 가능 |
| 대중교통 | GTFS Schedule / GTFS-RT(Protobuf) / SIRI | 한국은 TAGO, 부산버스정보시스템 API(data.go.kr 15092750). 경로 탐색(OpenTripPlanner)은 하지 않음 |
| 일반 | GeoRSS(RSS/Atom, GML 방식은 OGC GML), GeoJSON, JSON-FG, KML, GPX | GeoRSS는 Reader에서 목록으로, Maps에서 지도로 |

- 위성은 "예측 위치 · 궤도 데이터 기준 시각"과 "APRS-IS 수신 · 수신 시각"을 따로 보여 준다.
- 참고: https://celestrak.org/NORAD/elements/gp.php?GROUP=starlink&FORMAT=JSON (확인 안 함)

## 8. 같이 나온 다른 축(Calendar)

- 순서: JMAP Calendar 일정 읽기 → 계정 없이도 의미 있는 기능(음력·절기·달 위상)을 클라이언트에서
  계산하는 가상 캘린더로 분리.
- RFC 7529 `RSCALE`, JSCalendar `rscale`·`skip`. 실제 상호운용 범위는 서버가 얼마나 지원하느냐에 달렸다.
- 보조 캘린더는 서버 쪽에 이미 있다(ICU 4종, memory `axismundi-calendar-systems`).
- 제품 방향: *Space · Time · Communication*. 세 축을 동시에 벌이지 않는다.
