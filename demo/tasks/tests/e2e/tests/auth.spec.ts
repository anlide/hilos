import { test, expect } from '../test.js'
import { createHash } from 'node:crypto'
import type { Frame, Page } from '@playwright/test'
import {
  parseSignalValue,
  SESSION_SIGNAL_SCHEMAS,
  SIGNAL_HANDSHAKE_RESPONSE,
  type ScopePayloadWire,
} from '../../../../../framework/frontend/core/src/base/index.js'

import {
  expectPasswordVisibility,
  PASSWORD,
  createTestUser,
  continueFromDone,
  endResendPause,
  enterIdentifierAndPassword,
  finishWithoutPassword,
  login,
  logout,
  nameFromEmail,
  openSignIn,
  register,
  submitFirstPassword,
  submitRegistration,
  submitRegistrationCode,
  uniqueEmail,
  waitAuthSettled,
  watchTop,
  clickSubmit,
  typeInto,
  gotoAuthReturn,
  gotoPage,
  PAGE_REFUSED,
  watchSocketFrames,
  watchOpenedSockets,
} from '../../../../../framework/frontend/e2e/index.js'
import { mailsTo } from '../../../../../framework/frontend/scripts/standMailbox.mjs'
import {
  readMagicLinkCode,
  readMagicLinkUrl,
  readPasswordResetCode,
  readRegisterCode,
} from '../../../../../framework/frontend/scripts/mail.mjs'

// Sign-in e2e for the tasks demo (HIL-623). This demo had no auth handler at all
// until the AUTH feature was declared; nothing about the machine is this leaf's,
// so what is proved here is the ACTIVATION — that the framework surface reaches
// this project's seams and comes back with an account in this project's own
// users table.
//
// The core cases carry that: registering by the mailed code — which also pins the
// frame the surface arrives in over the page, as a modal, because that frame is
// this demo's App and not the framework's — signing back in with the password
// after a wrong one, recovering a forgotten one, and the surface standing in
// place of a page a guest is refused.
//
// Following the test consolidation (HIL-1324), signing in by code and magic link,
// address holding across reloads and cancellations, multi-tab registration
// convergence, and two-tab recovery are now carried here. Separate specs cover
// OAuth (oauth.spec.ts), phone code channels (phone-codes.spec.ts), and passkeys
// (passkey.spec.ts).

/** The passphrase a recovery saves, told apart from the one it replaces. */
const RECOVERED_PASSWORD = 'a whole new passphrase'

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
 * Assert that a tab's code screen shows the shared resend countdown and hides
 * the resend button while the cooldown holds.
 *
 * @param tab Browser tab standing on a code step.
 */
async function expectResendCountdown(tab: Page): Promise<void> {
  const countdown = tab.getByTestId('auth-resend-in')
  await expect(countdown).toBeVisible()
  await expect(countdown).toContainText(/Send a new code in \d+:\d{2}/)
  await expect(tab.getByTestId('auth-resend')).toHaveCount(0)
}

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
  await expect(page.getByTestId('legal-consent-deviation')).toHaveCount(1)
  await expect(page.getByTestId('legal-consent-direction')).toHaveText(
    'stricter',
  )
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

test('holds the address on submit and creates the account only on the mailed code', async ({
  page,
}) => {
  const email = uniqueEmail()

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  // Accepting the terms reserves the address and mails one code — it registers
  // nobody and takes no password, so the page stays gated and the surface steps to
  // the code screen.
  await submitRegistration(expect, page, email)
  await expect(page.getByTestId('auth-code')).toBeVisible()
  await expect(page.getByTestId('profile-name')).toHaveCount(0)

  const code = await readRegisterCode(email)
  // Any code but the delivered one; picked off it so the run can never guess right.
  const wrongCode = code === '000000' ? '111111' : '000000'

  // A wrong code is an inline error on the step the person is already on: no
  // account is left behind and nothing rolls back.
  await submitRegistrationCode(expect, page, wrongCode)
  await expect(page.getByTestId('auth-error')).toBeVisible()
  await expect(page.getByTestId('auth-code')).toBeVisible()
  await expect(page.getByTestId('profile-name')).toHaveCount(0)

  // The delivered code proves the address and hands over the password screen; the
  // password saved there is what creates the account and signs the session in
  // (HIL-825) — and the surface says so instead of vanishing (HIL-422). The gate
  // holds the resume until that panel is acknowledged, which is why the profile is
  // still gated here and comes through on Continue.
  await submitRegistrationCode(expect, page, code)
  await expect(page.getByTestId('auth-heading')).toHaveText('Choose a password')
  await expect(page.getByTestId('profile-name')).toHaveCount(0)
  await submitFirstPassword(expect, page, PASSWORD)
  await expect(page.getByTestId('auth-continue')).toBeVisible()
  await expect(page.getByTestId('profile-name')).toHaveCount(0)

  await continueFromDone(expect, page)
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await expect(page.getByTestId('auth-surface')).toHaveCount(0)
})

