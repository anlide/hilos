import type { Page } from '@playwright/test'
import { test as base, expect } from '../test.js'

import {
  continueFromDone,
  enterIdentifierAndPassword,
  login,
  openSignIn,
  PASSWORD,
  register,
  submitFirstPassword,
  submitRegistration,
  submitRegistrationCode,
  uniqueEmail,
  armSocketDrop,
  armSocketHost,
  downloadBytes,
  dropSocket,
  expectPageReady,
  expectWelcomedSockets,
  watchHeight,
  watchOpenedSockets,
  watchTop,
  watchTopWithin,
  type OpenedSocket,
  clickSubmit,
  typeInto,
  expectPageRefused,
  gotoAuthReturn,
  gotoAdmitted,
  gotoPage,
  PAGE_READY,
  markDocument,
  expectDocumentUnchanged,
  bindTestUser,
  cleanupFixtures,
  createTestUser,
  grantAdminToSelf,
  separateSessionAddress,
  sharedSessionAddresses,
  acceptTermsAsNewAccount,
  chooseAccount,
  confirmConsent,
  denyConsent,
  type TestCleanup,
  waitForProviderWindow,
} from '../../../../../framework/frontend/e2e/index.js'
import {
  AUTH_OAUTH_CALLBACK_PATH,
  DATA_EXPORT_DOWNLOAD_PATH,
  HilosPages,
  resolveHilosPath,
} from '../../../../../framework/frontend/core/src/base/index.js'
import { setAdmin } from '../../../../../framework/frontend/scripts/adminGrant.mjs'
import { holdLegalRevision } from '../../../../../framework/frontend/scripts/legal.mjs'
import {
  readMagicLinkCode,
  readMagicLinkUrl,
  readRegisterCode,
} from '../../../../../framework/frontend/scripts/mail.mjs'
import { standAddresses } from '../../../../../framework/frontend/scripts/standAddresses.mjs'
import { declareOAuthAccount } from '../../../../../framework/frontend/scripts/standOAuth.mjs'
import { seedTestUser } from '../../../../../framework/frontend/scripts/testUser.mjs'
import { logout } from '../helpers/session.js'

const test = base.extend<{ cleanup: TestCleanup }>({
  cleanup: cleanupFixtures,
})

// Auth e2e for the chat demo (HIL-167). Following the test consolidation
// (HIL-1324), server-side auth methods (OAuth, phone code channels, magic links,
// multi-tab convergence and recovery) moved to tasks (auth.spec.ts, oauth.spec.ts,
// phone-codes.spec.ts).
//
// What stays in chat:
//   - the AUTHENTICATED-guarded profile page 401s an anonymous subscribe and the
//     auth gate mounts the project sign-in surface IN PLACE (no redirect), then
//     resumes the preserved subscription off the session upgrade — no navigation;
//   - wrong password handling inline and unknown address leading to registration;
//   - button position stability across steps;
//   - password screen stability when magic link is toggled by an administrator;
//   - re-deciding open admin and profile pages on logout in place;
//   - receiving an admin grant while sign-in replaces the socket, without reload;
//   - the browser's own time zone named on every socket, a guest's and a
//     signed-in person's alike (HIL-1582);
//   - keeping the session across rotation, reload, and page-host downloads when
//     the socket uses another host on the same site (HIL-2559);
//   - a sign-in letter ordered on the installation's additional address: the link
//     leads to the primary one and signs in there, the code signs in where it was
//     asked for. This stand serves two independent addresses, as the case needs.
//   - OAuth returns through the primary address to the tab that asked, or
//     continues in the return window when the original session is available there.
//   - the WebAuthn related origins document over HTTPS, on the installation's own
//     address and through the proxy of a domain it has left (HIL-2820).

test('registers with stable steps and resumes the gated profile on registration and login', async ({
  page,
}) => {
  await test.step('registers and signs back in through the gated profile surface, resuming it in place', async () => {
    const email = uniqueEmail()

    await gotoPage(expect, page, '/')
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    // Anonymous: no session user yet, so the chat composer prompts to sign in.
    await expect(page.getByTestId('message-signin')).toBeVisible()

    // The framework profile page is AUTHENTICATED-guarded: an anonymous subscribe
    // 401s and the gate mounts the sign-in surface in place of the profile view.
    await gotoPage(expect, page, '/profile')
    await expect(page.getByTestId('auth-surface')).toBeVisible()
    await expect(page.getByTestId('profile-name')).toHaveCount(0)

    // Register: autoLoginAfterRegister (default) upgrades the live session, the
    // gate clears the 401, and the preserved profile subscription resumes with no
    // document reload and no route change.
    let fullLoads = 0
    page.on('load', () => {
      fullLoads += 1
    })
    await test.step('keeps the main button at one height on ordinary registration steps', async () => {
      await registerWithTheMainButtonStill(page, email)
    })
    await continueFromDone(expect, page)
    await expect(page.getByTestId('profile-name')).toBeVisible()
    await expect(page.getByTestId('auth-surface')).toHaveCount(0)
    expect(new URL(page.url()).pathname).toBe('/profile')
    expect(fullLoads).toBe(0)

    // Logout reverts to anonymous; re-reaching the gated profile 401s again and the
    // surface mounts anew.
    await logout(expect, page)
    await gotoPage(expect, page, '/profile')
    await expect(page.getByTestId('auth-surface')).toBeVisible()
    await expect(page.getByTestId('profile-name')).toHaveCount(0)

    // Anonymous again: the gated profile re-mounts the surface (login mode by
    // default). Signing in with the credentials just registered resumes the same
    // preserved subscription in place — no navigation. Reaching the gated page
    // again was a full load on purpose (gotoPage), so the counter starts over
    // here and vouches for the sign-in the way it vouched for the registration.
    fullLoads = 0
    await login(expect, page, email, PASSWORD)
    await expect(page.getByTestId('profile-name')).toBeVisible()
    await expect(page.getByTestId('auth-surface')).toHaveCount(0)
    expect(new URL(page.url()).pathname).toBe('/profile')
    expect(fullLoads).toBe(0)
  })
})

