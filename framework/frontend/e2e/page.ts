import type { Expect, Page } from '@playwright/test'

// The one way a spec opens a page. `page.goto` on its own only waits for the
// document; the page behind it is a live subscription, and its answer — the
// payload or a refusal — arrives one round trip later. A spec that navigated and
// asserted straight away was racing that round trip: it passed while the DOM
// query outran the answer, and failed the moment it did not, which reads as a
// flaky element rather than as the timing it is. Waiting on the routed outlet's
// own state (HilosView / router.pageLoading, published as `hilos-page-state`)
// removes the guess: `ready` means the server has answered and the page on
// screen is the one that stays.
//
// Bare `page.goto` is refused by the E2E-PAGE-GOTO checker
// (framework/frontend/codestyle/e2eGoto.ts) everywhere but this file, which owns
// the wrappers.

/** The marker element the routed outlet keeps in the DOM at every state. */
const PAGE_STATE = 'hilos-page-state'

/**
 * Either settled state. `gotoPage` waits for the answer, not for a good answer:
 * a page closed to a guest answers with a refusal, and the specs that walk into
 * one on purpose are asserting exactly that. A spec that cares which answer came
 * says so with {@link expectPageReady} or {@link expectPageRefused}.
 */
const SETTLED = /^(ready|error)$/

/**
 * The pauses between two readings of the outlet's state, in milliseconds; the
 * last one repeats until the budget runs out. Playwright's own locator assertion
 * has no such setting: after 270 ms it next looks at 770 ms, and a page that
 * settled in between held its test for the rest of that gap.
 */
const PAGE_STATE_INTERVALS = [20, 50, 100]

/**
 * Wait until the routed outlet reports a settled state.
 *
 * The attribute is read through the locator, so a document replaced between two
 * readings is waited out, and two outlets at once are an error.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The Playwright page.
 * @param expected The settled state to require, or undefined for either.
 * @param timeout Budget in milliseconds, or undefined for the runner's expect budget.
 */
async function waitForPageState(
  expect: Expect,
  page: Page,
  expected?: PageOutcome,
  timeout?: number,
): Promise<void> {
  const state = expect.poll(
    () => page.getByTestId(PAGE_STATE).getAttribute('data-state'),
    {
      timeout,
      intervals: PAGE_STATE_INTERVALS,
      message: `${PAGE_STATE} settled on ${expected ?? `${PAGE_READY} or ${PAGE_REFUSED}`}`,
    },
  )
  await (expected === undefined ? state.toMatch(SETTLED) : state.toBe(expected))
}

/**
 * The settled states a navigation can end in, for a spec that cares which one it
 * got. Passing neither is the common case: wait for the answer, then let the
 * spec's own assertions say what it expected to find.
 */
export const PAGE_READY = 'ready'

/** The other settled state: the server refused the subscription. */
export const PAGE_REFUSED = 'error'

/** Either settled state, as {@link gotoPage} requires when given no preference. */
export type PageOutcome = typeof PAGE_READY | typeof PAGE_REFUSED

/**
 * Wait until the routed outlet has settled on the page it is showing.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The Playwright page.
 */
export async function expectPageReady(
  expect: Expect,
  page: Page,
): Promise<void> {
  await waitForPageState(expect, page, PAGE_READY)
}

/**
 * Wait until the routed outlet has settled on a subscription error, for a spec
 * asserting that a page is refused rather than shown.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The Playwright page.
 */
export async function expectPageRefused(
  expect: Expect,
  page: Page,
): Promise<void> {
  await waitForPageState(expect, page, PAGE_REFUSED)
}

/**
 * Open a page and wait for its subscription to answer.
 *
 * The answer, not a good answer: a page closed to a guest answers with a
 * refusal, and the specs that walk into one on purpose are asserting exactly
 * that. Name the outcome only when the spec is about which answer came — a
 * refusal it means to pin, or a page it wants reported as refused rather than as
 * a missing element.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The Playwright page.
 * @param path Path to open, as the address bar would hold it.
 * @param expected The settled state to require, or undefined for either.
 * @param timeout Local observation budget when measuring an intentionally long delivery window.
 */
export async function gotoPage(
  expect: Expect,
  page: Page,
  path: string,
  expected?: PageOutcome,
  timeout?: number,
): Promise<void> {
  await page.goto(path)
  await waitForPageState(expect, page, expected, timeout)
}

/**
 * Open a fresh Chromium page with a URL that must stay out of Playwright's
 * reported navigation steps. The caller must disable tracing for this test.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The fresh Playwright page.
 * @param address The absolute address the browser should open.
 * @param navigationTimeout The runner's navigation budget in milliseconds.
 */
