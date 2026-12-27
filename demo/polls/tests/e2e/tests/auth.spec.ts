import { test, expect } from '../test.js'
import type { Page } from '@playwright/test'

import {
  mailsTo,
  waitForMailTo,
} from '../../../../../framework/frontend/scripts/standMailbox.mjs'
import {
  readMagicLinkCode,
  readMagicLinkUrl,
  readPasswordResetCode,
  readRegisterCode,
} from '../../../../../framework/frontend/scripts/mail.mjs'
import {
  expectPasswordVisibility,
  PASSWORD,
  createTestUser,
  continueFromDone,
  enterIdentifierAndPassword,
  login,
  logout,
  nameFromEmail,
  openSignIn,
  register,
  submitFirstPassword,
  submitRegistrationCode,
  uniqueEmail,
  waitAuthSettled,
  signUpAs,
  clickSubmit,
  typeInto,
  PAGE_REFUSED,
  gotoAuthReturn,
  gotoPage,
  acceptTermsAsNewAccount,
  chooseAccount,
  confirmConsent,
  denyConsent,
  expectOAuthCallback,
  separateSessionAddress,
  waitForProviderWindow,
} from '../../../../../framework/frontend/e2e/index.js'
import { standAddresses } from '../../../../../framework/frontend/scripts/standAddresses.mjs'
import { declareOAuthAccount } from '../../../../../framework/frontend/scripts/standOAuth.mjs'
import {
  uniquePhone,
  waitForSmsCode,
} from '../../../../../framework/frontend/scripts/standSms.mjs'
import { waitForTelegramCode } from '../../../../../framework/frontend/scripts/standTelegram.mjs'

// Sign-in e2e for the polls demo (HIL-634). This demo had no auth handler
// at all until the AUTH feature was declared; nothing about the machine is this
// leaf's, so what is proved here is the ACTIVATION — that the framework surface
// reaches this project's seams and comes back with an account in this project's
// own users table.
//
// It goes further than its twin (HIL-623) on purpose, and the reason is the view
// framework rather than the demo: when this file was written the Angular sign-in
// surface had no component test of its own — `ng test` was blocked upstream — so
// HIL-425 could prove it only by tsc, an AOT build and pinned exports, and wrote
// that its behavior would be proved here. The surface has had a test since
// (framework/frontend/angular/test/HilosAuthSurface.test.ts, vitest), and this
// walk stays its end-to-end proof, so every method the stand can deliver
// is walked and not just the five the activation needs: phone codes over SMS and
// over Telegram, the sign-in link and the code that comes with it, and both OAuth
// providers through the stand's OAuth emulator.
//
// What the SDK proves, though, is a SCREEN and not a delivery method (HIL-774):
// SMS and Telegram draw the same code screen, GitHub and Google the same return,
// and the difference between them lives in the backend under the Integration
// suite. So the methods that share a screen walk it inside ONE case, as steps
// named after the leg — the report still says which leg broke — and the setup
// between them is paid once.
//
// The device key, a second tab and the resend pause are walked once, in the
// React demo (demo/tasks/tests/e2e/tests/passkey.spec.ts and auth.spec.ts): a
// screen one view framework already proves end to end is not walked again in
// another (the owner, 2026-10-04), and no spec is shared across the demos —
// a moved spec leaves no copy (docs/agents/frontend/testing-strategy.md,
// "Which demo carries a spec").