/** The socket query parameter the core names the browser's own zone in. */
const BROWSER_TIME_ZONE_PARAM = 'browserTimeZone'

/**
 * A zone neither the stand's runner nor the chat project runs in, so a socket
 * naming it can only have read it from the browser.
 */
const BROWSER_TIME_ZONE = 'Pacific/Auckland'

/**
 * Every value the socket's address gives the zone parameter, decoded: one entry
 * when the client named the zone once, none when it named none.
 *
 * @param socket A socket the page opened.
 */
function namedZones(socket: OpenedSocket): string[] {
  return socket.url.searchParams.getAll(BROWSER_TIME_ZONE_PARAM)
}

test.describe('in a browser that runs in its own time zone', () => {
  test.use({ timezoneId: BROWSER_TIME_ZONE })

  test('names the zone once on every socket, for a guest and for a signed-in person', async ({
    page,
  }) => {
    // Only the transport is proved here: the zone rides the address of each
    // socket and the server welcomes that socket. What the server keeps of it is
    // the integration test's (BrowserTimeZoneSessionIntegrationTest).
    await armSocketDrop(page)
    const sockets = watchOpenedSockets(page)

    // A guest's first socket: the gated profile is refused and the sign-in
    // surface mounts over a socket the server welcomed.
    await gotoPage(expect, page, '/profile')
    await expect(page.getByTestId('auth-surface')).toBeVisible()
    await expectWelcomedSockets(expect, sockets, 1)
    expect(sockets.map(namedZones)).toEqual([[BROWSER_TIME_ZONE]])

    // The same connection, reconnecting after a drop, reads the zone again and
    // names it once, not on top of the copy the previous socket carried.
    await dropSocket(page)
    await expectWelcomedSockets(expect, sockets, 2)
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    expect(sockets.map(namedZones)).toEqual([
      [BROWSER_TIME_ZONE],
      [BROWSER_TIME_ZONE],
    ])

    // Registering signs the session in place, with no document reload. The
    // sign-in rotates the session, and the socket the client opens to collect
    // the new cookie names the zone as well.
    let fullLoads = 0
    page.on('load', () => {
      fullLoads += 1
    })
    await register(expect, page, uniqueEmail())
    await expect(page.getByTestId('profile-name')).toBeVisible()
    await expect(page.getByTestId('auth-surface')).toHaveCount(0)
    expect(fullLoads).toBe(0)
    await expectWelcomedSockets(expect, sockets, 3)
    expect(sockets.map(namedZones)).toEqual([
      [BROWSER_TIME_ZONE],
      [BROWSER_TIME_ZONE],
      [BROWSER_TIME_ZONE],
    ])

    // Opened anew, the page comes back signed in over a socket that names the
    // zone: the parameter costs the person nothing of their session.
    await gotoPage(expect, page, '/profile', PAGE_READY)
    await expect(page.getByTestId('profile-name')).toBeVisible()
    await expectWelcomedSockets(expect, sockets, 4)
    expect(sockets.map(namedZones)).toEqual([
      [BROWSER_TIME_ZONE],
      [BROWSER_TIME_ZONE],
      [BROWSER_TIME_ZONE],
      [BROWSER_TIME_ZONE],
    ])
  })
})

test('keeps the identifier response stable and refuses only a known password', async ({
  page,
}) => {
  const member = uniqueEmail()
  const free = uniqueEmail()

  // What must not move is the button under the field.
  await createTestUser(expect, page, { email: member })
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await logout(expect, page)

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  await test.step('keeps the main button still while the field answers', async () => {
    // A free address: the gray line under the field and nothing else.
    await typeInto(page.getByTestId('auth-identifier'), free)
    await expect(page.getByTestId('auth-identifier-hint')).toHaveText(
      'No account yet — this creates one.',
    )
    const submitTop = await watchTop(page.getByTestId('auth-submit'))

    // An account that signs in with a password: the reveal, which is the tallest
    // thing this slot ever holds and therefore what its room was measured on.
    await typeInto(page.getByTestId('auth-identifier'), member)
    await expect(page.getByTestId('auth-password')).toBeVisible()
    await submitTop.unchanged()

    // And back. The room was taken with the first character and never given up,
    // so no reply the lookup brings moves what sits under it (HIL-1008).
    await typeInto(page.getByTestId('auth-identifier'), free)
    await expect(page.getByTestId('auth-identifier-hint')).toHaveText(
      'No account yet — this creates one.',
    )
    await submitTop.unchanged()
  })

  await test.step('answers a wrong password inline, and an unknown address with the registration path', async () => {
    // A known address reveals its password field and the wrong one is refused with
    // the backend's own sentence, still gated. The room the sentence lands in was
    // taken before it existed (HIL-647), so nothing on the card moves: the slot
    // keeps its height, the field the person is about to correct keeps its place,
    // and so does the button they just pressed - the node the old block used to
    // shove down, because it stood between the two.
    await enterIdentifierAndPassword(
      expect,
      page,
      member,
      'a different password',
    )
    const slotRoom = await watchHeight(page.getByTestId('auth-error-slot'))
    const passwordTop = await watchTop(page.getByTestId('auth-password'))
    const submitTop = await watchTop(page.getByTestId('auth-submit'))
    await clickSubmit(expect, page.getByTestId('auth-submit'))
    await expect(page.getByTestId('auth-error')).toHaveText(
      'Incorrect password',
    )
    await slotRoom.unchanged()
    await passwordTop.unchanged()
    await submitTop.unchanged()
    await expect(page.getByTestId('profile-name')).toHaveCount(0)

    // An address with no account is never given a sign-in to fail: the lookup in
    // FRONT of the form answers first, so the same screen becomes the registration
    // (HIL-414) — which is why there is no "no account found" sentence any more. It
    // shows no password field either (HIL-825): a registration is asked for one
    // after the code, on the screen that creates the account.
    await typeInto(page.getByTestId('auth-identifier'), uniqueEmail())
    await expect(page.getByTestId('auth-heading')).toHaveText(
      'Create your account',
    )
    await expect(page.getByTestId('auth-password')).toHaveCount(0)
    await expect(page.getByTestId('auth-error')).toHaveCount(0)
    await expect(page.getByTestId('profile-name')).toHaveCount(0)
  })
})