export async function gotoChromiumPageWithPrivateUrl(
  expect: Expect,
  page: Page,
  address: string,
  navigationTimeout: number,
): Promise<void> {
  const session = await page.context().newCDPSession(page)
  try {
    await Promise.all([
      page.waitForEvent('load', { timeout: navigationTimeout }),
      session.send('Page.navigate', { url: address }).then(({ errorText }) => {
        if (errorText) throw new Error('Chromium refused the navigation')
      }),
    ])
  } finally {
    await session.detach()
  }
  await expectPageReady(expect, page)
}

/**
 * Open a page and wait for its subscription to answer, for a fixture that gets a
 * stand ready and is handed no `expect`. The wait is an action's, not an
 * assertion's: a daemon that has just started holds what the page sends until its
 * agents are up, which takes longer than a page of a running one may.
 *
 * @param page The Playwright page.
 * @param address The address to open.
 */
export async function openFirstPage(
  page: Page,
  address: string,
): Promise<void> {
  await page.goto(address)
  await page
    .locator(
      [PAGE_READY, PAGE_REFUSED]
        .map((state) => `[data-id="${PAGE_STATE}"][data-state="${state}"]`)
        .join(', '),
    )
    .waitFor({ state: 'attached' })
}

/**
 * Open an in-app history destination when no visible link targets it.
 *
 * The mounted navigator handles popstate with its ordinary leave/subscribe
 * cycle, while the departing controllers are still present. No document loads.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The already mounted browser page.
 * @param path The destination pathname on the current origin.
 * @param expected The settled state to require, or undefined for either.
 */
export async function navigateByHistory(
  expect: Expect,
  page: Page,
  path: string,
  expected?: PageOutcome,
): Promise<void> {
  await page.evaluate((path) => {
    window.history.pushState(null, '', path)
    window.dispatchEvent(new PopStateEvent('popstate'))
  }, path)
  await expect(page).toHaveURL(path)
  await waitForPageState(expect, page, expected)
}

/**
 * Open an auth return route and wait for its relay screen to be on screen.
 *
 * A return route — `/auth/magic`, and `/auth/callback` when it is entered cold —
 * is the one navigation {@link gotoPage} cannot serve: the app swaps `HilosView`
 * out for the relay, so the `hilos-page-state` marker that wrapper waits
 * on is not in the DOM at all and the wait would time out on every call. What
 * settles instead is the relay's own root, so this waits for that.
 *
 * An OAuth trip does not come back this way any more (HIL-633): the provider
 * returns the WINDOW the trip opened, and that window couriers the return to the
 * page that started it and closes. Playwright sees it as a page of its own; the
 * page under test never navigates.
 *
 * The wait deliberately stops there, at "the screen is up". What the relay does
 * next — hold, sign in, give up — is the behavior a spec calling this is about,
 * and a wrapper that waited for one of those outcomes would decide it in advance.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The Playwright page.
 * @param url Absolute return URL from the link, or a path with query resolved against the runner's base URL.
 * @param relayId The `data-id` of the relay screen that owns the route.
 */
export async function gotoAuthReturn(
  expect: Expect,
  page: Page,
  url: string,
  relayId: string,
): Promise<void> {
  await page.goto(url)
  await expect(page.getByTestId(relayId)).toBeAttached()
}

/**
 * The maintenance surface the shell raises over every route while frozen.
 */
const MAINTENANCE = 'maintenance'

/**
 * Open a url while the node is under protected mode and wait for the stub.
 *
 * The freeze is the other navigation {@link gotoPage} cannot serve: the shell
 * replaces the routed outlet with the maintenance surface, so the
 * `hilos-page-state` marker that wrapper waits on is not in the DOM at all and
 * the wait would time out on every call. What settles instead is the stub, which
 * is painted from the welcome frame before any subscription — which is exactly
 * what makes a cold load worth asserting on: the route, and so the surface type,
 * is known before the socket answers.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The Playwright page.
 * @param path Path to open, as the address bar would hold it.
 */
export async function gotoMaintenance(
  expect: Expect,
  page: Page,
  path: string,
): Promise<void> {
  await page.goto(path)
  await expect(page.getByTestId(MAINTENANCE)).toBeVisible()
}

/**
 * Public Status has no page subscription. Its own file-backed components,
 * rather than a synthetic page response, settle this document navigation.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The guest browser, including before its first socket welcome.
 * @param path Public address, including a delivered subscription fragment.
 */
export async function gotoPublicStatus(
  expect: Expect,
  page: Page,
  path = '/status',
): Promise<void> {
  // Keep cold mail entry separate from links delivered to a mounted reader.
  // Chromium otherwise treats a link into the open /status as a hash change.
  if (path.includes('#')) await page.goto('about:blank')
  await page.goto(path)
  await expect(page.getByTestId('public-status-components')).toBeVisible()
}