test('holds the address in a modal over the page, and signs the session in on the mailed code', async ({
  page,
}) => {
  const email = uniqueEmail()

  await gotoPage(expect, page, '/')
  await expect(page.getByTestId('conn-state')).toHaveText('connected')
  await expect(page.getByTestId('self-user')).not.toBeEmpty()

  await openSignIn(expect, page)

  // A modal, not a replacement: the page underneath is still mounted and still
  // showing the guest's own identity line. The dialog's name is asserted on the
  // first screen only — it follows the surface heading, which moves with the
  // step (HIL-832).
  await expect(page.getByRole('dialog', { name: 'Sign in' })).toBeVisible()
  await expect(page.getByTestId('self-user')).toBeVisible()

  // Dismissing it leaves the guest exactly where they were.
  await page.keyboard.press('Escape')
  await expect(page.getByTestId('auth-surface')).toHaveCount(0)
  await expect(page.getByTestId('self-user')).toBeVisible()

  await openSignIn(expect, page)
  await typeInto(page.getByTestId('auth-identifier'), email)
  await expect(page.getByTestId('auth-heading')).toHaveText(
    'Create your account',
  )
  await clickSubmit(expect, page.getByTestId('auth-submit'))
  await expect(page.getByTestId('legal-consent-deviation')).toHaveCount(2)
  await expect(page.getByTestId('legal-consent-direction')).toHaveText([
    'stricter',
    'stricter',
  ])
  await page.getByTestId('auth-consent-accept').check()
  await clickSubmit(expect, page.getByTestId('auth-submit'))

  // The surface is on the code step and the session is still a guest: the
  // submit reserved the address, it did not create an account (HIL-415).
  await expect(page.getByTestId('auth-code')).toBeVisible()
  await expect(page.getByTestId('self-user-id')).toBeEmpty()

  await submitRegistrationCode(expect, page, await readRegisterCode(email))
  await submitFirstPassword(expect, page)
  await continueFromDone(expect, page)

  // The account exists in this demo's own users table and the session carries
  // it: the identity line switches from the guest branch to the account one.
  await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))
  await expect(page.getByTestId('self-user-id')).not.toBeEmpty()
  // And the shell grows the signed-in region the mockup describes.
  await expect(page.getByTestId('nav-profile-name')).toContainText(
    nameFromEmail(email),
  )
  await expect(
    page.getByTestId('nav-profile-name').getByTestId('hilos-avatar'),
  ).toHaveText(nameFromEmail(email).charAt(0).toUpperCase())
  await expect(page.getByTestId('nav-signin')).toHaveCount(0)
})

test('uses the password keyboard toggle, corrects a refusal and signs in', async ({
  page,
}) => {
  const email = uniqueEmail()

  await createTestUser(expect, page, { email })
  await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))

  await logout(expect, page)
  // Signing out puts the visitor back on the guest branch, which is the state
  // the header's Sign in button belongs to.
  await expect(page.getByTestId('nav-signin')).toBeVisible()
  await expect(page.getByTestId('self-user-id')).toBeEmpty()

  await openSignIn(expect, page)

  await test.step('the sign-in card holds room for a refusal before there is one', async () => {
    await expect(page.getByTestId('auth-error-slot')).toBeAttached()
    await expect(page.getByTestId('auth-error-idle')).toHaveAttribute(
      'aria-hidden',
      'true',
    )
    await expect(page.getByTestId('auth-error')).toHaveCount(0)
  })

  await test.step('password visibility toggle operates from keyboard on sign-in', async () => {
    await expect(page.getByTestId('auth-surface')).toBeVisible()
    await enterIdentifierAndPassword(expect, page, email, PASSWORD)
    await expectPasswordVisibility(
      expect,
      page,
      'auth-password',
      'auth-password-toggle',
    )
    // Ensure the surface remains open: toggling password visibility does not submit the form.
    await expect(page.getByTestId('auth-surface')).toBeVisible()
  })

  await test.step('answers a wrong password inline, then signs the account back in', async () => {
    await typeInto(page.getByTestId('auth-password'), 'not the password')
    await clickSubmit(expect, page.getByTestId('auth-submit'))
    await waitAuthSettled(expect, page)

    await expect(page.getByTestId('auth-error')).toBeVisible()
    await expect(page.getByTestId('auth-surface')).toBeVisible()
    await expect(page.getByTestId('self-user-id')).toBeEmpty()

    // The surface is still standing, so the right password goes into the same
    // form the wrong one was refused on.
    await login(expect, page, email)
    await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))
  })
})

