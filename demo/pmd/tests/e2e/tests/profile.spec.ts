import type { Page, WebSocketRoute } from '@playwright/test'
import { test, expect } from '../test.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_ACTION,
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_PAGE_RESPONSE,
  SIGNAL_TYPE_SIGNAL_BATCH,
} from '../../../../../framework/frontend/core/src/protocol/constants.js'
import { PUSH_ACTION_SUBSCRIBE } from '../../../../../framework/frontend/core/src/notifications/pushSubscription.js'
import { isApplicationSocket } from '../../../../../framework/frontend/e2e/socket.js'
import { createStandCommandChannel } from '../../../../../framework/frontend/scripts/standCommand.mjs'
import {
  PASSWORD,
  clickSubmit,
  typeInto,
  gotoPage,
  expectPageReady,
  createTestUser,
  createSocketFrameReader,
  deliveryObject as object,
  expectDocumentUnchanged,
  grantAdminToSelf,
  holdPageReply,
  markDocument,
  sessionToken,
  type SocketFrame,
} from '../../../../../framework/frontend/e2e/index.js'

import {
  dictateModerationVerdict,
  modelKey,
} from '../../../../../framework/frontend/scripts/standModel.mjs'
import {
  countSentFrames,
  expectProfileNameSnapshot,
  watchProfileRenameFrames,
} from '../../../../../framework/frontend/e2e/index.js'

/** Confirm a password-backed protected operation inside an open profile modal. */
async function confirmStepUp(page: Page, confirmId: string): Promise<void> {
  await typeInto(page.getByTestId('step-up-password'), PASSWORD)
  await clickSubmit(expect, page.getByTestId(confirmId))
}

// Profile e2e: the framework-owned profile page (hilos_profile) reached from the
// navbar, and the edit-in-modal rename. The profile is a signed-in-only surface
// (AUTHENTICATED page guard), so each test establishes a user first; an anonymous
// visitor gets the sign-in surface in place instead (covered by auth.spec.ts).
// Success is state-driven — the committed name arrives over the self-connection
// data and closes the modal. A rename is moderated by the stand's model, so each
// one first dictates a permitting verdict under a key the new name carries
// (framework/frontend/scripts/standModel.mjs). A refused name and an
// unanswering model are proved by rename-moderation.spec.ts.

test('navigates the named profile and its native sections without reloading', async ({
  page,
}) => {
  await test.step('the navbar links the current user to the profile page', async () => {
    let fullLoads = 0
    page.on('load', () => {
      fullLoads += 1
    })

    const { name, email } = await createTestUser(expect, page)
    const loadsAfterColdLoad = fullLoads

    await expect(page.getByTestId('nav-profile')).toBeVisible()
    await expect(
      page.getByTestId('nav-profile').getByTestId('hilos-avatar'),
    ).toHaveText(name.charAt(0).toUpperCase())
    await expect(page.getByTestId('nav-profile')).toHaveAccessibleName(name)
    await expect(page.getByTestId('nav-profile')).toHaveAttribute('title', name)
    await page.getByTestId('nav-profile').click()

    // Reached over the live socket with no document reload.
    expect(new URL(page.url()).pathname).toBe('/profile')
    await expect(page.getByTestId('profile-name')).toBeVisible()
    await expect(
      page.getByTestId('profile-identity').getByTestId('hilos-avatar'),
    ).toHaveText(name.charAt(0).toUpperCase())
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name)
    const sections = [
      'sign-in',
      'notifications',
      'sessions',
      'devices',
      'security',
      'agreements',
      'data',
    ]
    for (const section of sections) {
      await clickSubmit(
        expect,
        page.getByTestId(
          `hilos-page-tab-hilos_profile_${section.replaceAll('-', '_')}`,
        ),
      )
      expect(new URL(page.url()).pathname).toBe(`/profile/${section}`)
      await expect(page.getByRole('heading', { level: 1 })).toHaveText(name)
      await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1)
      if (section === 'sessions' || section === 'devices') {
        await test.step('the profile session and device pages expose one named surface', async () => {
          await expect(page.getByRole('heading', { level: 1 })).toHaveText(name)
          await expect(page.getByTestId(`profile-${section}`)).toHaveAttribute(
            'aria-label',
            section === 'sessions' ? 'Sessions' : 'Devices',
          )
          if (section === 'devices')
            await expect(page.getByTestId('profile-devices')).toBeVisible()
        })
      }
      await clickSubmit(
        expect,
        page.getByTestId('hilos-page-tab-hilos_profile'),
      )
      await expect(page.getByTestId('profile-name')).toBeVisible()
    }
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    expect(fullLoads).toBe(loadsAfterColdLoad)
    await gotoPage(expect, page, '/profile/data')
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name)
    await expect(page.getByTestId('data-export-prepare')).toBeVisible()
    await page.reload()
    await expectPageReady(expect, page)
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name)
    await expect(page.getByTestId('profile-identity-email')).toHaveText(email)
    await clickSubmit(expect, page.getByTestId('hilos-page-tab-hilos_profile'))
    await expect(page.getByTestId('profile-name')).toHaveText(name)
    await page.goBack()
    await expectPageReady(expect, page)
    await expect(page).toHaveURL(/\/profile\/data$/)
    await expect(page.getByTestId('data-export-prepare')).toBeVisible()
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name)
  })
})