/**
 * Follow a delivered capability inside the already mounted public reader.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The browser already showing /status.
 * @param link The delivered mail address with its capability fragment.
 */
export async function openMountedStatusMailLink(
  expect: Expect,
  page: Page,
  link: string,
): Promise<void> {
  await markDocument(page)
  await page.goto(link)
  await expectDocumentUnchanged(expect, page)
  const target = new URL(link)
  await expect(page).toHaveURL(`${target.origin}${target.pathname}`)
}

/** The live connection indicator the shell keeps at every state, freeze included. */
const CONNECTION_STATE = 'conn-state'

/**
 * Open a url on a browser the freeze lets through, and wait for the socket to
 * have answered.
 *
 * The third navigation neither wrapper above can serve. {@link gotoPage} waits
 * for a page subscription, and under a freeze the agent that would answer one is
 * stopped; {@link gotoMaintenance} waits for the stub, which is the very thing an
 * admitted browser must not be shown. What settles for both is the connection
 * indicator: it is painted from the welcome frame, and the welcome frame is where
 * admission is decided (HIL-655), so a spec that has waited for it may ask what
 * this browser was let into.
 *
 * It says nothing about which side of the freeze the browser is on — a locked-out
 * one reports `connected` too. That verdict is the caller's assertion to make.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The Playwright page.
 * @param path Path to open, as the address bar would hold it.
 */
export async function gotoAdmitted(
  expect: Expect,
  page: Page,
  path: string,
): Promise<void> {
  await page.goto(path)
  await expect(page.getByTestId(CONNECTION_STATE)).toHaveText('connected')
}

/**
 * The property a marked document carries on `window`, and the whole of the
 * mechanism: it survives anything that leaves the document alone, and nothing
 * survives the document being replaced.
 */
const DOCUMENT_MARK = '__hilosE2eDocumentMark'

/**
 * Mark the document the page is showing, so a later check can tell whether it
 * stayed in place or was replaced. A router move is checked with
 * {@link expectDocumentUnchanged}; a reload is awaited with {@link expectSelfReload}.
 *
 * Called BEFORE the action that makes the application reload itself — today the
 * one case is the lift of protected mode, where the client reloads rather than
 * live with rows from before a restore. The pair exists instead of
 * `waitForEvent('load')` because a subscription has to be armed before the
 * action and kept: arm it too late and the reload has already happened, and the
 * wait then hangs until the test's own ceiling. A mark is indifferent to the
 * order — it is equally true when the reload has already come and gone.
 *
 * @param page The Playwright page.
 */
export async function markDocument(page: Page): Promise<void> {
  await page.evaluate((mark) => {
    ;(window as unknown as Record<string, boolean>)[mark] = true
  }, DOCUMENT_MARK)
}

/**
 * Assert that a live update kept the document marked by {@link markDocument}.
 *
 * @param expect The calling spec's Playwright expect.
 * @param page The Playwright page, after the expected live state has arrived.
 */
export async function expectDocumentUnchanged(
  expect: Expect,
  page: Page,
): Promise<void> {
  expect(
    await page.evaluate(
      (mark) => (window as unknown as Record<string, boolean>)[mark],
      DOCUMENT_MARK,
    ),
  ).toBe(true)
}

/**
 * Wait until the document {@link markDocument} marked has been replaced.
 *
 * That is all it waits for. A replaced document says the reload started and
 * finished; it says nothing about the page behind it having answered, so a spec
 * that goes on to assert what is on screen follows this with
 * {@link expectPageReady} — the same answer {@link gotoPage} waits for, asked
 * for separately because here nobody navigated.
 *
 * The cap is the run's own navigation budget rather than `waitForFunction`'s
 * default, which is a flat 30s. Every other ceiling in this suite is stretched by
 * how loaded the host is (`playwright.config.ts` through
 * `framework/frontend/scripts/timeout-scale.mjs`, a factor of 1.0 to 4.0), and a
 * fixed one inside the very helper written against a load-sensitive flake would
 * be the same defect a layer down. It is read off the resolved project config
 * rather than derived again, because deriving it a second time would reprint the
 * factor line the config already writes at the top of the step's log.
 *
 * @param page The Playwright page.
 * @param navigationTimeout The calling runner's resolved navigation budget.
 */
export async function expectSelfReload(
  page: Page,
  navigationTimeout: number | undefined,
): Promise<void> {
  await page.waitForFunction(
    (mark) => (window as unknown as Record<string, boolean>)[mark] !== true,
    DOCUMENT_MARK,
    { timeout: navigationTimeout },
  )
}