test('makes an account with no password, then signs it in by the mailed code', async ({
  page,
}) => {
  const email = uniqueEmail()

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  // The other way off the registration password step (HIL-1008): taking the exit
  // creates the account with NO password and no other secret of its own, and the
  // mailed link is what it signs in by from then on.
  await submitRegistration(expect, page, email)
  await submitRegistrationCode(expect, page, await readRegisterCode(email))
  await finishWithoutPassword(expect, page)
  await continueFromDone(expect, page)
  await expect(page.getByTestId('profile-name')).toBeVisible()

  await logout(expect, page)
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  // An account with no password is not given a password field to fail against:
  // typing its address offers the link instead, and the person sends it with one
  // click. The address is known, so this send does not ask for terms.
  await typeInto(page.getByTestId('auth-identifier'), email)
  await expect(page.getByTestId('auth-password')).toHaveCount(0)
  await clickSubmit(expect, page.getByTestId('auth-icon-magic-link'))

  await expect(page.getByTestId('auth-heading')).toHaveText('Check your inbox')
  await expect(page.getByTestId('auth-code')).toBeVisible()

  // The sign-in letter carries BOTH halves: a link to click and a companion code
  // to type into this field (HIL-606). Entering the code finishes the sign-in.
  await typeInto(page.getByTestId('auth-code'), await readMagicLinkCode(email))
  await clickSubmit(expect, page.getByTestId('auth-submit'))
  await continueFromDone(expect, page)
  await expect(page.getByTestId('profile-name')).toHaveText(
    nameFromEmail(email),
  )
})

test('signs a member in by the code, on an address that already has an account', async ({
  page,
}) => {
  // A DIFFERENT account from the case above, prepared with a password: the send
  // gate holds a second letter to one address for a minute, so a spec that asked
  // twice for the same one would be waiting on a letter nobody mailed.
  const email = uniqueEmail()

  await createTestUser(expect, page, { email })
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await logout(expect, page)

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await typeInto(page.getByTestId('auth-identifier'), email)
  await expect(page.getByTestId('auth-password')).toBeVisible()
  await page.getByTestId('auth-icon-magic-link').click()

  // An address that has an account is not held and shows no terms: the letter
  // goes out on the click.
  await expect(page.getByTestId('auth-heading')).toHaveText('Check your inbox')
  await expect(page.getByTestId('auth-code')).toBeVisible()

  await typeInto(page.getByTestId('auth-code'), await readMagicLinkCode(email))
  await clickSubmit(expect, page.getByTestId('auth-submit'))
  await continueFromDone(expect, page)
  await expect(page.getByTestId('profile-name')).toHaveText(
    nameFromEmail(email),
  )
})