test('keeps the password screen still while the way past the password comes and goes', async ({
  page,
  browser,
}) => {
  await grantAdminToSelf(expect, page)
  await gotoPage(expect, page, '/hilos/security/sign-in-methods')
  const magicLinkToggle = page
    .getByTestId('hilos-table-row-magic_link')
    .getByTestId('hilos-sign-in-method-enabled-magic_link')
  await expect(magicLinkToggle).toBeChecked()

  const guestContext = await browser.newContext()
  try {
    const guestPage = await guestContext.newPage()
    const email = uniqueEmail()
    await gotoPage(expect, guestPage, '/profile')
    await submitRegistration(expect, guestPage, email)
    const code = await readRegisterCode(email)
    await submitRegistrationCode(expect, guestPage, code)

    // The stand offers passkeys too and Chromium can make one, so the screen has
    // the key's ending beside the link's, and the lead names both (HIL-1104).
    await expect(
      guestPage.getByTestId('auth-complete-passwordless'),
    ).toBeVisible()
    await expect(guestPage.getByTestId('auth-set-password-lead')).toHaveText(
      'Your address is confirmed. Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )

    const submitTop = await watchTop(guestPage.getByTestId('auth-submit'))
    const cancelTop = await watchTop(
      guestPage.getByTestId('auth-cancel-registration'),
    )

    // Admin clicks the switch to disable magic link (not uncheck(): the switch
    // is not optimistic and updates on live server state).
    await magicLinkToggle.click()
    await expect(magicLinkToggle).not.toBeChecked()

    await expect(
      guestPage.getByTestId('auth-complete-passwordless'),
    ).toHaveCount(0)
    await expect(guestPage.getByTestId('auth-set-password-lead')).toHaveText(
      'Your address is confirmed. Choose a password, or create the account with a passkey instead.',
    )
    await submitTop.unchanged()
    await cancelTop.unchanged()

    // Restore magic link
    await magicLinkToggle.click()
    await expect(magicLinkToggle).toBeChecked()

    await expect(
      guestPage.getByTestId('auth-complete-passwordless'),
    ).toBeVisible()
    await expect(guestPage.getByTestId('auth-set-password-lead')).toHaveText(
      'Your address is confirmed. Choose a password, or create the account without one and sign in with a passkey or a mailed link.',
    )
    await submitTop.unchanged()
    await cancelTop.unchanged()
  } finally {
    if (!(await magicLinkToggle.isChecked())) {
      await magicLinkToggle.click()
      await expect(magicLinkToggle).toBeChecked()
    }
    await guestContext.close()
  }
})

/**
 * Walk a registration from the address to the finished panel, and prove that the
 * main button of every ordinary step stands where the first one stood (HIL-1107).
 * Consent carries documents since HIL-499: it may grow the frame, as declared in
 * styling-rules.md, "The room a step takes"; the next ordinary step restores it.
 *
 * The button is read through the block of actions of the live step and never
 * by its own data-id: the id changes with the step (auth-submit, then
 * auth-continue), and the twins of the steps that hold the card's room carry no
 * data-id at all, so the locator resolves to the one live button every time.
 * And it is read against the card, not the screen: the last step signs the
 * session in, and the shell around the card changes with it — the button inside
 * the card does not move.
 *
 * @param page The gated profile already showing the sign-in surface.
 * @param email The address this journey will register and later sign in with.
 */
async function registerWithTheMainButtonStill(
  page: Page,
  email: string,
): Promise<void> {
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await typeInto(page.getByTestId('auth-identifier'), email)
  await expect(page.getByTestId('auth-heading')).toHaveText(
    'Create your account',
  )
  const main = await watchTopWithin(
    page.getByTestId('auth-step-actions').locator('.btn-primary'),
    page.getByTestId('auth-surface'),
  )

  // The terms may grow the frame. Reading the full text and returning to the
  // same differences must restore the consent button's own position.
  await clickSubmit(expect, page.getByTestId('auth-submit'))
  await expect(page.getByTestId('auth-consent-accept')).toBeVisible()
  const consentMain = await watchTopWithin(
    page.getByTestId('auth-step-actions').locator('.btn-primary'),
    page.getByTestId('auth-surface'),
  )
  await clickSubmit(
    expect,
    page.locator('[data-id="legal-consent-read"][data-document="terms"]'),
  )
  await expect(page.getByTestId('legal-consent-reading')).toBeVisible()
  await clickSubmit(expect, page.getByTestId('legal-consent-back'))
  await expect(page.getByTestId('auth-consent-accept')).toBeVisible()
  await consentMain.unchanged()

  // The code: the address plaque, the send line and the field — the tallest
  // step of the path, and the one the card's room is measured on.
  await page.getByTestId('auth-consent-accept').check()
  await clickSubmit(expect, page.getByTestId('auth-submit'))
  await expect(page.getByTestId('auth-code')).toBeVisible()
  await main.unchanged()

  // The password, with its two-line lead and the way past it under the button.
  await submitRegistrationCode(expect, page, await readRegisterCode(email))
  await expect(page.getByTestId('auth-new-password')).toBeVisible()
  await main.unchanged()

  // The finished panel: one button, standing where the main one stood.
  await submitFirstPassword(expect, page, PASSWORD)
  await expect(page.getByTestId('auth-continue')).toBeVisible()
  await main.unchanged()
}

test('receives an admin grant while sign-in replaces the socket, without reload', async ({
  page,
}) => {
  const { userId, email } = await seedTestUser({ email: uniqueEmail() })
  await gotoPage(expect, page, '/')
  await openSignIn(expect, page, 'message-signin')
  let grant: Promise<void> | undefined
  page.once('websocket', () => {
    grant = setAdmin(userId, true)
  })
  await login(expect, page, email, PASSWORD)
  await expect.poll(() => grant !== undefined).toBe(true)
  await grant
  await expect(page.getByTestId('nav-admin')).toHaveAttribute(
    'data-access',
    'full',
  )
})

test('re-decides an open admin page when the person signs out, in place', async ({
  page,
}) => {
  const { userId } = await createTestUser(expect, page)
  await setAdmin(userId, true)
  await gotoPage(expect, page, '/hilos/users')
  await expect(page.getByTestId('hilos-viewport-table')).toBeVisible()

  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })

  await logout(expect, page)

  // The table is gone because the outlet stopped rendering the page, not because
  // the view hid itself: this component draws unconditionally.
  await expectPageRefused(expect, page)
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await expect(page.getByTestId('hilos-viewport-table')).toHaveCount(0)
  expect(new URL(page.url()).pathname).toBe('/hilos/users')
  expect(fullLoads).toBe(0)
})

