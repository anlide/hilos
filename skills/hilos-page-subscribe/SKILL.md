---
name: hilos-page-subscribe
description: Work with Hilos page subscription params, page registration and routing, PageRouteParams accessors, AbstractPageSubscribeParamsDTO subclasses, onSubscribe/onUpdateSubscription signatures, template method dispatch in abstract pages, and subscription error signals. Use when adding or changing page route params or subscribe handlers, when a page must be served by the agent of one particular entity rather than by an agent of a type, and when a page needs one more piece of data to render and you are deciding where that data comes from. Use it too when declaring backend catalog identity for a page-head redraw and sending it with the page reply.
---

# Hilos Page Subscribe Params

Use this skill when adding a new page that accepts route params, changing an
existing page's route param contract, reviewing subscribe hook or
`onUpdateSubscription()` implementations, or tracing `subscription_page_error`
signals back to their source.

## Read First

- Before declaring backend catalog identity or including it in a head redraw's
  page reply: `docs/agents/architecture/page-head.md`
- The catalog trail carried by an eligible subscription 404 and the admin
  `not_served` exception: `docs/agents/architecture/page-head.md#page-refusal-breadcrumbs`
- Page registration and subscription routing:
  `docs/agents/app-topology.md`
- A page served by the agent of ONE entity — how the instance is named, when the
  address is resolved, and what a replacement, an update, a disconnect, and a
  sign-in do to it: `docs/agents/signals/routing.md`
  (section "Per-instance page subscriptions")
- Subscribe handlers, `PageRouteParams` accessors, per-page DTO template:
  `docs/agents/code-style/page-action-handlers.md` (section
  "Subscribe handlers and route params")
- Subscription lifecycle (`PAGE_SUBSCRIBE` / `PAGE_UPDATE_SUBSCRIPTION`), and
  the rule that one page subscription answers with everything the page renders
  — read the section of that name before adding anything a page waits for on
  top of its subscription reply: `docs/agents/signals/subscriptions.md`
- `PageSubscriptionException` taxonomy and `@throws` style: use
  `$hilos-exception`
- What a page releases when the connection leaves and when the server refuses
  it: `docs/agents/architecture/page-access-control.md` (section "A refusal
  releases what the page holds")

## Workflow

Before changing catalog identity carried by a page reply, read the adoption
workflow and implementation status in `docs/agents/architecture/page-head.md`.

1. Decide whether the page has real route params. If it has none, add no
   subscribe hook at all and rely on `AbstractPage::onSubscribe()` unless the
   page needs specialized subscribe behavior; skip the DTO in that case.
2. When adding a page or changing its subscription owner, update project
   topology through `Hilos::PAGES` and page `SUBSCRIPTION_AGENT_TYPE` as
   described in `docs/agents/app-topology.md`; `SignalRouter` reads these
   owners through the project facade hook.
3. For pages with params, add the key to `Hilos\Constants\HilosPageRouteParams`
   (or a page-level constant for demo-only pages).
4. Create a `SomePageSubscribeParams` DTO extending
   `AbstractPageSubscribeParamsDTO` with readonly promoted properties and a
   `public static function fromPageRouteParams(PageRouteParams $params): static`
   factory.
5. Parse values via the narrowest accessor: `requireString`, `requireInt`,
   `requirePositiveInt`, `requireEnum`, or the matching `get*` variants when
   the param is optional. `require*` is missing-safe (throws
   `MissingPageRouteParamException`); any accessor throws
   `InvalidPageRouteParamException` on malformed non-empty values.
6. In the abstract page class, declare the subscribe hook `final` and dispatch
   to a `protected abstract function onSomePageSubscribe(string $acceptKey,
   SomePageSubscribeParams $params): void`. Do the same for
   `onUpdateSubscription()` when the page uses it.
7. Keep domain checks (entity exists, permissions, lookup by id) inside the
   page handler, not in the DTO. Throw `PageResourceNotFoundException` or
   another `PageSubscriptionException` subclass after the DTO has validated
   the raw route shape. An address the row has since left is not a missing
   resource: throw `PageMovedException` with the key of the target page and ALL
   the params of its address, as strings. The page answers `page_moved`, not
   `subscription_page_error`. For a rename while the page is open, declare the
   address on the resource: `PageResource::db(…)->addressedBy(param, column)`.
8. `PageRouteParams` never performs DB lookups. Do not import collections,
   actions, or `Hilos::$db` inside `fromPageRouteParams()`.
9. When the concrete page has no subclasses and no shared subscribe logic,
   parse the DTO directly in its own subscribe hook; reserve the
   `final`/`abstract` split for abstract pages with more than one concrete
   subclass.
10. Let `AbstractPage::onSubscribe()` answer the subscription. Do not send an
    ack of your own through `sendToUser()` with empty `SignalData` or
    `BrowserPageSignalData`.
11. Run `composer test:framework:unit` after changing `PageRouteParams`, its
   DTOs, or any abstract page's subscribe contract.

## Hard Rules

- Never run `git commit` or `git push`.
- Do not index `$params` directly (`$params['id']`) when the page has real
  route params — parse into a DTO or use a typed accessor.
- Do not perform DB lookups or permission checks inside
  `fromPageRouteParams()`.
- Do not catch `MissingPageRouteParamException` or
  `InvalidPageRouteParamException` inside page code; let the router convert
  them into a `subscription_page_error` signal.
- Do not guard with `DB_EXISTS` a route param that can turn out to be the
  address a row had before: the guard answers 404 before the page can say where
  the row went. Look the row up in the page and throw `PageMovedException`.
- Do not keep page subscription ownership in project SignalRouter code for
  registered pages; keep it on page `SUBSCRIPTION_AGENT_TYPE` and let
  `SignalRouter` read `Hilos::getPageRoutes()`.
- `AbstractPage::onSubscribe()` is `final` and cannot be overridden: extend a
  subscription through `onSubscribeBeforeResponse()` (work that must hold before
  the client is released, including a check that refuses the subscription) or
  `onSubscribeAfterResponse()` (work that may only run once the subscription is
  answered).
- Once an abstract page introduces a typed subscribe DTO, keep its subscribe
  hook and `onUpdateSubscription()` `final` so subclasses cannot bypass the
  parsed DTO.
- Do not answer a page's first render with a second round trip: no extra
  client→server action, no companion signal the client waits for alongside
  `page_response`, no standalone catalog request. Read the foreign source in
  that page's `buildPagePayload()` / `onSubscribeBeforeResponse()` and send one
  frame.