test('signs a member in by clicking the link in the letter, from a cold load', async ({
  page,
}, testInfo) => {
  const email = uniqueEmail()

  // A verified password account first. The envelope stands where it still
  // stands after HIL-1008 — beside the password field of an account that has one,
  // as the way past that password — and a free address no longer offers it at all.
  await createTestUser(expect, page, { email })
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await logout(expect, page)

  // The other half of the letter (HIL-606 covers the code): this is the person
  // whose mail is open on the same device, who just clicks.
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await typeInto(page.getByTestId('auth-identifier'), email)
  await expect(page.getByTestId('auth-password')).toBeVisible()
  await page.getByTestId('auth-icon-magic-link').click()
  await expect(page.getByTestId('auth-link-sent')).toBeVisible()

  // Keep the first attempt's transport order: a visible signed-in identity can
  // precede the rotation's cookie exchange and the new socket's welcome.
  const fingerprint = (value: string) =>
    createHash('sha256').update(value).digest('hex')
  const route = () => {
    const url = new URL(page.url())
    return { path: url.pathname, query: fingerprint(url.search) }
  }
  const events: object[] = []
  const started = performance.now()
  const record = (event: string, detail: object = {}) => {
    events.push({
      order: events.length + 1,
      ms: performance.now() - started,
      route: route(),
      event,
      ...detail,
    })
  }
  const redact = (value: unknown): unknown => {
    if (Array.isArray(value)) return value.map(redact)
    if (value === null || typeof value !== 'object') return value
    return Object.fromEntries(
      Object.entries(value).map(([key, entry]) => [
        key,
        /token|ticket|cookie|password|secret|email|acceptKey/i.test(key)
          ? fingerprint(
              typeof entry === 'string' ? entry : (JSON.stringify(entry) ?? ''),
            )
          : redact(entry),
      ]),
    )
  }
  const cookies = (header: string, separator: string) =>
    Object.fromEntries(
      header.split(separator).flatMap((part) => {
        const pair = part.trim().split(';')[0] ?? ''
        const equals = pair.indexOf('=')
        return equals < 0
          ? []
          : [[pair.slice(0, equals), fingerprint(pair.slice(equals + 1))]]
      }),
    )
  const pending: Promise<void>[] = []
  const snapshot = (event: string) => {
    const observed = { order: events.length, ms: performance.now() - started }
    pending.push(
      page
        .context()
        .cookies()
        .then(
          (values) => {
            record(event, {
              observed,
              cookies: Object.fromEntries(
                values.map(({ name, value }) => [name, fingerprint(value)]),
              ),
            })
          },
          () => {
            record('cookie-snapshot-unavailable', { observed })
          },
        ),
    )
  }
  const network = await page.context().newCDPSession(page)
  const sockets = watchOpenedSockets(page)
  let rotationSocket = 0
  let welcomedSocket = 0
  const identities = new Map<number, { id: string | number; name: unknown }>()
  const frames = watchSocketFrames(page, (frame) => {
    record('received', {
      socket: frame.socket,
      message: frame.message,
      wire: redact(frame.wire),
      failure: frame.failure?.kind,
    })
    const parsed = parseSignalValue(frame.wire, SESSION_SIGNAL_SCHEMAS)
    if (!parsed.ok) return
    const signal = parsed.signal
    if (signal.kind === 'handshake') welcomedSocket = frame.socket
    if (signal.kind === 'sessionRotate') rotationSocket = frame.socket
    if (
      signal.kind === 'project' &&
      signal.type === SIGNAL_HANDSHAKE_RESPONSE
    ) {
      const payload = signal.data as ScopePayloadWire
      const user = payload.entities?.currentUser
      if (user && !Array.isArray(user)) {
        identities.set(frame.socket, { id: user.id, name: user.name })
      } else {
        identities.delete(frame.socket)
      }
    }
  })
  const navigated = (frame: Frame) => {
    if (frame === page.mainFrame()) record('route')
  }
  page.on('framenavigated', navigated)
  network.on('Network.webSocketCreated', ({ requestId }) => {
    record('socket-created', { requestId })
  })
  network.on('Network.webSocketWillSendHandshakeRequest', (event) => {
    record('upgrade-request', {
      requestId: event.requestId,
      timestamp: event.timestamp,
      cookies: cookies(
        event.request.headers.Cookie ?? event.request.headers.cookie ?? '',
        ';',
      ),
    })
  })
  network.on('Network.webSocketHandshakeResponseReceived', (event) => {
    record('upgrade-response', {
      requestId: event.requestId,
      timestamp: event.timestamp,
      status: event.response.status,
      cookies: cookies(
        event.response.headers['Set-Cookie'] ??
          event.response.headers['set-cookie'] ??
          '',
        '\n',
      ),
    })
  })
  network.on('Network.webSocketClosed', ({ requestId, timestamp }) => {
    record('socket-closed', { requestId, timestamp })
  })
  try {
    await network.send('Network.enable')
    record('before-cold-link')
    snapshot('cookies-before-cold-link')
    // The click itself: a full browser load of the return route, which is the
    // condition the defect needed (HIL-607). The relay mounts while the socket is
    // still opening, so the confirm has to wait for a connection that can carry it
    // rather than be dropped and reported as an unreachable server.
    await gotoAuthReturn(
      expect,
      page,
      returnPath(await readPrimaryLinkUrl(page, email)),
      'auth-magic',
    )

    // Home, signed in: the relay navigates on success and the session it upgraded
    // is the one this tab is holding.
    await expect(page.getByTestId('nav-logout')).toBeVisible()
    record('nav-logout-visible')
    await expect(page).toHaveURL('/')
    await expect(page.getByTestId('auth-magic')).toHaveCount(0)
    // The cold document's first guest welcome and the old socket's upgraded
    // identity are both too early. Await the rotation's next socket, welcomed
    // and naming this same member, before unloading it for the cold profile.
    await expect
      .poll(() => {
        const current = identities.get(welcomedSocket)
        const previous = identities.get(rotationSocket)
        return (
          rotationSocket > 0 &&
          welcomedSocket === rotationSocket + 1 &&
          welcomedSocket === frames.sockets() &&
          current !== undefined &&
          previous !== undefined &&
          current.id === previous.id &&
          current.name === nameFromEmail(email)
        )
      })
      .toBe(true)
    record('rotation-ready', {
      rotationSocket,
      welcomedSocket,
      userId: identities.get(welcomedSocket)?.id,
    })
    snapshot('cookies-before-cold-profile')
    record('before-cold-profile', {
      sockets: sockets.map(({ welcomed }, index) => ({
        socket: index + 1,
        welcomed,
      })),
    })
    await gotoPage(expect, page, '/profile')
    await expect(page.getByTestId('profile-name')).toHaveText(
      nameFromEmail(email),
    )

    // Two letters: the magic link and the mandatory new sign-in security notice.
    expect(await mailsTo(email)).toHaveLength(2)
  } finally {
    frames.stop()
    page.off('framenavigated', navigated)
    await network.detach()
    await Promise.allSettled(pending)
    await testInfo.attach('cold-magic-link-transport', {
      body: JSON.stringify(
        {
          events,
          sockets: sockets.map(({ url, welcomed }, index) => ({
            socket: index + 1,
            path: url.pathname,
            welcomed,
          })),
        },
        null,
        2,
      ),
      contentType: 'application/json',
    })
  }
})

test('turns a tampered sign-in link down on its own screen', async ({
  page,
}) => {
  const email = uniqueEmail()

  // An account first, for the same reason as the case above: the envelope is
  // offered beside a password, never on a free address (HIL-1008).
  await createTestUser(expect, page, { email })
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await logout(expect, page)

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await typeInto(page.getByTestId('auth-identifier'), email)
  await expect(page.getByTestId('auth-password')).toBeVisible()
  await page.getByTestId('auth-icon-magic-link').click()
  await expect(page.getByTestId('auth-link-sent')).toBeVisible()

  // A token nobody minted. The point is WHICH screen answers: a refusal that
  // reached the server looks like this, and a click that reached nobody used to
  // look exactly the same — which is what made the defect invisible.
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
  // Nothing was signed in, and the letter is still the only one.
  await expect(page.getByTestId('nav-logout')).toHaveCount(0)
  expect(await mailsTo(email)).toHaveLength(1)
})