test('re-decides an open profile when the person signs out, in place', async ({
  page,
}) => {
  await createTestUser(expect, page)
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('profile-name')).toBeVisible()

  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })

  await logout(expect, page)

  // /profile is not an administrative surface and gets no client reaction of any
  // kind, so the sign-in invitation on screen is the server's own answer to a
  // subscription it re-decided - the case the by-user criterion could never reach,
  // since the person it would have named is exactly who just left.
  await expectPageRefused(expect, page)
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await expect(page.getByTestId('profile-name')).toHaveCount(0)
  expect(new URL(page.url()).pathname).toBe('/profile')
  expect(fullLoads).toBe(0)
})

test('keeps the session across rotation, reload, and page-host downloads when the socket uses another host on the same site', async ({
  browser,
  page,
}) => {
  const [pageOrigin, socketOrigin] = await sharedSessionAddresses(browser)
  const pageHost = new URL(pageOrigin).host
  const socketHost = new URL(socketOrigin).host
  await armSocketHost(page, socketHost)
  const sockets = watchOpenedSockets(page)

  // Open the gated profile on the page host while every WebSocket connects to
  // the socket host. The first socket is a guest's and must be welcomed on the
  // separate socket host before registration begins.
  await gotoPage(expect, page, `${pageOrigin}/profile`)
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await expect(page.getByTestId('profile-name')).toHaveCount(0)
  expect(new URL(page.url()).origin).toBe(pageOrigin)
  await expectWelcomedSockets(expect, sockets, 1)
  expect(sockets.map(({ url }) => url.host)).toEqual([socketHost])

  // A guest on the page host cannot download personal data exports.
  const asGuest = await page.evaluate(async (path: string) => {
    const response = await fetch(path)
    return { host: new URL(response.url).host, status: response.status }
  }, DATA_EXPORT_DOWNLOAD_PATH)
  expect(asGuest).toEqual({ host: pageHost, status: 401 })

  // Register with a password (passkey RP is pinned to chat-nginx-test).
  // Signing in rotates the session over the socket host; the browser must carry
  // the rotation cookie there from the page host and resume the gated profile
  // without a document reload.
  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })
  await register(expect, page, uniqueEmail(), PASSWORD)
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await expect(page.getByTestId('auth-surface')).toHaveCount(0)
  expect(new URL(page.url()).origin).toBe(pageOrigin)
  expect(new URL(page.url()).pathname).toBe('/profile')
  expect(fullLoads).toBe(0)
  await expectWelcomedSockets(expect, sockets, 2)
  expect(sockets.map(({ url }) => url.host)).toEqual([socketHost, socketHost])

  // Reloading the page (F5) must keep the person signed in over a fresh
  // socket to the socket host.
  await page.reload()
  await expectPageReady(expect, page)
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await expect(page.getByTestId('auth-surface')).toHaveCount(0)
  expect(new URL(page.url()).origin).toBe(pageOrigin)
  await expectWelcomedSockets(expect, sockets, 3)
  expect(sockets.map(({ url }) => url.host)).toEqual([
    socketHost,
    socketHost,
    socketHost,
  ])

  // Prepare a personal data export and download it through the browser from
  // the page host: refused without the session cookie, ZIP archive with it.
  await gotoPage(expect, page, `${pageOrigin}/profile/data`, PAGE_READY)
  await expect(page.getByTestId('profile-data-view')).toBeVisible()
  await expectWelcomedSockets(expect, sockets, 4)
  expect(sockets.map(({ url }) => url.host)).toEqual([
    socketHost,
    socketHost,
    socketHost,
    socketHost,
  ])

  await clickSubmit(expect, page.getByTestId('data-export-prepare'))
  await typeInto(page.getByTestId('step-up-password'), PASSWORD)
  await clickSubmit(expect, page.getByTestId('data-export-confirm'))
  await expect(page.getByTestId('data-export-step-up')).toHaveCount(0)
  await expect(page.getByTestId('data-export-ready')).toBeVisible()

  const withoutSession = await page.evaluate(async (path: string) => {
    const response = await fetch(path, { credentials: 'omit' })
    return { host: new URL(response.url).host, status: response.status }
  }, DATA_EXPORT_DOWNLOAD_PATH)
  expect(withoutSession).toEqual({ host: pageHost, status: 401 })

  const downloadLink = page.getByTestId('data-export-download')
  await expect(downloadLink).toHaveAttribute('href', DATA_EXPORT_DOWNLOAD_PATH)
  const { filename, bytes } = await downloadBytes(page, downloadLink)
  expect(filename).toMatch(/^your-data-\d{4}-\d{2}-\d{2}\.zip$/)
  expect(bytes.length).toBeGreaterThan(0)
  expect(bytes.subarray(0, 2).toString()).toBe('PK')
})