test('recovers a forgotten password and signs in with the new one', async ({
  page,
}) => {
  const email = uniqueEmail()
  const newPassword = 'a whole other passphrase'

  await createTestUser(expect, page, { email })
  await logout(expect, page)

  // Recovery starts from the same one field: the lookup finds the account,
  // reveals the password, and the key beside it asks for a code instead.
  await openSignIn(expect, page)
  await enterIdentifierAndPassword(expect, page, email, PASSWORD)
  await page.getByTestId('auth-recovery').click()
  await expect(page.getByTestId('auth-code')).toBeVisible()

  await typeInto(
    page.getByTestId('auth-code'),
    await readPasswordResetCode(email),
  )
  await clickSubmit(expect, page.getByTestId('auth-submit'))

  // An accepted recovery code does not sign anybody in: it opens the step that
  // chooses the new password, and only that ends the ceremony.
  const newPasswordField = page.getByTestId('auth-new-password')
  await expect(newPasswordField).toBeVisible()
  await typeInto(newPasswordField, newPassword)
  await clickSubmit(expect, page.getByTestId('auth-submit'))
  await continueFromDone(expect, page)
  await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))

  await logout(expect, page)
  await openSignIn(expect, page)
  await login(expect, page, email, newPassword)
  await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))
})

test('shows the surface in place of an admin page a guest is refused', async ({
  page,
}) => {
  await gotoPage(expect, page, '/hilos/settings', PAGE_REFUSED)

  // In place of the page, not over it: the refusal IS the reason the surface is
  // on screen, so there is no dialog and no second copy of the machine.
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await expect(page.getByRole('dialog', { name: 'Sign in' })).toHaveCount(0)
  await expect(page.getByTestId('hilos-admin-title')).toHaveCount(0)

  // Signing in re-decides the page, which is what the surface standing in place
  // of it is for. This account is not an administrator - nothing in the product
  // hands out that flag - so the settings page answers forbidden rather than
  // opening; what matters here is that the 401 is gone and the surface with it.
  const email = uniqueEmail()
  await register(expect, page, email)
  await expect(page.getByTestId('auth-surface')).toHaveCount(0)
  await expect(page.getByTestId('page-error')).toHaveAttribute(
    'data-error-code',
    '403',
  )
  // The account is signed in, so the refusal must not call it a guest. The
  // sentence itself is pinned by the SDK unit; e2e pins only the word, so that
  // rewording the copy stays one file of work (HIL-776).
  await expect(page.getByTestId('page-error')).not.toContainText(/guest/i)
})

// The sign-in link (HIL-417, HIL-606). One letter carries two secrets, and the
// two halves are two different people: the one whose mail is open on another
// device types the code, the one whose mail is on this device clicks. Both are
// walked, because on Angular neither had ever been opened by anything.

/**
 * Read the sign-in link out of the letter and prove it is whole: it opens the
 * return route on the address this page stands on, with the member's own email
 * encoded in the query and a token beside it.
 *
 * @param page A page standing on the stand's primary address.
 * @param email The address the letter was sent to.
 * @returns The sign-in URL exactly as the letter spells it.
 */
async function readPrimaryLinkUrl(page: Page, email: string): Promise<string> {
  const url = await readMagicLinkUrl(email)
  const parsed = new URL(url)
  expect(parsed.origin).toBe(new URL(page.url()).origin)
  expect(parsed.pathname).toBe('/auth/magic')
  expect(parsed.search).toContain(`email=${encodeURIComponent(email)}`)
  expect(parsed.searchParams.get('email')).toBe(email)
  expect(parsed.searchParams.get('token')).toBeTruthy()

  return url
}

/**
 * The path and query of a sign-in link, as the address bar should hold it.
 *
 * The letter carries an absolute URL on the installation's primary address, the
 * first one in `HILOS_ORIGINS`, which is the address the stand itself is opened
 * on. {@link readPrimaryLinkUrl} proves that on the letter as it arrived; what is
 * left for the click is the path and query.
 *
 * @param url The sign-in URL exactly as the letter spells it.
 * @returns Its path and query, for `gotoAuthReturn`.
 */
function returnPath(url: string): string {
  const parsed = new URL(url)

  return `${parsed.pathname}${parsed.search}`
}