test('says how the letter is going, to every tab of the browser and across a reload', async ({
  page,
  context,
}) => {
  const email = uniqueEmail()

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await submitRegistration(expect, page, email)

  // The line the person watches instead of guessing. It arrives over the socket a
  // tick behind the screen, so waiting for its last state is also waiting for the
  // whole chain to have run: the command reported "queued", the mail queue reported
  // "sending", and the transport took the letter (HIL-826).
  // The code field is measured before the line settles and after: the line
  // takes room the screen held for it from the start, so neither its arrival
  // nor its changes move what is under it (HIL-977).
  const codeField = page.getByTestId('auth-code')
  await expect(codeField).toBeVisible()
  const codeTop = await watchTop(codeField)
  const sent = `Sent to ${email}`
  await expect(page.getByTestId('auth-send-progress')).toContainText(sent)
  await codeTop.unchanged()

  // The whole line sits behind a button in every state, not only on a refusal.
  await expect(page.getByTestId('auth-send-progress-details')).toBeVisible()
  await expectResendCountdown(page)

  // A reload keeps it, because the line belongs to the SESSION and not to the
  // socket: the tab that comes back is told what it is owed by its handshake, the
  // same frame that gives it the code screen back.
  await page.reload()
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await expect(page.getByTestId('auth-code')).toBeVisible()
  await expect(page.getByTestId('auth-send-progress')).toContainText(sent)
  await expectResendCountdown(page)

  // And a second tab of the same browser reads the same line, having sent nothing
  // and asked for nothing - which is the same addressing that keeps it away from
  // every OTHER browser.
  const second = await context.newPage()
  await gotoPage(expect, second, '/')
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await expect(second.getByTestId('auth-code')).toBeVisible()
  await expect(second.getByTestId('auth-send-progress')).toContainText(sent)
  await expectResendCountdown(second)

  // One letter for all of that: reading the line costs no send.
  expect(await mailsTo(email)).toHaveLength(1)

  // Ending the pause ages the issued code without publishing a step frame, so
  // reloading both tabs opens the resend button on both. Clicking it once in
  // tab A sends the second letter and arms the countdown in both tabs without
  // another reload in tab B.
  await endResendPause(page, email)

  await page.reload()
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await expect(page.getByTestId('auth-code')).toBeVisible()
  await expect(page.getByTestId('auth-resend')).toBeVisible()
  await expect(page.getByTestId('auth-resend')).toBeEnabled()
  await expect(page.getByTestId('auth-resend-in')).toHaveCount(0)

  await second.reload()
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await expect(second.getByTestId('auth-code')).toBeVisible()
  await expect(second.getByTestId('auth-resend')).toBeVisible()
  await expect(second.getByTestId('auth-resend')).toBeEnabled()
  await expect(second.getByTestId('auth-resend-in')).toHaveCount(0)

  await clickSubmit(expect, page.getByTestId('auth-resend'))
  await expect.poll(async () => (await mailsTo(email)).length).toBe(2)
  await expectResendCountdown(page)
  await expectResendCountdown(second)
})

// FIXME(F-138, 2026-11-29): The second registration tab can keep its Sign in dialog open after sign-in.
test(
  'converges a second waiting tab onto the registration the first one confirms',
  { tag: '@quarantine:F-138' },
  async ({ page, context }) => {
    const email = uniqueEmail()

    // Tab A holds the address from the gated profile.
    await gotoPage(expect, page, '/profile')
    await expect(page.getByTestId('auth-surface')).toBeVisible()
    await submitRegistration(expect, page, email)

    // Tab B opens the same session's surface and is ALREADY on the code screen,
    // naming the address it never typed (HIL-486): the unfinished step lives on the
    // server, so it is answered to every tab of the session. Nothing is submitted
    // here, so no second letter goes out either — both wait on the one in the inbox.
    const second = await context.newPage()
    await gotoPage(expect, second, '/')
    await expect(second.getByTestId('conn-state')).toHaveText('connected')
    await openSignIn(expect, second)
    await expect(second.getByTestId('auth-code')).toBeVisible()
    await expect(second.getByTestId('auth-surface')).toContainText(email)
    expect(await mailsTo(email)).toHaveLength(1)

    // Tab A confirms. Tab B is not merely moved along: it really enters, resolving
    // the self user of the account tab A just created. It gets no panel of its own,
    // and that is the merged rule rather than a gap: the login rotates the session
    // token and drops every socket but the initiator's (HIL-582), the sentence lives
    // on the CONNECTION (HIL-422), and only the socket that trades the rotation
    // ticket inherits one (HIL-423). Tab B comes back on the new token signed in and
    // un-gated, which is exactly what it shows below.
    await submitRegistrationCode(expect, page, await readRegisterCode(email))
    await submitFirstPassword(expect, page, PASSWORD)
    await continueFromDone(expect, page)
    await expect(page.getByTestId('profile-name')).toBeVisible()
    await expect(second.getByTestId('self-user')).toHaveText(
      nameFromEmail(email),
    )
    await expect(second.getByTestId('modal')).toBeHidden()
    await expect(second.getByTestId('nav-signin')).toHaveCount(0)
  },
)

