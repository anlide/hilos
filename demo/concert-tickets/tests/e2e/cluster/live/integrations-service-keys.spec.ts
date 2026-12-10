import { createHash } from 'node:crypto'

import { expect, test as base } from '../../test.js'

import {
  INTEGRATIONS_SERVICE_KEYS_TABLE,
  INTEGRATIONS_SERVICE_KEY_SLOT,
  SERVICE_KEY_SOURCE_FIELD,
} from '../../../../../../framework/frontend/core/src/admin/integrations/hilosIntegrationsServiceKeys.js'
import { resolveHilosPath } from '../../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../../framework/frontend/core/src/routing/hilosPages.js'
import {
  PASSWORD,
  SERVICE_KEYS_PATH,
  borrowOAuthProvider,
  cleanupFixtures,
  clickSubmit,
  deliveryObject,
  dismissToasts,
  expectClusterLeaderUnchanged,
  expectServiceKeySource,
  gotoPage,
  inspectClusterNode,
  login,
  newClusterMasterPage,
  openIntegrationsFromDashboard,
  openSignIn,
  readClusterBrowserStand,
  serviceKeyRow,
  signInAs,
  signUpAs,
  typeInto,
  uniqueEmail,
  watchClientDocument,
  watchClusterMasterUpgrades,
  watchSocketFrames,
  type TestCleanup,
} from '../../../../../../framework/frontend/e2e/index.js'
import { setAdmin } from '../../../../../../framework/frontend/scripts/adminGrant.mjs'
import { declareOAuthAccount } from '../../../../../../framework/frontend/scripts/standOAuth.mjs'
import { seedTestUser } from '../../../../../../framework/frontend/scripts/testUser.mjs'

const test = base.extend<{ cleanup: TestCleanup }>({
  cleanup: cleanupFixtures,
  trace: 'off',
})
const stand = readClusterBrowserStand()