/**
 * How far past the suite's own cap the sign-in link walk may run.
 *
 * Three sign-ins, each waiting on its own letter, take about 31 s on an idle box,
 * above the 30 s base cap, so the test passed only when parallel lanes stretched
 * that cap and was red on every serial run (P-379). The factor multiplies the
 * configured cap rather than replacing it, so the host-pressure scale still
 * applies on top: 45 s serial, more under load.
 */
const SIGN_IN_LINK_TIMEOUT_FACTOR = 1.5

test('walks both halves of the sign-in link, and turns a tampered one down', async ({
  page,
}) => {
  test.setTimeout(test.info().timeout * SIGN_IN_LINK_TIMEOUT_FACTOR)
  // Every step asks for its own letter: the send gate holds a second letter to
  // the same address for a minute, so a shared address would leave a step
  // waiting for mail nobody sent. And every step starts from a guest, which is
  // why the signed-in legs end with a sign-out.
  await gotoPage(expect, page, '/')

  await test.step('code from the letter', async () => {
    const email = uniqueEmail()

    // An account first. The envelope stands where it still stands after HIL-1008
    // — beside the password field of an account that has one, as the way past
    // that password — and a free address no longer offers it at all.
    await createTestUser(expect, page, { email })
    await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))
    await logout(expect, page)

    await openSignIn(expect, page)
    await typeInto(page.getByTestId('auth-identifier'), email)
    await expect(page.getByTestId('auth-password')).toBeVisible()
    await page.getByTestId('auth-icon-magic-link').click()

    // The screen the person asked for does not change under them — it grows a
    // field (HIL-606). The link is still there to click; this step is the person
    // who cannot, because their mail is open on another device.
    await expect(page.getByTestId('auth-heading')).toHaveText(
      'Check your inbox',
    )
    await expect(page.getByTestId('auth-link-sent')).toBeVisible()
    await expect(page.getByTestId('auth-code')).toBeVisible()

    await typeInto(
      page.getByTestId('auth-code'),
      await readMagicLinkCode(email),
    )
    await clickSubmit(expect, page.getByTestId('auth-submit'))
    await continueFromDone(expect, page)
    await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))

    // Two letters: the magic link and the mandatory new sign-in security notice.
    // The email channel sends the notice after the sign-in, so wait for it first.
    await waitForMailTo(email, 'New sign-in to your account')
    expect(await mailsTo(email)).toHaveLength(2)

    await logout(expect, page)
  })

  await test.step('click from a cold load', async () => {
    const email = uniqueEmail()

    await createTestUser(expect, page, { email })
    await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))
    await logout(expect, page)

    await openSignIn(expect, page)
    await typeInto(page.getByTestId('auth-identifier'), email)
    await expect(page.getByTestId('auth-password')).toBeVisible()
    await page.getByTestId('auth-icon-magic-link').click()
    await expect(page.getByTestId('auth-link-sent')).toBeVisible()

    // The click itself: a full browser load of the return route, which is the
    // one navigation this demo's App serves without HilosView at all — the relay
    // replaces the outlet while the path matches.
    await gotoAuthReturn(
      expect,
      page,
      returnPath(await readPrimaryLinkUrl(page, email)),
      'auth-magic',
    )

    // Home, signed in: the relay navigates on success and the session it
    // upgraded is the one this tab is holding.
    await expect(page.getByTestId('nav-logout')).toBeVisible()
    await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))

    // Two letters: the magic link and the mandatory new sign-in security notice.
    // The email channel sends the notice after the sign-in, so wait for it first.
    await waitForMailTo(email, 'New sign-in to your account')
    expect(await mailsTo(email)).toHaveLength(2)

    // The click signed the session in, so the surface says what was achieved
    // and waits for Continue (HIL-422) — over the shell, in the way of the
    // sign-out the next leg starts from.
    await continueFromDone(expect, page)
    await logout(expect, page)
  })

  await test.step('tampered token', async () => {
    const email = uniqueEmail()

    await createTestUser(expect, page, { email })
    await expect(page.getByTestId('self-user')).toHaveText(nameFromEmail(email))
    await logout(expect, page)

    await openSignIn(expect, page)
    await typeInto(page.getByTestId('auth-identifier'), email)
    await expect(page.getByTestId('auth-password')).toBeVisible()
    await page.getByTestId('auth-icon-magic-link').click()
    await expect(page.getByTestId('auth-link-sent')).toBeVisible()

    // A token nobody minted. The point is WHICH screen answers: a refusal that
    // reached the server looks like this, and a click that reached nobody would
    // look exactly the same.
    const tampered = new URL(await readPrimaryLinkUrl(page, email))
    tampered.searchParams.set('token', 'not-the-token-that-was-mailed')
    await gotoAuthReturn(
      expect,
      page,
      returnPath(tampered.toString()),
      'auth-magic',
    )

    await expect(page.getByTestId('auth-magic-error')).toBeVisible()
    await expect(page.getByTestId('auth-magic-to-login')).toBeVisible()
    // Nothing was signed in, and no sign-in security notice went out.
    await expect(page.getByTestId('nav-logout')).toHaveCount(0)
    expect(await mailsTo(email)).toHaveLength(1)
  })
})