/**
 * Order the sign-in letter for a member with a password, from the sign-in surface
 * the page already shows.
 *
 * @param page The page asking for the letter.
 * @param email The member's address.
 */
async function orderSignInLetter(page: Page, email: string): Promise<void> {
  await typeInto(page.getByTestId('auth-identifier'), email)
  await expect(page.getByTestId('auth-password')).toBeVisible()
  await clickSubmit(expect, page.getByTestId('auth-icon-magic-link'))
  await expect(page.getByTestId('auth-code')).toBeVisible()
}

/**
 * Read the sign-in link out of the letter and prove it is whole: it opens the
 * return route on the primary address, wherever the letter was ordered, with the
 * member's own email encoded in the query and a token beside it.
 *
 * @param email The address the letter was sent to.
 * @returns The sign-in URL exactly as the letter spells it.
 */
async function readPrimaryLinkUrl(email: string): Promise<string> {
  const url = await readMagicLinkUrl(email)
  const parsed = new URL(url)
  expect(parsed.origin).toBe(standAddresses().primary)
  expect(parsed.pathname).toBe('/auth/magic')
  expect(parsed.search).toContain(`email=${encodeURIComponent(email)}`)
  expect(parsed.searchParams.get('email')).toBe(email)
  expect(parsed.searchParams.get('token')).toBeTruthy()

  return url
}

test('finishes a sign-in letter ordered on the additional address: the link on the primary one, the code where it was asked for', async ({
  browser,
  page,
  context,
}) => {
  const { primary } = standAddresses()
  const additional = await separateSessionAddress(browser)
  await gotoPage(expect, page, `${additional}/profile`)
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  await test.step('the link signs in on the primary address and leaves the asking tab a guest', async () => {
    const member = await seedTestUser({ email: uniqueEmail() })
    await orderSignInLetter(page, member.email)
    const linkUrl = await readPrimaryLinkUrl(member.email)

    // The same browser, so the two tabs differ by the address alone: a session
    // the installation shared between its addresses would show up here.
    const primaryPage = await context.newPage()
    const sockets = watchOpenedSockets(primaryPage)
    await gotoAuthReturn(expect, primaryPage, linkUrl, 'auth-magic')
    await expect(primaryPage.getByTestId('auth-magic')).toHaveCount(0)
    // The sign-in rotates the session: the guest's socket, then the one that
    // collects the new cookie. Leaving before it is welcomed would drop the cookie.
    await expectWelcomedSockets(expect, sockets, 2)

    await gotoPage(expect, primaryPage, `${primary}/profile`, PAGE_READY)
    await expect(primaryPage.getByTestId('profile-name')).toHaveText(
      member.name,
    )
    expect(new URL(primaryPage.url()).origin).toBe(primary)

    await expect(page.getByTestId('auth-surface')).toBeVisible()
    await expect(page.getByTestId('profile-name')).toHaveCount(0)
    expect(new URL(page.url()).origin).toBe(additional)
  })

  await test.step('the code signs in on the additional address, in the tab that asked', async () => {
    // Another member: a second letter to one address is held for a minute.
    const member = await seedTestUser({ email: uniqueEmail() })
    await clickSubmit(expect, page.getByTestId('auth-restart'))
    await orderSignInLetter(page, member.email)
    await readPrimaryLinkUrl(member.email)

    await typeInto(
      page.getByTestId('auth-code'),
      await readMagicLinkCode(member.email),
    )
    await clickSubmit(expect, page.getByTestId('auth-submit'))
    await continueFromDone(expect, page)
    await expect(page.getByTestId('profile-name')).toHaveText(member.name)
    expect(new URL(page.url()).origin).toBe(additional)
    expect(new URL(page.url()).pathname).toBe('/profile')
  })
})