test('resumes a held registration and completes it with the first mailed code', async ({
  page,
}) => {
  const email = uniqueEmail()

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await submitRegistration(expect, page, email)
  const code = await readRegisterCode(email)

  await test.step('offers a countdown instead of a resend while the cooldown holds', async () => {
    // The gate is the backend's and it is armed by the send itself (HIL-421/486), so
    // the screen cannot even offer a second letter yet: where the button would be,
    // it counts down to when one becomes possible.
    await expect(page.getByTestId('auth-resend-in')).toContainText(/\d+:\d{2}/)
    await expect(page.getByTestId('auth-resend')).toHaveCount(0)
    expect(await mailsTo(email)).toHaveLength(1)
  })

  await test.step('puts a held address back on its code step after a silent walk-away', async () => {
    // Leaving in SILENCE — closing the tab, coming back later — says nothing and
    // sends nothing, so the hold this browser took stands (HIL-608). This is the
    // half of the old "not that address?" that survived HIL-829: the other half,
    // pressing the way out, now frees the address instead (the case below).
    await gotoPage(expect, page, '/profile')

    // And the return is answered with the code step of the letter already sent:
    // nothing was submitted and no second letter was mailed. Only THIS browser's
    // hold answers that way — another browser is offered the ways to register it.
    await expect(page.getByTestId('auth-code')).toBeVisible()
    await expect(page.getByTestId('auth-surface')).toContainText(email)
    await expect(page.getByTestId('auth-error')).toHaveCount(0)
    expect(await mailsTo(email)).toHaveLength(1)
  })

  await test.step('gives the held address its own code back, instead of a second registration', async () => {
    await expect(page.getByTestId('auth-code')).toBeVisible()
    await expect(page.getByTestId('auth-password')).toHaveCount(0)

    await submitRegistrationCode(expect, page, code)
    await submitFirstPassword(expect, page, PASSWORD)
    await continueFromDone(expect, page)
    await expect(page.getByTestId('profile-name')).toBeVisible()
    await expect(page.getByTestId('profile-name')).toHaveText(
      nameFromEmail(email),
    )
    expect(await mailsTo(email)).toHaveLength(1)
  })
})

test('frees the address when the way out is pressed, and starts over on it', async ({
  page,
  context,
}) => {
  const email = uniqueEmail()

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  // A second tab of the browser stands on an empty field when the registration
  // begins: with nothing to lose, it follows the session onto the code
  // (HIL-2563), and so it is a tab the way out has to take back.
  const second = await context.newPage()
  await gotoPage(expect, second, '/')
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await expect(second.getByTestId('auth-identifier')).toBeVisible()

  await submitRegistration(expect, page, email)
  await readRegisterCode(email)
  await expect(second.getByTestId('auth-code')).toBeVisible()

  // Pressed, not walked away from: the person said this registration is not
  // wanted, so the hold goes with the wait (HIL-829). The control says as much,
  // at the foot of the card and in red.
  const wayOut = page.getByTestId('auth-cancel-registration')
  await expect(wayOut).toHaveText('Cancel registration')
  await wayOut.click()
  await expect(page.getByTestId('auth-identifier')).toBeVisible()

  // The wait is the session's, so it leaves the tab that only followed it too:
  // that tab is back on the field, not left on a code nobody waits on.
  await expect(second.getByTestId('auth-identifier')).toBeVisible()
  await expect(second.getByTestId('auth-code')).toHaveCount(0)

  // The proof the address is free again is what the lookup answers about it: a
  // free address it offers to register, where a held one would have offered the
  // standing code back. submitRegistration asserts that heading itself, and
  // lands on the code step of a SECOND registration.
  await submitRegistration(expect, page, email)
  await expect(page.getByTestId('auth-code')).toBeVisible()

  // No second letter, and that is the price of the gate rather than a gap: the
  // cooldown lives on the ADDRESS and outlives the cancel (HIL-421), or the way
  // out would be a channel for mailing a stranger without limit. So the new
  // registration opens under the countdown, and the code already delivered is
  // the one it accepts.
  await expect(page.getByTestId('auth-resend-in')).toContainText(/\d+:\d{2}/)
  expect(await mailsTo(email)).toHaveLength(1)
})

test('sends a tab back to its address when another tab of the browser starts registering a different one', async ({
  page,
  context,
}) => {
  // HIL-2560. A session holds one registration, so tab B registering another
  // address takes tab A's hold away; tab A is told at once and leaves its code
  // screen for the field, keeping its own address and saying why.
  const abandoned = uniqueEmail()
  const taken = uniqueEmail()

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  // Tab B types its own address BEFORE tab A holds one: a field of the session
  // that stands empty follows the registration onto its code (HIL-2563), an
  // address typed in it does not.
  const second = await context.newPage()
  await gotoPage(expect, second, '/')
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await typeInto(second.getByTestId('auth-identifier'), taken)
  await expect(second.getByTestId('auth-heading')).toHaveText(
    'Create your account',
  )

  await submitRegistration(expect, page, abandoned)
  await expect(page.getByTestId('auth-code')).toBeVisible()
  // The holder tells the tabs their step before the letter goes out, so its last
  // state on tab A is the point by which tab B has been told; only then does tab
  // B type its address over again and leave the field empty for a keystroke.
  await expect(page.getByTestId('auth-send-progress')).toContainText(
    `Sent to ${abandoned}`,
  )

  await submitRegistration(expect, second, taken)
  await expect(second.getByTestId('auth-code')).toBeVisible()

  await expect(page.getByTestId('auth-code')).toHaveCount(0)
  await expect(page.getByTestId('auth-identifier')).toHaveValue(abandoned)
  await expect(page.getByTestId('auth-notice')).toContainText(
    'another registration',
  )

  // The tab that moved keeps the registration it started.
  await expect(second.getByTestId('auth-code')).toBeVisible()
})