// PMD registers email only. Populate durable devices through the normal global
// subscribe action on a setup tab of each account, without changing its channels.
async function registerDevice(page: Page, endpoint: string, userAgent: string) {
  const requestId = 'register-device'
  let reply: unknown
  let server: WebSocketRoute | undefined
  await page.routeWebSocket(isApplicationSocket, (client) => {
    server = client.connectToServer()
    const read = createSocketFrameReader(1)
    server.onMessage((message) => {
      client.send(message)
      for (const { wire } of read(message)) {
        const frame = object(wire)
        if (frame.requestId === requestId) reply = frame
      }
    })
  })
  await gotoPage(expect, page, '/')
  if (!server) throw new Error('Missing device registration socket')
  server.send(
    JSON.stringify({
      type: SIGNAL_TYPE_ACTION,
      action: PUSH_ACTION_SUBSCRIBE,
      requestId,
      data: { endpoint, userAgent, p256dh: 'p256dh-key', auth: 'auth-secret' },
    }),
  )
  await expect
    .poll(() => reply)
    .toMatchObject({
      type: SIGNAL_TYPE_ACTION_SUCCESS,
      data: { action: PUSH_ACTION_SUBSCRIBE },
    })
}

function sessionOwner({ wire }: SocketFrame) {
  const frame = object(wire)
  if (frame.type !== SIGNAL_HANDSHAKE_RESPONSE) return
  return object(object(object(frame.data).entities).currentUser).id
}

function deviceSection({ wire }: SocketFrame) {
  const frame = object(wire)
  const data = object(frame.data)
  if (
    frame.type !== SIGNAL_TYPE_PAGE_RESPONSE ||
    data.page !== HilosPages.PROFILE_DEVICES
  )
    return
  return object(object(object(data.payload).data).notificationPreferences)
}