async function expectOAuthCallback(
  providerWindow: Page,
  primary: string,
): Promise<void> {
  const frame = await providerWindow.waitForEvent(
    'framenavigated',
    (frame) => frame === providerWindow.mainFrame(),
  )
  const { origin, pathname } = new URL(frame.url())
  expect({ origin, pathname }).toEqual({
    origin: primary,
    pathname: AUTH_OAUTH_CALLBACK_PATH,
  })
}

test('OAuth return in Chat reaches its own tab while another tab waits', async ({
  browser,
  page,
  context,
}) => {
  const { primary } = standAddresses()
  const additional = await separateSessionAddress(browser)
  const email = uniqueEmail()
  // Chat uses the GitHub login as the profile name.
  const login = 'morgan-relay'
  const account = await declareOAuthAccount('github', { email, login })

  await gotoPage(expect, page, `${additional}/profile`)
  const primaryPage = await context.newPage()
  await gotoPage(expect, primaryPage, `${primary}/profile`)

  const additionalPopup = waitForProviderWindow(page)
  await page.getByTestId('auth-icon-oauth-github').click()
  const additionalProvider = await additionalPopup
  const primaryPopup = waitForProviderWindow(primaryPage)
  await primaryPage.getByTestId('auth-icon-oauth-github').click()
  const primaryProvider = await primaryPopup

  await test.step('the additional tab receives its account and resumes its profile', async () => {
    await chooseAccount(additionalProvider, account)
    await Promise.all([
      expectOAuthCallback(additionalProvider, primary),
      additionalProvider.waitForEvent('close'),
      confirmConsent(additionalProvider),
    ])

    await expect(page.getByTestId('auth-consent-provider')).toHaveText(email)
    await acceptTermsAsNewAccount(page)
    await expect(page.getByTestId('profile-name')).toHaveText(login)
    const { origin, pathname } = new URL(page.url())
    expect({ origin, pathname }).toEqual({
      origin: additional,
      pathname: '/profile',
    })
  })

  await test.step('the primary tab waits for its own decision and returns quietly to sign-in', async () => {
    await expect(
      primaryPage.getByText('Waiting for GitHub', { exact: true }),
    ).toBeVisible()
    expect(primaryProvider.isClosed()).toBe(false)
    await Promise.all([
      expectOAuthCallback(primaryProvider, primary),
      primaryProvider.waitForEvent('close'),
      denyConsent(primaryProvider),
    ])

    await expect(primaryPage.getByTestId('auth-surface')).toBeVisible()
    await expect(primaryPage.getByTestId('auth-identifier')).toBeVisible()
    await expect(primaryPage.getByTestId('auth-error')).toHaveCount(0)
    await expect(primaryPage.getByTestId('auth-notice')).toHaveCount(0)
    await expect(primaryPage.getByTestId('profile-name')).toHaveCount(0)
    const { origin, pathname } = new URL(primaryPage.url())
    expect({ origin, pathname }).toEqual({
      origin: primary,
      pathname: '/profile',
    })
  })
})

test('OAuth return in Chat reaches the asking tab through a separate frozen session', async ({
  browser,
  page,
  context,
  cleanup,
}) => {
  const { primary } = standAddresses()
  const additional = await separateSessionAddress(browser)
  const member = await seedTestUser({ email: uniqueEmail() })
  const primaryPage = await context.newPage()
  await bindTestUser(expect, primaryPage, member, { origin: primary })
  // Chat's demo reset terms made the first revision lapse on publication.
  cleanup.defer(() => holdLegalRevision(member.userId, 'terms', '2026-10-01'))
  expect(
    await holdLegalRevision(member.userId, 'terms', '2026-09-17'),
  ).toMatchObject({ standing: 'lapsed', frozen: true })
  await expect(primaryPage.getByTestId('legal-frozen-screen')).toBeVisible()

  const email = uniqueEmail()
  const login = 'riley-relay'
  const account = await declareOAuthAccount('github', { email, login })
  await gotoPage(expect, page, `${additional}/profile`)
  const popup = waitForProviderWindow(page)
  await page.getByTestId('auth-icon-oauth-github').click()
  const provider = await popup
  await chooseAccount(provider, account)
  await Promise.all([
    expectOAuthCallback(provider, primary),
    provider.waitForEvent('close'),
    confirmConsent(provider),
  ])

  await expect(page.getByTestId('auth-consent-provider')).toHaveText(email)
  await acceptTermsAsNewAccount(page)
  await expect(page.getByTestId('profile-name')).toHaveText(login)
  await expect(page).toHaveURL(`${additional}/profile`)

  await gotoAdmitted(expect, primaryPage, `${primary}/profile`)
  await expect(primaryPage.getByTestId('legal-frozen-screen')).toBeVisible()
  await expect(primaryPage.getByTestId('profile-name')).toHaveCount(0)
})