// Code channels (HIL-492). Delivery of a login code is a registry, and this demo
// registers two, so what is walked is what a registry is FOR: the same number
// reaches its account through whichever channel carries it. Both legs go through
// the stand gateway rather than around it — the daemon builds a real request and
// really posts it, so a transport quietly removed fails here.

test('signs in by a phone code over every channel the demo registers', async ({
  page,
}) => {
  await gotoPage(expect, page, '/')
  await expect(page.getByTestId('conn-state')).toHaveText('connected')

  await test.step('SMS', async () => {
    const phone = uniquePhone()

    await openSignIn(expect, page)
    await typeInto(page.getByTestId('auth-identifier'), phone)

    // A number reveals its channels instead of a password: choosing one IS the
    // send, and there is no separate send button behind the icon. For a number
    // with no account the choice is only STORED — an account is never made by a
    // click that never showed the terms — so the terms screen is what sends.
    await clickSubmit(expect, page.getByTestId('auth-channel-sms'))
    await page.getByTestId('auth-consent-accept').check()
    await clickSubmit(expect, page.getByTestId('auth-submit'))

    // The code screen opens on the agent's outcome signal, not on the click, and
    // it names the channel the code actually went over.
    await expect(page.getByTestId('auth-code')).toBeVisible()
    await expect(page.getByTestId('auth-delivered-channel')).toContainText(
      'SMS',
    )

    await typeInto(page.getByTestId('auth-code'), await waitForSmsCode(phone))
    await clickSubmit(expect, page.getByTestId('auth-submit'))
    await continueFromDone(expect, page)

    await expect(page.getByTestId('self-user')).toHaveText(/^User[1-9]\d{5}$/)

    // The next leg starts from a guest.
    await logout(expect, page)
  })

  await test.step('Telegram', async () => {
    // No global reset: every state the gateway holds is keyed by number, and the
    // number is unique per step, so the legs are isolated without reaching into
    // a store the other workers share.
    const phone = uniquePhone()

    await openSignIn(expect, page)
    await typeInto(page.getByTestId('auth-identifier'), phone)

    await clickSubmit(expect, page.getByTestId('auth-channel-telegram'))
    await page.getByTestId('auth-consent-accept').check()
    await clickSubmit(expect, page.getByTestId('auth-submit'))

    await expect(page.getByTestId('auth-code')).toBeVisible()
    await expect(page.getByTestId('auth-delivered-channel')).toContainText(
      'Telegram',
    )

    await typeInto(
      page.getByTestId('auth-code'),
      await waitForTelegramCode(phone),
    )
    await clickSubmit(expect, page.getByTestId('auth-submit'))
    await continueFromDone(expect, page)

    await expect(page.getByTestId('self-user')).toHaveText(/^User[1-9]\d{5}$/)
  })
})

