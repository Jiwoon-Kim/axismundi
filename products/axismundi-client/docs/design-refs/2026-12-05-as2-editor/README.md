# AS2 editor — 디자인 참고 (2026-12-05)

ChatGPT 대화(소유자 계정, 공유 JSON 추출 대신 스크린샷)에서 나온 **목업**이다. 확정 화면이 아니고,
평가와 채택 범위는 `../../BRIEF-AP-CLIENT-READ.md` 의 "화면 설계" 절이 권위다. 목업의 JSON 은
설명용이라 그대로 따르면 안 되는 부분이 있다(아래 "주의").

| 파일 | 내용 |
|---|---|
| [01-composer-tree.png](01-composer-tree.png) | Activity composer — Tree(문서 구조) + Property inspector |
| [02-composer-visual.png](02-composer-visual.png) | 같은 문서의 Visual 모드 |
| [03-composer-json.png](03-composer-json.png) | 같은 문서의 JSON 모드 |
| [04-value-uri.png](04-value-uri.png) | 속성 값 표현 전환 — URI |
| [05-value-object.png](05-value-object.png) | 속성 값 표현 전환 — Embedded object(포함할 속성 선택) |
| [06-value-link.png](06-value-link.png) | 속성 값 표현 전환 — Link |
| [07-modes.png](07-modes.png) | Visual · Tree · JSON 세 모드 |
| [08-engine-layers.png](08-engine-layers.png) | 특화 편집기 → registry → 범용 AS2 편집기 → document store |
| [09-nested-block-editor.png](09-nested-block-editor.png) | Gutenberg 식 중첩 블록 편집(Create > actor/to/object) |
| [10-block-inserter.png](10-block-inserter.png) | 타입·속성·패턴 inserter |
| [11-angular-architecture.png](11-angular-architecture.png) | C2S composer · 세 편집기 · 공유 store · registry 4종 |
| [12-quick-composer-dialog.png](12-quick-composer-dialog.png) | Quick composer(dialog) |
| [13-full-editor-route.png](13-full-editor-route.png) | Full editor(전용 route, List view + canvas + inspector) |
| [14-dialog-route-shared-draft.png](14-dialog-route-shared-draft.png) | dialog 와 route 가 같은 Draft 를 연다 |
| [15-draft-storage-layers.png](15-draft-storage-layers.png) | 로컬 Draft 저장소 + 프로토콜별 sync adapter |
| [settings-wordpress-connection.prototype.html](settings-wordpress-connection.prototype.html) | 설정 화면 프로토타입(Settings › Connections › WordPress). 인증 요청 없음 |

소유자가 함께 본 화면(로그인 필요 — 에이전트가 직접 열 수 없으면 소유자에게 스크린샷을 요청):

- WordPress Site Editor 의 Identity 화면 — `designbusan.ai.kr/wp-admin/site-editor.php?p=/identity`
- Jetpack Email design — `designbusan.ai.kr/wp-admin/themes.php?page=jetpack-email-design`
- Reddit compact feed view — `reddit.com/r/Wordpress/?feedViewType=compactView`

## 읽는 법 — 임베드는 허용, 해석은 id 로 (소유자 교정, 2026-12-05)

- 01~03·09 처럼 C2S 문서에 `actor`·`target` 등을 임베드한 객체로 보내는 것은 **허용된다**(AS2 Core 예제 2 가
  Add 에 actor·object·target 을 모두 임베드). Composer 는 참조를 기본값으로 두되 임베드를 막지 않는다.
- 서버는 임베드된 값도 **해석**한다: 참조 위치의 id 를 꺼내 권한·일치 판정에 쓰고, 나머지 속성은 저장할 때
  버릴 수 있다. 임베드된 Actor 의 inbox·publicKey 같은 값을 그 Actor 의 사실로 믿지 않는다 — 권위는 id 를
  역참조한 문서다.
- 09 의 `to` 안 Collection 의 items 는 구조적 포함일 뿐 배송 대상이 아니다 — 배송은 Collection id 로 푼다.
</content>
</invoke>