test('opens the code of a registration on a tab of the browser that was already connected when it began', async ({
  page,
  context,
}) => {
  // HIL-2561. The session holder tells every live tab of the session the step it
  // now waits on, the same step a reload would be handed. A tab that was on the
  // socket before the address was held, with its surface still closed, opens the
  // surface on the code of that registration and not on an empty field.
  const email = uniqueEmail()

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  // Tab B connects BEFORE tab A holds the address and keeps the surface closed:
  // a tab that connects while the session holds one is handed the step by its
  // handshake (HIL-486, HIL-648), so only a tab already connected proves the live frame.
  const second = await context.newPage()
  await gotoPage(expect, second, '/')
  await expect(second.getByTestId('conn-state')).toHaveText('connected')

  await submitRegistration(expect, page, email)
  // The holder tells the tabs their step when it takes the hold, before the
  // letter is sent, so the letter's last state on tab A is the point by which
  // tab B has been told.
  const sent = `Sent to ${email}`
  await expect(page.getByTestId('auth-send-progress')).toContainText(sent)

  await openSignIn(expect, second)
  await expect(second.getByTestId('auth-code')).toBeVisible()
  await expect(second.getByTestId('auth-surface')).toContainText(email)
  await expectResendCountdown(second)
  // The code screen came from the session, not from a second letter.
  expect(await mailsTo(email)).toHaveLength(1)
})

test('carries a proved registration to its password screen, in every tab, and leaves nothing behind if it is dropped', async ({
  page,
  context,
  browser,
}) => {
  // HIL-825, end to end. Three claims in one trip because they are one decision:
  // the code buys a screen and not an account, that screen belongs to the SESSION
  // and not to the tab that typed the code, and a registration abandoned on it
  // leaves neither an account nor a credential.
  const email = uniqueEmail()

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await submitRegistration(expect, page, email)
  await submitRegistrationCode(expect, page, await readRegisterCode(email))

  // The account is not made yet, which is the whole point: between the code and a
  // password there would stand an account with a proved address and no way in.
  await expect(page.getByTestId('auth-heading')).toHaveText('Choose a password')
  await expect(page.getByTestId('auth-new-password')).toBeVisible()
  await expect(page.getByTestId('profile-name')).toHaveCount(0)

  // The hidden login the password manager files the entry under. Absent, it saves
  // a password with no address against it, and its owner cannot use it later.
  await expect(page.getByTestId('auth-username')).toHaveValue(email)

  // A second tab of the same browser opens ON that screen, having typed nothing:
  // the proof is durable on the hold, so the handshake answers every tab of the
  // session with the step the registration really stands on.
  const second = await context.newPage()
  await gotoPage(expect, second, '/')
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await expect(second.getByTestId('auth-new-password')).toBeVisible()
  await expect(second.getByTestId('auth-code')).toHaveCount(0)

  // Dropped here, on purpose, with nothing saved. Asked from a browser that shares
  // none of this session's state, the address must read as free — no account was
  // made, and no credential was stored for one that was not.
  const stranger = await browser.newContext()
  const strangerPage = await stranger.newPage()
  await gotoPage(expect, strangerPage, '/profile')
  await expect(strangerPage.getByTestId('auth-surface')).toBeVisible()
  await typeInto(strangerPage.getByTestId('auth-identifier'), email)
  await expect(strangerPage.getByTestId('auth-heading')).toHaveText(
    'Create your account',
  )
  await expect(strangerPage.getByTestId('auth-password')).toHaveCount(0)
  await stranger.close()
})

test('takes an empty tab of the browser onto the code another tab asks for, and lets it finish the registration there', async ({
  page,
  context,
}) => {
  // HIL-2563, the live half of the step the tests above prove at the handshake
  // and on a closed surface. The step belongs to the SESSION, so a surface that
  // is already OPEN and has nothing to lose - an empty field - follows it
  // without a reload, while one with another address typed stays where it is.
  // The old word that an open tab with no address typed is not moved (HIL-1065)
  // is revoked by this leaf.
  const email = uniqueEmail()
  const other = uniqueEmail()

  // Tab A opens first so the session already exists when the other tabs arrive.
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  // Tab B types an address of its own BEFORE tab A holds one.
  const second = await context.newPage()
  await gotoPage(expect, second, '/')
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await typeInto(second.getByTestId('auth-identifier'), other)
  await expect(second.getByTestId('auth-heading')).toHaveText(
    'Create your account',
  )

  // Tab C opens the surface and types nothing.
  const third = await context.newPage()
  await gotoPage(expect, third, '/')
  await expect(third.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, third)
  await expect(third.getByTestId('auth-identifier')).toBeVisible()

  // Tab A holds the address and the one letter goes out. Tab C is carried onto
  // its code screen, naming the address it never typed; nothing is sent for it.
  await submitRegistration(expect, page, email)
  const code = await readRegisterCode(email)
  await expect(third.getByTestId('auth-code')).toBeVisible()
  await expect(third.getByTestId('auth-surface')).toContainText(email)
  await expectResendCountdown(third)
  expect(await mailsTo(email)).toHaveLength(1)

  // Tab B stays on its own address. Asserted after tab C moved, so the step has
  // had its moment to reach tab B as well.
  await expect(second.getByTestId('auth-identifier')).toHaveValue(other)
  await expect(second.getByTestId('auth-code')).toHaveCount(0)

  // The tab that typed no address is a real screen, not a drawing: the code
  // from the FIRST letter proves the registration there, and tab A, on the code
  // of the same address, follows it onto the password.
  await submitRegistrationCode(expect, third, code)
  await expect(third.getByTestId('auth-heading')).toHaveText(
    'Choose a password',
  )
  await expect(page.getByTestId('auth-new-password')).toBeVisible()

  // And it finishes there, signing the session in on the account it made.
  await submitFirstPassword(expect, third, PASSWORD)
  await continueFromDone(expect, third)
  await expect(third.getByTestId('self-user')).toHaveText(nameFromEmail(email))

  // Exactly one letter for all three tabs: no second code was mailed.
  expect(await mailsTo(email)).toHaveLength(1)
})