// Let a full Devices answer through while holding just the session of the
// restored administrator, including when both travel in one physical batch.
async function holdRestoredSession(page: Page, admin: number) {
  const frames: SocketFrame[] = []
  const forwarded: SocketFrame[] = []
  let armed = false
  let sockets = 0
  const held: Array<() => void> = []
  await page.routeWebSocket(isApplicationSocket, (client) => {
    const server = client.connectToServer()
    const read = createSocketFrameReader(++sockets)
    const sent = createSocketFrameReader(sockets)
    let closed = false
    client.onClose((code, reason) => {
      closed = true
      void server.close({ code, reason })
    })
    function forward(message: string | Buffer) {
      if (closed) return
      client.send(message)
      forwarded.push(...sent(message))
    }
    server.onMessage((message) => {
      const decoded = read(message)
      frames.push(...decoded)
      const sessions = decoded.filter((frame) => sessionOwner(frame) === admin)
      if (!armed || !sessions.length || typeof message !== 'string')
        return forward(message)
      const outer = object(JSON.parse(message))
      const part = (items: SocketFrame[]) =>
        outer.type === SIGNAL_TYPE_SIGNAL_BATCH
          ? JSON.stringify({
              ...outer,
              data: {
                ...object(outer.data),
                frames: items.map(({ wire }) => wire),
              },
            })
          : message
      held.push(() => forward(part(sessions)))
      const rest = decoded.filter((frame) => !sessions.includes(frame))
      if (rest.length) forward(part(rest))
    })
  })
  function release() {
    armed = false
    for (const send of held.splice(0)) send()
  }
  return {
    frames,
    forwarded,
    arm() {
      armed = true
    },
    release,
    dispose: release,
  }
}

for (const first of ['session', 'page'] as const) {
  test(`Devices waits for its owner with the ${first} answer first`, async ({
    page,
    browser,
    context,
    baseURL,
    ignoreHTTPSErrors,
    timezoneId,
  }) => {
    const command = createStandCommandChannel({ timeoutMs: 5_000 })
    const setup = await context.newPage()
    const admin = await grantAdminToSelf(expect, setup)
    const token = await sessionToken(setup)
    const endpoint = `https://push.example.test/device/${admin}`
    await registerDevice(setup, endpoint, 'Mozilla/5.0 (Linux) Firefox/130.0')
    await setup.close()
    const other = await browser.newContext({
      baseURL,
      ignoreHTTPSErrors,
      timezoneId,
    })
    try {
      const tab = await other.newPage()
      const user = await createTestUser(expect, tab)
      await registerDevice(
        tab,
        `https://push.example.test/device/${user.userId}`,
        'Mozilla/5.0 (iPhone) Safari/605.1',
      )
      await command('impersonate:start', {
        sessionToken: token,
        targetUserId: user.userId,
      })
      // Supply the browser's local subscription on the self-signed stand.
      // Permission and service-worker registration both require trusted TLS.
      await page.addInitScript((endpoint) => {
        Object.defineProperty(Notification, 'permission', { value: 'granted' })
        Object.defineProperty(navigator.serviceWorker, 'register', {
          value: async () => ({
            pushManager: {
              getSubscription: async () => ({ endpoint, getKey: () => null }),
            },
          }),
        })
      }, endpoint)
      const gate =
        first === 'session'
          ? await holdPageReply(page, HilosPages.PROFILE_DEVICES, {
              initiallyArmed: false,
              passSession: true,
            })
          : await holdRestoredSession(page, admin)
      try {
        await gotoPage(
          expect,
          page,
          resolveHilosPath(HilosPages.PROFILE_DEVICES),
        )
        const rows = page.getByTestId('profile-device-row')
        const remove = page.getByTestId('profile-device-remove')
        const confirm = page.getByTestId('profile-device-remove-confirm')
        const push = page.getByTestId(
          'hilos-notification-preference-toggle-push',
        )
        const banner = page.getByTestId('impersonation-banner')
        await expect(banner).toBeVisible()
        await expect(rows).toHaveCount(1)
        await expect(rows).toContainText('Safari on iPhone')
        await expect(remove).toBeEnabled()
        await clickSubmit(expect, remove)
        await expect(confirm).toBeEnabled()
        await markDocument(page)
        const initial = gate.forwarded.find(
          (frame) => deviceSection(frame)?.userId === user.userId,
        )
        expect(initial).toBeDefined()
        const onSocket = (frame: SocketFrame) =>
          frame.socket === initial?.socket
        const hasSession = (frames: SocketFrame[]) =>
          frames.some(
            (frame) => onSocket(frame) && sessionOwner(frame) === admin,
          )
        const hasPage = (frames: SocketFrame[]) =>
          frames.some(
            (frame) =>
              onSocket(frame) && deviceSection(frame)?.userId === admin,
          )
        gate.arm()
        await command('impersonate:stop', { sessionToken: token })
        await expect
          .poll(() => [hasSession(gate.frames), hasPage(gate.frames)])
          .toEqual([true, true])
        expect([hasSession(gate.forwarded), hasPage(gate.forwarded)]).toEqual([
          first === 'session',
          first === 'page',
        ])
        await expect(banner).toBeVisible({ visible: first === 'page' })
        await expect(confirm).toHaveCount(0)
        await expect(remove).toHaveCount(0)
        await expect(push).toHaveCount(0)
        await expect(rows).toHaveCount(0)
        await expectDocumentUnchanged(expect, page)
        gate.release()
        expect([hasSession(gate.forwarded), hasPage(gate.forwarded)]).toEqual([
          true,
          true,
        ])
        await expect(banner).toBeHidden()
        await expect(rows).toHaveCount(1)
        await expect(rows).toContainText('Firefox on Linux')
        await expect(rows.getByTestId('profile-device-this')).toBeVisible()
        await expect(push).toHaveCount(0)
        await expect(confirm).toHaveCount(0)
        await expect(remove).toBeEnabled()
        await clickSubmit(expect, remove)
        await clickSubmit(expect, confirm)
        await expect(confirm).toHaveCount(0)
        await expect(rows).toHaveCount(0)
        await expect(page.getByTestId('profile-devices')).toBeVisible()
        await expectDocumentUnchanged(expect, page)
      } finally {
        gate.dispose()
      }
    } finally {
      await other.close()
    }
  })
}