// OAuth (HIL-281, HIL-633, HIL-924, HIL-2828). The stand's provider emulator plays
// both providers: the click opens its consent screen in a window of its own, the
// person answers, and the provider sends that window back to the return page on the
// primary address, the only one it knows. The return page hands the answer to the tab
// that began the trip and changes nothing itself; that tab does the exchange and
// closes the window. The leader-pinned OAuth agent exchanges the code and reads
// userinfo over HTTPS, then resolves the (provider, subject) to a fresh account.
//
// GitHub is walked from an additional address whose session is not the primary
// address's, so its window comes back as another visitor, with cookies of its own:
// once refused, once granted. Google is walked on the primary address, which that
// window has visited by then and must have left a guest. Each provider has its own
// declared account — an id and an address no other test holds, so the second sign-in
// is a plain one rather than cross-provider linking by address (HIL-282). GitHub's
// trip also proves the transport names a User-Agent: the emulator's GitHub refuses
// userinfo with 403 without one, as the live one does. The wait for the provider's
// window starts before the click, which opens it synchronously.

test('signs in through every OAuth provider the demo offers', async ({
  browser,
  page,
}) => {
  const { primary } = standAddresses()
  const additional = await separateSessionAddress(browser)

  async function openGitHub(): Promise<Page> {
    const providerWindow = waitForProviderWindow(page)
    await page.getByTestId('auth-icon-oauth-github').click()
    return providerWindow
  }

  await test.step('GitHub: a refusal returns quietly to the form', async () => {
    await gotoPage(expect, page, `${additional}/`)
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    await expect(page.getByTestId('self-user')).not.toBeEmpty()
    await expect(page.getByTestId('self-user-id')).toBeEmpty()
    await openSignIn(expect, page)

    const providerWindow = await openGitHub()
    await Promise.all([
      expectOAuthCallback(expect, providerWindow, primary),
      providerWindow.waitForEvent('close'),
      denyConsent(providerWindow),
    ])

    await expect(page.getByTestId('auth-oauth-wait')).toHaveCount(0)
    await expect(page.getByTestId('auth-identifier')).toBeVisible()
    await expect(page.getByTestId('auth-error')).toHaveCount(0)
    await expect(page.getByTestId('auth-notice')).toHaveCount(0)
    await expect(page.getByTestId('self-user-id')).toBeEmpty()
    await expect(page.getByTestId('nav-signin')).toHaveCount(1)
  })

  await test.step('GitHub: consent signs in the tab that began the trip', async () => {
    const account = await declareOAuthAccount('github', {
      email: uniqueEmail(),
    })
    const providerWindow = await openGitHub()
    await chooseAccount(providerWindow, account)
    await Promise.all([
      expectOAuthCallback(expect, providerWindow, primary),
      providerWindow.waitForEvent('close'),
      confirmConsent(providerWindow),
    ])
    await acceptTermsAsNewAccount(page)

    // The upgrade is the whole outcome: the shell grows the signed-in region and
    // the identity line names an account this demo's users table now holds.
    await expect(page.getByTestId('nav-logout')).toBeVisible()
    await expect(page.getByTestId('self-user-id')).not.toBeEmpty()
    await expect(page.getByTestId('nav-signin')).toHaveCount(0)
    await expect(page).toHaveURL(`${additional}/`)
  })

  await test.step('Google', async () => {
    // No sign-out in between: the primary address has a session of its own, and
    // GitHub's return window, which landed there, signed nobody in.
    await gotoPage(expect, page, `${primary}/`)
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    await expect(page.getByTestId('self-user')).not.toBeEmpty()
    await expect(page.getByTestId('self-user-id')).toBeEmpty()
    await openSignIn(expect, page)

    const account = await declareOAuthAccount('google', {
      email: uniqueEmail(),
    })
    const signingIn = signUpAs(page, account)
    await page.getByTestId('auth-icon-oauth-google').click()
    await signingIn

    await expect(page.getByTestId('nav-logout')).toBeVisible()
    await expect(page.getByTestId('self-user-id')).not.toBeEmpty()
    await expect(page.getByTestId('nav-signin')).toHaveCount(0)
  })
})