test('takes an empty tab of the browser along a recovery to the new-password step, and keeps it there across a reload', async ({
  page,
  context,
}) => {
  // HIL-648 and HIL-2563. The recovery leg's own case is the one that recovers a
  // forgotten password and signs in with the new one; this case is here because
  // the defects are here.
  // The grant belongs to the session, so a tab with nothing to lose follows the
  // recovery as it happens, and a tab that comes back stands where the SESSION
  // stands - it was drawing the code screen again, a step already passed.
  const email = uniqueEmail()

  await createTestUser(expect, page, { email })
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await logout(expect, page)

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  // Tab B opens the same session's surface BEFORE the recovery is asked for,
  // and types nothing.
  const second = await context.newPage()
  await gotoPage(expect, second, '/')
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await expect(second.getByTestId('auth-identifier')).toBeVisible()

  // Tab A asks for the code: the key icon beside the password is what starts the
  // recovery, and tab B is carried onto the same code screen.
  await typeInto(page.getByTestId('auth-identifier'), email)
  await expect(page.getByTestId('auth-password')).toBeVisible()
  await page.getByTestId('auth-recovery').click()
  await expect(page.getByTestId('auth-code')).toBeVisible()
  await expect(second.getByTestId('auth-code')).toBeVisible()
  await expectResendCountdown(second)

  // A reload of tab B before the code is entered keeps both the code screen and
  // the shared resend countdown from the handshake.
  await second.reload()
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await expect(second.getByTestId('auth-code')).toBeVisible()
  await expectResendCountdown(second)

  // The mailed code buys the password screen in tab A, and tab B follows it.
  await typeInto(
    page.getByTestId('auth-code'),
    await readPasswordResetCode(email),
  )
  await clickSubmit(expect, page.getByTestId('auth-submit'))
  await expect(page.getByTestId('auth-new-password')).toBeVisible()
  await expect(second.getByTestId('auth-new-password')).toBeVisible()
  await expect(second.getByTestId('auth-code')).toHaveCount(0)

  // A reload of tab B lands on the new password again, not back on the code it
  // never typed: the handshake answers the step the session stands on.
  await second.reload()
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await expect(second.getByTestId('auth-new-password')).toBeVisible()
  await expect(second.getByTestId('auth-code')).toHaveCount(0)

  // And it is a real screen rather than a drawing: the password typed in the tab
  // that proved nothing itself is accepted, on the grant its session holds. A
  // DIFFERENT passphrase, so a save that silently did nothing could not pass.
  await typeInto(second.getByTestId('auth-new-password'), RECOVERED_PASSWORD)
  await clickSubmit(expect, second.getByTestId('auth-submit'))
  await expect(second.getByTestId('self-user')).toHaveText(nameFromEmail(email))
})

test('sends a tab off its new-password screen when another tab of the browser asks a recovery code for a different address', async ({
  page,
  context,
}) => {
  // HIL-2562. A session holds one password recovery, so tab B asking a code for
  // another address moves the recovery there whole; tab A, already on the
  // password screen of its own address, is told at once and leaves it for the
  // field, keeping its address and saying why - it cannot save a password of an
  // address the session no longer recovers.
  const left = uniqueEmail()
  const moved = uniqueEmail()

  await createTestUser(expect, page, { email: left })
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await logout(expect, page)
  await createTestUser(expect, page, { email: moved })
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await logout(expect, page)

  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()

  // Tab B types its own address BEFORE tab A proves its code: an empty field of
  // the session follows the session's step, an address typed in it does not.
  const second = await context.newPage()
  await gotoPage(expect, second, '/')
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await typeInto(second.getByTestId('auth-identifier'), moved)
  await expect(second.getByTestId('auth-password')).toBeVisible()

  // Tab A recovers its address as far as the password screen.
  await typeInto(page.getByTestId('auth-identifier'), left)
  await expect(page.getByTestId('auth-password')).toBeVisible()
  await page.getByTestId('auth-recovery').click()
  await expect(page.getByTestId('auth-code')).toBeVisible()
  await typeInto(
    page.getByTestId('auth-code'),
    await readPasswordResetCode(left),
  )
  await clickSubmit(expect, page.getByTestId('auth-submit'))
  await expect(page.getByTestId('auth-new-password')).toBeVisible()

  await second.getByTestId('auth-recovery').click()
  await expect(second.getByTestId('auth-code')).toBeVisible()

  await expect(page.getByTestId('auth-new-password')).toHaveCount(0)
  await expect(page.getByTestId('auth-identifier')).toHaveValue(left)
  await expect(page.getByTestId('auth-notice')).toContainText(
    'another password recovery',
  )

  // The tab that moved keeps the recovery it asked for.
  await expect(second.getByTestId('auth-code')).toBeVisible()
})