test('OAuth return in Chat needs the original session when the asking tab closes', async ({
  browser,
  page,
  context,
}) => {
  const { primary } = standAddresses()
  const additional = await separateSessionAddress(browser)

  await test.step('the return window stays a guest when the additional tab closes', async () => {
    const account = await declareOAuthAccount('github', {
      email: uniqueEmail(),
    })
    await gotoPage(expect, page, `${additional}/profile`)
    const popup = waitForProviderWindow(page)
    await page.getByTestId('auth-icon-oauth-github').click()
    const provider = await popup
    await chooseAccount(provider, account)
    await page.close()
    await Promise.all([
      expectOAuthCallback(provider, primary),
      confirmConsent(provider),
    ])

    await expect(provider.getByTestId('auth-oauth-callback-error')).toHaveText(
      'Sign-in was not completed. Return to the site where you started and try again.',
    )
    await provider.getByTestId('auth-oauth-to-login').click()
    await expect(provider.getByTestId('auth-surface')).toBeVisible()
    await expect(provider.getByTestId('auth-identifier')).toBeVisible()
    await expect(provider.getByTestId('profile-name')).toHaveCount(0)
    await provider.close()
  })

  await test.step('the return window signs in with the session of the closed primary tab', async () => {
    const email = uniqueEmail()
    const login = 'robin-return'
    const account = await declareOAuthAccount('github', { email, login })
    const primaryPage = await context.newPage()
    await gotoPage(expect, primaryPage, `${primary}/profile`)
    const popup = waitForProviderWindow(primaryPage)
    await primaryPage.getByTestId('auth-icon-oauth-github').click()
    const provider = await popup
    await chooseAccount(provider, account)
    await primaryPage.close()
    await Promise.all([
      expectOAuthCallback(provider, primary),
      confirmConsent(provider),
    ])

    await expect(provider.getByTestId('auth-consent-provider')).toHaveText(
      email,
    )
    await acceptTermsAsNewAccount(provider)
    await expect(provider.getByTestId('profile-name')).toHaveText(login)
    const { origin, pathname } = new URL(provider.url())
    expect({ origin, pathname }).toEqual({
      origin: primary,
      pathname: '/profile',
    })
  })
})

const signInPath = resolveHilosPath(HilosPages.PROFILE_SIGN_IN)

async function expectPasswordOnlyProfile(
  page: Page,
  email: string,
): Promise<void> {
  await expectPageReady(expect, page)
  await expect(page.getByTestId('profile-identity-email')).toHaveText(email)
  const list = page.getByTestId('profile-identities-list')
  await expect(list.getByTestId('profile-password-change')).toBeVisible()
  await expect(list.getByTestId('profile-identity-item')).toHaveCount(1)
  await expect(list).not.toContainText('GitHub')
}

async function prepareChatGitHubLink(page: Page, additional: string) {
  const owner = await seedTestUser({ email: uniqueEmail() })
  await bindTestUser(expect, page, owner, { origin: additional })
  await gotoPage(expect, page, additional + signInPath, PAGE_READY)
  await expectPasswordOnlyProfile(page, owner.email)
  await markDocument(page)

  await clickSubmit(expect, page.getByTestId('profile-sign-in-add'))
  const password = page.getByTestId('step-up-password')
  await expect(password).toBeVisible()
  await typeInto(password, PASSWORD)
  await clickSubmit(
    expect,
    page.getByTestId('profile-sign-in-add-step-up-confirm'),
  )
  const link = page.getByTestId('profile-oauth-link-oauth:github')
  await expect(link).toBeEnabled()

  async function openProvider(): Promise<Page> {
    const popup = waitForProviderWindow(page)
    await link.click()
    const provider = await popup
    await expect(page.getByTestId('auth-oauth-wait')).toBeVisible()
    return provider
  }

  return { owner, link, openProvider }
}

test('links GitHub from an additional Chat address with a separate primary session', async ({
  browser,
  context,
  page,
}) => {
  const { primary } = standAddresses()
  const additional = await separateSessionAddress(browser)
  const other = await seedTestUser({ email: uniqueEmail() })
  const account = await declareOAuthAccount('github', {
    email: uniqueEmail(),
    login: 'casey-link',
  })
  const primaryPage = await context.newPage()
  await bindTestUser(expect, primaryPage, other, { origin: primary })
  await gotoPage(expect, primaryPage, primary + signInPath, PAGE_READY)
  await expectPasswordOnlyProfile(primaryPage, other.email)

  const { owner, link, openProvider } = await prepareChatGitHubLink(
    page,
    additional,
  )

  async function expectChoiceAgain(): Promise<void> {
    await expect(page.getByTestId('auth-oauth-wait')).toHaveCount(0)
    await expect(link).toBeVisible()
    await expect(link).toBeEnabled()
    await expect(page.getByTestId('profile-sign-in-add-error')).toHaveCount(0)
    await expect(page.getByTestId('hilos-toast-error')).toHaveCount(0)
    await expectPasswordOnlyProfile(page, owner.email)
  }

  await test.step('cancel closes the provider and restores the choice', async () => {
    const provider = await openProvider()
    await Promise.all([
      provider.waitForEvent('close'),
      page.getByTestId('auth-oauth-wait-cancel').click(),
    ])
    await expectChoiceAgain()
  })

  await test.step('denying consent returns quietly through the primary address', async () => {
    const provider = await openProvider()
    await Promise.all([
      expectOAuthCallback(provider, primary),
      provider.waitForEvent('close'),
      denyConsent(provider),
    ])
    await expectChoiceAgain()
  })

  await test.step('consent adds one GitHub login to the original document', async () => {
    const provider = await openProvider()
    await chooseAccount(provider, account)
    await Promise.all([
      expectOAuthCallback(provider, primary),
      provider.waitForEvent('close'),
      confirmConsent(provider),
    ])
    await expect(page.getByTestId('auth-oauth-wait')).toHaveCount(0)
    await expect(page.getByTestId('profile-sign-in-add-modal')).toHaveCount(0)
    const rows = page.getByTestId('profile-identity-item')
    const github = rows.filter({
      has: page
        .getByTestId('identity-type')
        .and(page.getByText('GitHub', { exact: true })),
    })
    await expect(github).toHaveCount(1)
    await expect(github.getByTestId('identity-identifier')).toHaveText(
      account.login,
    )
    await expect(rows).toHaveCount(2)
    await expect(rows.getByTestId('profile-password-change')).toBeVisible()
    await expect(page.getByTestId('profile-identity-email')).toHaveText(
      owner.email,
    )
    await expect(page).toHaveURL(additional + signInPath)
    await expectDocumentUnchanged(expect, page)
  })

  await gotoPage(expect, primaryPage, primary + signInPath, PAGE_READY)
  await expectPasswordOnlyProfile(primaryPage, other.email)
})