test('a saved GitHub key governs the next cluster sign-in and Integrations stays live', async ({
  browser,
  cleanup,
}) => {
  const authorNode = stand.leader
  const observerNode = stand.follower
  const thirdNode = stand.masters.find(
    (node) => node !== authorNode && node !== observerNode,
  )!
  expect(stand.masters).toHaveLength(5)
  const before = await inspectClusterNode(stand, observerNode)
  await expectClusterLeaderUnchanged(expect, stand, before)

  const profile = 'github'
  const code = `oauth:${profile}`
  const envSecret = 'stand-github-secret'
  const firstSecret = 'cluster-github-first-key'
  const replacement = 'cluster-github-replacement-key'
  const containsSecret = (text: string) =>
    [envSecret, firstSecret, replacement, 'stand-watchdog-password'].some(
      (secret) => text.includes(secret),
    )

  const openParticipant = async (node: string) => {
    const page = await newClusterMasterPage(browser, stand, node)
    cleanup.defer(() => page.context().close())
    const upgrades = await watchClusterMasterUpgrades(expect, page, stand, node)
    cleanup.defer(() => upgrades.stop())

    const sources: unknown[] = []
    let leaked = false
    let receiveReply: ((frame: Record<string, unknown>) => void) | undefined
    const frames = watchSocketFrames(page, ({ raw, wire }) => {
      leaked ||= raw !== undefined && containsSecret(raw)
      const frame = deliveryObject(wire)
      const data = deliveryObject(frame.data)
      if (
        frame.type === 'table_viewport_delta' &&
        data.page === HilosPages.INTEGRATIONS_SECRETS &&
        data.tableKey === INTEGRATIONS_SERVICE_KEYS_TABLE &&
        data.rowKey === code &&
        data.kind === 'row_updated'
      ) {
        const slots = deliveryObject(deliveryObject(data.row).slots)
        sources.push(
          deliveryObject(slots[INTEGRATIONS_SERVICE_KEY_SLOT])[
            SERVICE_KEY_SOURCE_FIELD
          ],
        )
      }
      receiveReply?.(frame)
    })
    cleanup.defer(frames.stop)

    return {
      page,
      upgrades,
      sources,
      untilReply(action: string) {
        return new Promise<Record<string, unknown>>((resolve) => {
          receiveReply = (frame) => {
            if (
              (frame.type === 'action_success' ||
                frame.type === 'action_error') &&
              deliveryObject(frame.data).action === action
            ) {
              receiveReply = undefined
              resolve(frame)
            }
          }
        })
      },
      async expectNoSecret() {
        expect(frames.sockets(), `WebSocket on ${node}`).toBeGreaterThan(0)
        expect(leaked, `Secret in a server frame on ${node}`).toBe(false)
        expect(
          containsSecret(await page.content()),
          `Secret in DOM on ${node}`,
        ).toBe(false)
      },
    }
  }

  const email = uniqueEmail()
  const account = await declareOAuthAccount(profile, {
    email,
    name: 'Cluster OAuth Viewer',
    expectedClientSecretSha256: createHash('sha256')
      .update(envSecret)
      .digest('hex'),
  })
  const expectProviderSecret = (secret: string) =>
    declareOAuthAccount(profile, {
      subject: account.subject,
      login: account.login,
      name: account.name,
      email: account.email,
      expectedClientSecretSha256: createHash('sha256')
        .update(secret)
        .digest('hex'),
    })

  const prepareSignIn = async (node: string, firstSignIn = false) => {
    const participant = await openParticipant(node)
    const { page } = participant
    await gotoPage(expect, page, '/profile')
    const githubButton = page.getByTestId(`auth-icon-oauth-${profile}`)
    await githubButton.click({ trial: true })
    return async () => {
      // Read the button state once before Playwright can wait for actionability.
      const available = githubButton
        .and(page.getByRole('button', { disabled: false }))
        .filter({ visible: true })
      expect(
        await available.count(),
        `GitHub sign-in is ready on ${node}`,
      ).toBe(1)
      await Promise.all([
        firstSignIn ? signUpAs(page, account) : signInAs(page, account),
        githubButton.click(),
      ])
      const identity = page.getByTestId('profile-identity-email')
      const error = page.getByTestId('auth-error')
      await expect(identity.or(error)).toBeVisible()
      expect(
        await error.allTextContents(),
        `OAuth exchange through ${node}`,
      ).toEqual([])
      await expect(identity).toHaveText(email)
      await participant.upgrades.assert()
      await participant.expectNoSecret()
    }
  }

  const author = await openParticipant(authorNode)
  const observer = await openParticipant(observerNode)
  const watchdog = 'WATCHDOG_ALERT_SMTP_PASSWORD'
  await test.step('the open Integrations views show one partially configured key', async () => {
    const admin = await seedTestUser({ email: uniqueEmail() })
    await setAdmin(admin.userId, true)
    for (const { page } of [author, observer]) {
      await gotoPage(expect, page, '/')
      await openSignIn(expect, page)
      await login(expect, page, admin.email, PASSWORD)
      await expect(page.getByTestId('nav-admin')).toHaveAttribute(
        'data-access',
        'full',
      )
    }

    await gotoPage(expect, author.page, resolveHilosPath(HilosPages.DASHBOARD))
    await openIntegrationsFromDashboard(expect, author.page)
    await expect(
      author.page.getByTestId('integrations-overview-service-keys'),
    ).toContainText(/\b1 set on some nodes\b/u)

    for (const { page } of [author, observer]) {
      await gotoPage(expect, page, SERVICE_KEYS_PATH)
      await expectServiceKeySource(expect, page, code, 'From env')
      await expect(
        serviceKeyRow(page, watchdog).getByTestId(
          'integrations-service-key-value',
        ),
      ).toHaveText('Set on 2 of 5 nodes')
    }
  })
  const observerDocument = await watchClientDocument(observer.page)
  cleanup.defer(() => observerDocument.dispose())

  await test.step(`the first env sign-in through ${thirdNode} creates the account`, async () => {
    const signIn = await prepareSignIn(thirdNode, true)
    await signIn()
  })
  await borrowOAuthProvider(cleanup, code)

  const setKeyAndSignIn = async (secret: string) => {
    await expectProviderSecret(secret)
    const signIn = await prepareSignIn(observerNode)
    const modal = author.page.getByTestId('modal')
    await dismissToasts(author.page)
    await serviceKeyRow(author.page, code)
      .getByTestId('integrations-service-key-set')
      .click()
    await typeInto(modal.getByTestId('integrations-service-key-input'), secret)

    const afterAck = author
      .untilReply('integrations_service_key_set')
      .then((frame) => {
        expect(frame.type, `Service key write ACK on ${authorNode}`).toBe(
          'action_success',
        )
        return signIn()
      })
    await Promise.all([
      afterAck,
      clickSubmit(expect, modal.getByTestId('integrations-service-key-submit')),
    ])
    await expect(modal).toHaveCount(0)
  }

  await test.step(`Set on ${authorNode} acknowledges before the first new exchange through ${observerNode}`, async () => {
    const mark = observer.sources.length
    await setKeyAndSignIn(firstSecret)
    await expect.poll(() => observer.sources.slice(mark)).toContain('here')
    await expectServiceKeySource(expect, observer.page, code, 'Set here')
    await observerDocument.unchanged()
    await observer.expectNoSecret()
    await author.expectNoSecret()
  })

  await test.step(`Replace on ${authorNode} acknowledges before the first new exchange through ${observerNode}`, async () => {
    await setKeyAndSignIn(replacement)
    await expectServiceKeySource(expect, observer.page, code, 'Set here')
    await observerDocument.unchanged()
    await observer.expectNoSecret()
    await author.expectNoSecret()
  })

  await test.step(`Reset on ${observerNode} acknowledges before the first new exchange through ${thirdNode}`, async () => {
    await expectProviderSecret(envSecret)
    const signIn = await prepareSignIn(thirdNode)
    const modal = observer.page.getByTestId('modal')
    await serviceKeyRow(observer.page, code)
      .getByTestId('integrations-service-key-reset')
      .click()
    await expect(modal.getByText('From env', { exact: true })).toBeVisible()
    const mark = author.sources.length

    const afterAck = observer
      .untilReply('integrations_service_key_reset')
      .then((frame) => {
        expect(frame.type, `Service key reset ACK on ${observerNode}`).toBe(
          'action_success',
        )
        return signIn()
      })
    await Promise.all([
      afterAck,
      clickSubmit(
        expect,
        modal.getByTestId('integrations-service-key-reset-confirm'),
      ),
    ])
    await expect(modal).toHaveCount(0)
    await expect.poll(() => author.sources.slice(mark)).toContain('env')
    await expectServiceKeySource(expect, author.page, code, 'From env')
    await expectServiceKeySource(expect, observer.page, code, 'From env')
    await observerDocument.unchanged()
    await observer.expectNoSecret()
    await author.expectNoSecret()
  })

  await test.step('the differing key links to the Daemon environment view', async () => {
    const mismatchPath = resolveHilosPath(HilosPages.DAEMON_ENV_MISMATCH)
    await serviceKeyRow(observer.page, watchdog)
      .getByRole('link', { name: 'Environment differences' })
      .click()
    await expect(observer.page).toHaveURL(mismatchPath)
  })

  await author.upgrades.assert()
  await observer.upgrades.assert()
  await expectClusterLeaderUnchanged(expect, stand, before)
})