// FIXME(F-037, 2026-10-26): test timeout waiting for auth-surface to close · свой · попытка 2 · HIL-1655
test.fixme('tells the tab that did not save the password that the flow succeeded', async ({
  page,
  context,
}) => {
  // HIL-649. The recovery leg's own case is the one that recovers a forgotten
  // password (:159); this case is here because the defect is here, and because the
  // case above already stages the two tabs it needs.
  // Saving the password signs the session in, and a sign-in rotates the token and
  // drops every OTHER socket of that session (HIL-582). Tab A therefore came back on
  // the new cookie carrying nothing, the gate saw a session that was up and closed the
  // surface — so the screen the flow had just earned was taken away before it could be
  // read. The flow ended in that tab, and never said it had succeeded.
  const email = uniqueEmail()

  await createTestUser(expect, page, { email })
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('profile-name')).toBeVisible()
  await logout(expect, page)

  // Tab A gets as far as the password screen, exactly as the case above does.
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await typeInto(page.getByTestId('auth-identifier'), email)
  await expect(page.getByTestId('auth-password')).toBeVisible()
  await page.getByTestId('auth-recovery').click()
  await expect(page.getByTestId('auth-code')).toBeVisible()
  await typeInto(
    page.getByTestId('auth-code'),
    await readPasswordResetCode(email),
  )
  await clickSubmit(expect, page.getByTestId('auth-submit'))
  await expect(page.getByTestId('auth-new-password')).toBeVisible()

  // Tab B of the same browser is the one that saves it, and so the one that acts.
  const second = await context.newPage()
  await gotoPage(expect, second, '/')
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await openSignIn(expect, second)
  await expect(second.getByTestId('auth-new-password')).toBeVisible()
  await typeInto(second.getByTestId('auth-new-password'), RECOVERED_PASSWORD)
  await clickSubmit(expect, second.getByTestId('auth-submit'))
  await expect(second.getByTestId('self-user')).toHaveText(nameFromEmail(email))

  // The case: tab A typed nothing and is told what happened anyway, rather than
  // being emptied. Nothing is clicked in it to get there.
  //
  // Waited for with toPass rather than a plain expect, for the same reason
  // session-rotation.spec.ts waits on the rotated cookie that way: what has to
  // happen first is a whole round trip of the browser's own - this tab's socket is
  // dropped by the sign-in, the tab reconnects, trades nothing, and only its new 101
  // carries the sentence. One expect timeout covers that on an idle box and does not
  // when the run shares the machine with a second demo lane.
  await expect(async () => {
    await expect(page.getByTestId('auth-heading')).toHaveText(
      'Password changed',
    )
  }).toPass()
  await expect(page.getByTestId('auth-continue')).toHaveText('Continue')

  // And read once is read everywhere (HIL-865): Continue in the tab that DID act
  // takes the panel off this one too. The truth is the row - clearSessionAck
  // clears the mark and republishes it to every live socket of the session - so
  // what closes the copy here is the cleared mark arriving, not the click.
  await continueFromDone(expect, second)
  await expect(second.getByTestId('auth-surface')).toHaveCount(0)

  // toPass for the same reason as above: this is a whole trip through the server
  // and back down the other tab's socket, not a local unmount.
  await expect(async () => {
    await expect(page.getByTestId('auth-surface')).toHaveCount(0)
  }).toPass()
})

test('lowers the standing panel in the other tab when the session logs out', async ({
  page,
  context,
}) => {
  const email = uniqueEmail()

  // Tab A registers from the gated profile, so its surface stands IN PLACE rather
  // than in a modal and the shell around it stays reachable. Continue is
  // deliberately not pressed: the session is signed in and still owes the sentence.
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('auth-surface')).toBeVisible()
  await submitRegistration(expect, page, email)
  await submitRegistrationCode(expect, page, await readRegisterCode(email))
  await submitFirstPassword(expect, page, PASSWORD)
  await expect(page.getByTestId('auth-heading')).toHaveText(
    'Your account is ready',
  )

  // Tab B typed nothing and finished nothing. The mark belongs to the SESSION
  // (HIL-875), so it arrives on this tab's own handshake and the gate raises the
  // same panel here — which is what makes the next step a two-tab case at all.
  const second = await context.newPage()
  await gotoPage(expect, second, '/')
  await expect(second.getByTestId('conn-state')).toHaveText('connected')
  await expect(second.getByTestId('auth-heading')).toHaveText(
    'Your account is ready',
  )
  await expect(second.getByTestId('auth-continue')).toBeVisible()

  // The case: the session ends with the panel still standing. What it announces is
  // about the account this session no longer has, so the logout takes it down; it
  // used to restate it instead, and tab B was left holding an announcement over an
  // anonymous shell, with nothing on screen that could answer it and no way out
  // but a reload.
  await logout(expect, page)

  // toPass because this is a whole trip through the server and back down the other
  // tab's socket, as in the recovery case above, and not a local unmount.
  await expect(async () => {
    await expect(second.getByTestId('auth-surface')).toHaveCount(0)
  }).toPass()
  await expect(second.getByTestId('modal')).toBeHidden()
  await expect(second.getByTestId('nav-profile-name')).toHaveCount(0)
})