test('renames the current user through the edit modal', async ({ page }) => {
  await createTestUser(expect, page)
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('conn-state')).toHaveText('connected')
  await expect(page.getByTestId('profile-name')).toBeVisible()

  const key = modelKey()
  const newName = `Renamed ${key}`
  await dictateModerationVerdict(key, true, 'ok')

  await page.getByTestId('profile-edit').click()
  await confirmStepUp(page, 'profile-name-step-up-confirm')
  // Nothing to save until the name differs from the live one.
  await expect(page.getByTestId('profile-rename-save')).toBeDisabled()
  await expect(page.getByTestId('profile-rename-cancel')).toBeVisible()
  await typeInto(page.getByTestId('profile-name-input'), newName)
  await page.getByTestId('profile-rename-save').click()

  // The backend moderates (approved) and renames; the committed name lands over
  // the self-connection data, which closes the modal and updates the card.
  await expect(page.getByTestId('modal')).toBeHidden()
  await expect(page.getByTestId('profile-name')).toHaveText(newName)
})

test('restores and discards valid and invalid unsent name drafts', async ({
  page,
}) => {
  const wire = watchProfileRenameFrames(page)
  const sends = countSentFrames(page, 'hilos_profile_name_set')
  try {
    const user = await createTestUser(expect, page)
    await gotoPage(expect, page, '/profile')
    for (const draft of ['Unsent name', 'X']) {
      await test.step(`F5 restores the unsent ${draft.length === 1 ? 'invalid' : 'valid'} name draft without a name action`, async () => {
        await clickSubmit(expect, page.getByTestId('profile-edit'))
        if (draft === 'Unsent name')
          await confirmStepUp(page, 'profile-name-step-up-confirm')
        await typeInto(page.getByTestId('profile-name-input'), draft)
        const before = await expectProfileNameSnapshot(
          expect,
          wire,
          user.userId,
          null,
        )
        await page.reload()
        await expectProfileNameSnapshot(
          expect,
          wire,
          user.userId,
          null,
          before.socket,
        )
        await expectPageReady(expect, page)
        await expect(page.getByTestId('profile-name-input')).toHaveValue(draft)
        await expect(page.getByTestId('profile-name')).toHaveText(user.name)
        await expect(page.getByTestId('conflict-badge')).toBeHidden()
        if (draft.length === 1)
          await expect(page.getByTestId('profile-rename-save')).toBeDisabled()
        else await expect(page.getByTestId('profile-rename-save')).toBeEnabled()
        await clickSubmit(expect, page.getByTestId('profile-rename-cancel'))
        await clickSubmit(expect, page.getByTestId('modal-confirm-discard'))
        const closed = wire.snapshots.at(-1)!
        await page.reload()
        await expectProfileNameSnapshot(
          expect,
          wire,
          user.userId,
          null,
          closed.socket,
        )
        await expectPageReady(expect, page)
        await expect(page.getByTestId('modal')).toBeHidden()
        expect(sends()).toBe(0)
      })
    }
  } finally {
    await test.info().attach('unsent-name-wire', {
      body: JSON.stringify({ nameActions: sends(), ...wire }, null, 2),
      contentType: 'application/json',
    })
    wire.stop()
  }
})

