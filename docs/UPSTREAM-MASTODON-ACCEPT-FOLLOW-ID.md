# Draft — Mastodon issue: Accept/Reject id reused per target account

> 상태: **초안, 미게시** (2026-12-05). 게시는 소유자 승인 후.
>
> 맥락: 스테이징에서 Mastodon 계정에 보낸 Follow 가 pending 에 머묾. 들어온 Accept id 가
> `…#accepts/follows/`(번호 없음)이고 원장에 이미 같은 id 가 다른 payload 로 있어
> `ax_act_identity_conflict`. 소스 확인(main `230877f62396`):
>
> - `activity/follow.rb:24-27` — Mastodon 쪽에 이미 Follow 가 있으면("Fast-forward repeat follow
>   requests") `AuthorizeFollowService` 를 `skip_follow_request: true` 로 부른다.
> - `authorize_follow_service.rb:7-8` — 그 경우 `FollowRequest.new`(저장 안 함) → `id` nil.
> - `accept_follow_serializer.rb:8-9` — id = `{target}#accepts/follows/{object.id}` → 번호가 빈다.
> - `activity/follow.rb:42` 의 Reject 도 같은 모양(`#rejects/follows/`).
>
> **정정:** 처음엔 "자동 수락 전부가 같은 id" 라고 했으나 틀렸다. 일반 자동 수락은 저장된
> FollowRequest 라 번호가 붙는다. 빈 번호는 **Mastodon 이 이미 팔로우 중이라고 믿을 때**
> (우리 Undo 가 안 닿았거나 우리 쪽 상태만 리셋된 뒤 재팔로우)와 차단·이전 계정 Reject 뿐.
> 그래도 id 에 source 계정이 안 들어가므로 대상 계정당 하나의 id 가 모든 상대·모든 시점에 공유된다.
>
> **선례:** #8218 "Mastodon sometimes sends Accept with made-up, non-unique ids"(2018) 가 정확히
> 이 문제를 보고했고 #8244 로 닫혔지만, #8244 는 **임베드된 Follow 의 uri 만** 고쳤고 Accept 자신의
> id 는 그대로다. 그래서 "재보고"로 쓴다.
>
> **트리거(소유자 지적, 소스 확인):** `process_account_service.rb:52-55` — uri 로 못 찾으면 WebFinger 가
> 검증된 경우 **핸들로 기존 계정을 찾아 uri 를 새 id 로 갈아 끼운다**(주석: "Allow accounts to change URIs
> if they keep the same handle"). 우리가 2026-11-30 액터 id 를 wp-json 으로 옮겼을 때 Mastodon 은 연결을 끊지
> 않고 옛 Follow 행을 새 액터에 붙였고, 그래서 새 Follow 가 fast-forward 경로를 탔다. 핸들 재바인딩 자체는
> 의도된 설계(주석 명시)라 이슈의 요구는 **id 고유성**에 두고 재바인딩은 재현 경로로만 적는다.
>
> 개인 도메인·액터 URI 는 넣지 않았다(예시는 example 도메인). 실측 payload 를 붙일지는 소유자 판단.
>
> 게시 전 검증:
>
> ```powershell
> python tools/validators/verify_upstream_comment.py `
>   --source docs/UPSTREAM-MASTODON-ACCEPT-FOLLOW-ID.md `
>   --source-after "## Body (GitHub Markdown — paste as is)" `
>   --source-before "<!-- end of body -->" `
>   --candidate <본문 파일>
> ```

## Title

Accept and Reject of a repeated Follow reuse one id per target account (`#accepts/follows/` with no suffix)

## Body (GitHub Markdown — paste as is)

### Steps to reproduce the problem

1. A remote actor follows a local Mastodon account; Mastodon accepts and now has a `Follow` row for the pair.
2. The remote actor's id changes while its handle stays the same. Mastodon [rebinds the existing account to the new id by handle](https://github.com/mastodon/mastodon/blob/230877f62396a1fdc0b0f71fa6fd56a0f56e1ef8/app/services/activitypub/process_account_service.rb#L52-L55), so the old `Follow` row now belongs to the new actor. The new actor has never followed anyone, and sends a `Follow` with a new id.
3. Mastodon takes the "Fast-forward repeat follow requests" path and replies with an `Accept`.

A lost `Undo` reaches step 3 the same way, without the id change.

### Expected behaviour

The `Accept` has an id of its own, different from every other activity Mastodon has sent.

### Actual behaviour

The `Accept` id is `https://mastodon.example/users/alice#accepts/follows/` — nothing after the last slash. Every fast-forwarded `Accept` from that account gets this same id, whoever sent the `Follow` and whenever. `Reject`s sent from the same handler for a blocked or moved target do the same with `#rejects/follows/`.

The path, at `230877f62396`:

- [`activity/follow.rb#L24-L27`](https://github.com/mastodon/mastodon/blob/230877f62396a1fdc0b0f71fa6fd56a0f56e1ef8/app/lib/activitypub/activity/follow.rb#L24-L27) calls `AuthorizeFollowService` with `skip_follow_request: true`.
- [`authorize_follow_service.rb#L7-L8`](https://github.com/mastodon/mastodon/blob/230877f62396a1fdc0b0f71fa6fd56a0f56e1ef8/app/services/authorize_follow_service.rb#L7-L8) builds an unsaved `FollowRequest.new`, so its `id` is `nil`.
- [`accept_follow_serializer.rb#L8-L9`](https://github.com/mastodon/mastodon/blob/230877f62396a1fdc0b0f71fa6fd56a0f56e1ef8/app/serializers/activitypub/accept_follow_serializer.rb#L8-L9) joins that `nil` into the id.
- [`activity/follow.rb#L42`](https://github.com/mastodon/mastodon/blob/230877f62396a1fdc0b0f71fa6fd56a0f56e1ef8/app/lib/activitypub/activity/follow.rb#L42) serializes an unsaved `FollowRequest` with `RejectFollowSerializer`, which builds its id the same way.

This was reported in #8218. #8244 closed it by passing the incoming `Follow` id through, which fixed the embedded `object`, but the `Accept`'s own id is still built from the missing record id.

### Why it matters

ActivityPub requires an object's id to be a unique global identifier, unless the object is intentionally transient and has no id at all ([§3.1](https://www.w3.org/TR/activitypub/#obj-id)). A server that stores activities by id therefore sees the second fast-forwarded `Accept` as a known id with different content. It has two choices, and both are wrong:

- Drop it. The new `Follow` stays pending forever, although Mastodon has accepted it.
- Overwrite the stored one. The earlier `Accept` is gone, along with the evidence for whichever follow it accepted.

The id is a fragment of the actor document, so the receiver cannot dereference it to find out which one is real.

### Suggested fix

Give these activities a fresh id, as every other outgoing activity has. For example, generate one when the `FollowRequest` is not persisted, or build it from the existing `Follow` row's id for the fast-forward case. Failing that, omitting `id` would at least make the `Accept` honestly transient rather than falsely shared.
<!-- end of body -->