test('leaves GitHub unlinked when the Chat profile changes before OAuth return', async ({
  browser,
  context,
  page,
  cleanup,
}) => {
  const { primary } = standAddresses()
  const additional = await separateSessionAddress(browser)
  const other = await seedTestUser({ email: uniqueEmail() })
  const account = await declareOAuthAccount('github', {
    email: uniqueEmail(),
    login: 'jordan-link',
  })
  const { owner, openProvider } = await prepareChatGitHubLink(page, additional)
  const provider = await openProvider()

  await test.step('switch accounts in another tab while GitHub is open', async () => {
    const second = await context.newPage()
    await gotoPage(expect, second, additional + signInPath, PAGE_READY)
    await expectPasswordOnlyProfile(second, owner.email)
    await logout(expect, second)
    await expect(page.getByTestId('auth-surface')).toBeVisible()
    await expect(second.getByTestId('auth-surface')).toBeVisible()
    await login(expect, second, other.email, PASSWORD)
    await expectPasswordOnlyProfile(page, other.email)
    await expect(page.getByTestId('profile-sign-in-add-modal')).toHaveCount(0)
  })

  await chooseAccount(provider, account)
  await Promise.all([
    expectOAuthCallback(provider, primary),
    provider.waitForEvent('close'),
    confirmConsent(provider),
  ])
  const error = page.getByTestId('hilos-toast-error')
  await expect(error).toBeVisible()
  await expect(error).toHaveText('OAuth verification failed')
  await expectDocumentUnchanged(expect, page)

  await test.step('read both profiles again in independent sessions', async () => {
    await gotoPage(expect, page, additional + signInPath, PAGE_READY)
    await expectPasswordOnlyProfile(page, other.email)
    const check = await browser.newContext()
    cleanup.defer(() => check.close())
    const ownerPage = await check.newPage()
    await bindTestUser(expect, ownerPage, owner, { origin: additional })
    await gotoPage(expect, ownerPage, additional + signInPath, PAGE_READY)
    await expectPasswordOnlyProfile(ownerPage, owner.email)
  })
})

test('serves the WebAuthn related origins document on the primary address and through the proxy of a former domain', async ({
  request,
}) => {
  const { primary } = standAddresses()
  // Not an address of the installation, so standAddresses() cannot give it: the
  // name former-webauthn-rp.conf answers to.
  const formerOrigin = 'https://old-rp.chat.test'
  const documentPath = '/.well-known/webauthn'

  await test.step('both addresses answer with the whole address list of the installation', async () => {
    const origins = (process.env.HILOS_ORIGINS ?? '').split(',')
    expect(origins).toContain(primary)
    expect(origins.map((origin) => new URL(origin).port)).toContain('8443')
    expect(origins).not.toContain(formerOrigin)

    for (const origin of [primary, formerOrigin]) {
      const response = await request.get(`${origin}${documentPath}`, {
        maxRedirects: 0,
      })
      expect(response.status(), origin).toBe(200)
      expect(response.headers()['content-type'], origin).toBe(
        'application/json',
      )
      expect(response.headers()['cache-control'], origin).toBe('no-store')
      expect(await response.json(), origin).toEqual({ origins })
    }
  })

  await test.step('the document answers GET alone', async () => {
    for (const origin of [primary, formerOrigin]) {
      for (const method of [
        'POST',
        'PUT',
        'DELETE',
        'HEAD',
        'PATCH',
        'OPTIONS',
      ]) {
        const response = await request.fetch(`${origin}${documentPath}`, {
          method,
          maxRedirects: 0,
        })
        expect(response.status(), `${method} ${origin}`).toBe(404)
      }
    }
  })

  await test.step('neighboring paths, and every other path of the former domain, are a 404 without the application', async () => {
    const neighbors = [
      '/.well-known',
      '/.well-known/',
      '/.well-known/other',
      `${documentPath}/`,
    ]
    const addresses = [
      ...neighbors.map((path) => `${primary}${path}`),
      ...[
        ...neighbors,
        '/',
        '/about',
        '/status',
        DATA_EXPORT_DOWNLOAD_PATH,
      ].map((path) => `${formerOrigin}${path}`),
    ]
    for (const address of addresses) {
      const response = await request.get(address, { maxRedirects: 0 })
      expect(response.status(), address).toBe(404)
      expect(response.headers()['cache-control'], address).toBe('no-store')
      expect(await response.text(), address).not.toContain('<div id="app">')
    }
  })
})