test('surfaces a conflict when the name changes in another tab', async ({
  context,
}) => {
  // Two tabs share the session cookie within one context, so binding the
  // fixture account in the first tab establishes the identity for both.
  const tabA = await context.newPage()
  const wireA = watchProfileRenameFrames(tabA)
  const user = await createTestUser(expect, tabA)
  await gotoPage(expect, tabA, '/profile')
  await expect(tabA.getByTestId('conn-state')).toHaveText('connected')
  await expect(tabA.getByTestId('profile-name')).toBeVisible()

  const tabB = await context.newPage()
  const wireB = watchProfileRenameFrames(tabB)
  await gotoPage(expect, tabB, '/profile')
  await expect(tabB.getByTestId('conn-state')).toHaveText('connected')
  await expect(tabB.getByTestId('profile-name')).toBeVisible()

  // Tab B starts editing with a divergent draft, but does not submit.
  await tabB.getByTestId('profile-edit').click()
  await confirmStepUp(tabB, 'profile-name-step-up-confirm')
  await typeInto(tabB.getByTestId('profile-name-input'), 'Tab B Name')

  // Tab A renames the same user. Only its name goes to moderation — tab B never
  // submits — so only its name carries a key and a dictated permission.
  const key = modelKey()
  const tabAName = `Tab A ${key}`
  await dictateModerationVerdict(key, true, 'ok')

  await tabA.getByTestId('profile-edit').click()
  await typeInto(tabA.getByTestId('profile-name-input'), tabAName)
  await tabA.getByTestId('profile-rename-save').click()
  await expect(tabA.getByTestId('profile-name')).toHaveText(tabAName)
  const done = await expectProfileNameSnapshot(expect, wireA, user.userId, {
    name: tabAName,
    phase: 'done',
  })
  await expectProfileNameSnapshot(expect, wireB, user.userId, {
    requestId: done.state.change!.requestId,
    phase: 'done',
  })
  await test.info().attach('two-tab-name-wire', {
    body: JSON.stringify({ tabA: wireA, tabB: wireB }, null, 2),
    contentType: 'application/json',
  })
  wireA.stop()
  wireB.stop()

  // Tab B's open modal sees the incoming change, flags a conflict, and says it on
  // its one line of messages; Merge is not offered for a name.
  await expect(tabB.getByTestId('conflict-badge')).toBeVisible()
  await expect(tabB.getByTestId('profile-edit-notice')).toContainText(
    'Changed elsewhere to',
  )
  await expect(tabB.getByTestId('conflict-merge')).toHaveCount(0)
  await expect(tabB.getByTestId('profile-rename-save')).toBeDisabled()

  // Taking theirs adopts Tab A's name, clears the conflict, and leaves nothing to
  // save.
  await tabB.getByTestId('conflict-accept-theirs').click()
  await expect(tabB.getByTestId('conflict-badge')).toBeHidden()
  await expect(tabB.getByTestId('profile-edit-notice')).toContainText(
    'Updated just now',
  )
  await expect(tabB.getByTestId('profile-rename-save')).toBeDisabled()

  await tabB.getByTestId('profile-rename-cancel').click()
  await expect(tabB.getByTestId('modal')).toBeHidden()
})
