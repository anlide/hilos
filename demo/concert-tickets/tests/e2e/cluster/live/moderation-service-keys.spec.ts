import { expect, test as base } from '../../test.js'

import { PROFILE_NAME_SET_ACTION } from '../../../../../../framework/frontend/core/src/profile/profileRename.js'
import { resolveHilosPath } from '../../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../../framework/frontend/core/src/routing/hilosPages.js'
import {
  FRAMEWORK_MODERATION_KINDS,
  PAGE_READY,
  PASSWORD,
  SERVICE_KEYS_PATH,
  addModerationRule,
  borrowSetting,
  cleanupFixtures,
  clickSubmit,
  clusterCommandChannel,
  clusterNodeHost,
  clusterPlacementNode,
  countSentFrames,
  createTestAdmin,
  createTestUser,
  deliveryObject,
  dismissToasts,
  expectClusterLeaderUnchanged,
  expectClusterSingleAgents,
  expectServiceKeySource,
  gotoPage,
  inspectClusterNode,
  newClusterMasterPage,
  readClusterBrowserStand,
  readClusterNodeJournal,
  reserveModerationRules,
  serviceKeyRow,
  typeInto,
  watchClusterMasterUpgrades,
  watchSocketFrames,
  type TestCleanup,
} from '../../../../../../framework/frontend/e2e/index.js'
import { captureSetting } from '../../../../../../framework/frontend/scripts/settings.mjs'
import {
  credentialId,
  dictateExternalModerationVerdict,
  forgetExternalModelKey,
  readExternalModelRequests,
} from '../../../../../../framework/frontend/scripts/standExternalModel.mjs'
import {
  dictateModerationVerdict,
  forgetModelKey,
  modelKey,
  readModelRequests,
} from '../../../../../../framework/frontend/scripts/standModel.mjs'

const test = base.extend<{ cleanup: TestCleanup }>({
  cleanup: cleanupFixtures,
  trace: 'off',
})
const stand = readClusterBrowserStand()
const moderator = 'hilos_moderator'
const providers = [
  {
    provider: 'openai',
    model: 'stand-openai-model',
    protocol: 'chat-completions',
    code: 'LLM_OPENAI_API_KEY',
    source: 'From env',
    envKey: 'stand-openai-key',
    overrides: ['cluster-openai-first', 'cluster-openai-next'],
  },
  {
    provider: 'claude',
    model: 'stand-claude-model',
    protocol: 'messages',
    code: 'LLM_CLAUDE_API_KEY',
    source: 'Not set',
    envKey: null,
    overrides: ['cluster-claude-first'],
  },
] as const

function moderatorLifecycle(node: string) {
  return readClusterNodeJournal(stand.nodeLogs[node])
    .toString('utf8')
    .split('\n')
    .filter(
      (line) =>
        line.endsWith('] Daemon started with epoll') ||
        /\] Agent 'hilos_moderator' (started|stopped) on worker #\d+$/.test(
          line,
        ),
    )
}

test('the resident moderator uses the effective provider key on the first rename after a remote write', async ({
  browser,
  cleanup,
}) => {
  const before = await inspectClusterNode(stand, stand.follower)
  await expectClusterSingleAgents(expect, stand, [moderator])
  const profileNode = await clusterPlacementNode(expect, stand, moderator)
  const authorNode = stand.masters.find((node) => node !== profileNode)!
  const openParticipant = async (node: string) => {
    const page = await newClusterMasterPage(browser, stand, node)
    cleanup.defer(() => page.context().close())
    const upgrades = await watchClusterMasterUpgrades(expect, page, stand, node)
    cleanup.defer(() => upgrades.stop())
    return { page, upgrades }
  }

  const author = await openParticipant(authorNode)
  const admin = author.page
  const keyInputSession = await admin.context().newCDPSession(admin)
  cleanup.defer(() => keyInputSession.detach())
  let receiveAck: ((action: unknown, type: string) => void) | undefined
  const frames = watchSocketFrames(admin, ({ wire }) => {
    const frame = deliveryObject(wire)
    if (frame.type === 'action_success' || frame.type === 'action_error')
      receiveAck?.(deliveryObject(frame.data).action, frame.type)
  })
  cleanup.defer(frames.stop)
  const key = modelKey()
  cleanup.defer(() => forgetModelKey(key))
  cleanup.defer(() => forgetExternalModelKey(key))
  const kind = FRAMEWORK_MODERATION_KINDS.find(
    ({ kind }) => kind === 'hilos_profile_name',
  )!
  const rule = `Allow ordinary names. Cluster policy marker ${key}.`
  await createTestAdmin(expect, admin, {
    commandHost: clusterNodeHost(stand, authorNode),
  })
  await gotoPage(
    expect,
    admin,
    resolveHilosPath(HilosPages.MODERATION_KIND_RULES, { kind: kind.kind }),
    PAGE_READY,
  )
  reserveModerationRules(expect, admin, cleanup, kind, [rule])
  await addModerationRule(expect, admin, kind, rule)
  await gotoPage(expect, admin, SERVICE_KEYS_PATH, PAGE_READY)

  const textProvider = 'moderation.text.provider'
  const textModel = 'moderation.text.model'
  await borrowSetting(cleanup, textProvider)
  await borrowSetting(cleanup, textModel)
  const settings = clusterCommandChannel(stand, authorNode)
  const modal = admin.getByTestId('modal')
  const confirmReset = modal.getByTestId(
    'integrations-service-key-reset-confirm',
  )
  const pending = new Set<string>()
  for (const { code, source } of providers) {
    await expectServiceKeySource(expect, admin, code, source)
    cleanup.defer(async () => {
      if (!pending.has(code)) return
      receiveAck = undefined
      await gotoPage(expect, admin, SERVICE_KEYS_PATH, PAGE_READY)
      const row = serviceKeyRow(admin, code)
      const current = row.getByTestId('integrations-service-key-source')
      await expect(current).toHaveText(new RegExp(`^(${source}|Set here)$`))
      if ((await current.textContent())?.trim() === 'Set here') {
        await row.getByTestId('integrations-service-key-reset').click()
        await clickSubmit(expect, confirmReset)
        await expect(modal).toHaveCount(0)
      }
      await expectServiceKeySource(expect, admin, code, source)
    })
  }

  const prepareRename = async (name: string) => {
    const { page, upgrades } = await openParticipant(profileNode)
    const sends = countSentFrames(page, PROFILE_NAME_SET_ACTION)
    const user = await createTestUser(expect, page, {
      commandHost: clusterNodeHost(stand, profileNode),
    })
    await gotoPage(
      expect,
      page,
      resolveHilosPath(HilosPages.PROFILE),
      PAGE_READY,
    )
    await clickSubmit(expect, page.getByTestId('profile-edit'))
    await typeInto(page.getByTestId('step-up-password'), PASSWORD)
    await clickSubmit(expect, page.getByTestId('profile-name-step-up-confirm'))
    await typeInto(page.getByTestId('profile-name-input'), name)
    const save = await page.getByTestId('profile-rename-save').elementHandle()
    await save.click({ trial: true })
    expect(sends()).toBe(0)
    return { page, save, sends, user, upgrades }
  }

  const lifecycle = moderatorLifecycle(profileNode)
  expect(lifecycle).toEqual(
    expect.arrayContaining([
      expect.stringContaining('] Daemon started with epoll'),
      expect.stringContaining(`Agent '${moderator}' started on worker #`),
    ]),
  )
  const expectedRequests: Awaited<
    ReturnType<typeof readExternalModelRequests>
  > = []
  // Keep an answer on each route even for the missing-key check. A fallback
  // would then publish the name and leave an arrival under this rule's marker.
  await dictateModerationVerdict(key, true, 'ok')
  await dictateExternalModerationVerdict(key, true, 'ok')
  for (const {
    provider,
    model,
    protocol,
    code,
    source,
    envKey,
    overrides,
  } of providers) {
    await settings('settings:set', { key: textModel, value: model })
    await settings('settings:set', { key: textProvider, value: provider })
    for (const [index, value] of [...overrides, null].entries()) {
      const operation =
        value === null ? 'Reset' : index === 0 ? 'Set' : 'Replace'
      await test.step(`${operation} ${provider} on ${authorNode} and rename through ${profileNode} on ACK`, async () => {
        const name = `Ordinary ${provider} ${operation}`
        const { page, save, sends, user, upgrades } = await prepareRename(name)
        const credential = value ?? envKey
        if (credential !== null)
          await dictateExternalModerationVerdict(key, true, 'ok')
        await dismissToasts(admin)
        const row = serviceKeyRow(admin, code)
        if (value !== null) {
          await row.getByTestId('integrations-service-key-set').click()
          // CDP sends a native input event without naming the key in the report.
          await modal.getByTestId('integrations-service-key-input').click()
          await keyInputSession.send('Input.insertText', { text: value })
          pending.add(code)
        } else {
          await row.getByTestId('integrations-service-key-reset').click()
          const preview = modal.getByTestId(
            'integrations-service-key-reset-dialog',
          )
          await expect(preview).toContainText(source)
          if (envKey === null)
            await expect(preview).toContainText(
              'Moderation checks configured to use Claude will become unavailable.',
            )
        }
        const action =
          value === null
            ? 'integrations_service_key_reset'
            : 'integrations_service_key_set'
        const ack = new Promise<string>((resolve) => {
          receiveAck = (received, type) => {
            if (received === action) {
              receiveAck = undefined
              resolve(type)
            }
          }
        })
        await Promise.all([
          ack.then((type) => {
            expect(type, `${operation} ACK on ${authorNode}`).toBe(
              'action_success',
            )
            return save.evaluate((button) => {
              if (
                !(button instanceof HTMLButtonElement) ||
                !button.isConnected ||
                button.matches(':disabled') ||
                button.closest('[inert], [aria-disabled="true"]') ||
                !button.checkVisibility({ visibilityProperty: true })
              ) {
                throw new Error('The prepared Save button was unavailable.')
              }
              const rect = button.getClientRects().item(0)
              if (!rect) throw new Error('The prepared Save button has no box.')
              const left = Math.max(0, rect.left)
              const right = Math.min(window.innerWidth, rect.right)
              const top = Math.max(0, rect.top)
              const bottom = Math.min(window.innerHeight, rect.bottom)
              if (left >= right || top >= bottom) {
                throw new Error('The prepared Save button is out of view.')
              }
              const target = document.elementFromPoint(
                (left + right) / 2,
                (top + bottom) / 2,
              )
              if (!button.contains(target)) {
                throw new Error('The prepared Save button missed the hit test.')
              }
              button.click()
            })
          }),
          clickSubmit(
            expect,
            value === null
              ? confirmReset
              : modal.getByTestId('integrations-service-key-submit'),
          ),
        ])

        if (credential === null) {
          await expect(page.getByTestId('profile-rename-error')).toHaveText(
            'Names cannot be checked right now.',
          )
          await expect(page.getByTestId('profile-name')).toHaveText(user.name)
          expect((await captureSetting(textProvider)).rawValue).toBe('claude')
        } else {
          await expect(page.getByTestId('modal')).toBeHidden()
          await expect(page.getByTestId('profile-name')).toHaveText(name)
          expectedRequests.push({
            ordinal: expectedRequests.length + 1,
            key,
            destination: provider,
            protocol,
            model,
            credential: credentialId(credential),
            imageHashes: [],
          })
        }
        expect(sends()).toBe(1)
        expect(await readExternalModelRequests(key)).toEqual(expectedRequests)
        expect(await readModelRequests(key)).toEqual([])
        await upgrades.assert()
        await expect(modal).toHaveCount(0)
        await expectServiceKeySource(
          expect,
          admin,
          code,
          value === null ? source : 'Set here',
        )
        if (value === null) pending.delete(code)
      })
    }
  }
  await author.upgrades.assert()
  await expectClusterSingleAgents(expect, stand, [moderator])
  expect(await clusterPlacementNode(expect, stand, moderator)).toBe(profileNode)
  expect(moderatorLifecycle(profileNode)).toEqual(lifecycle)
  await expectClusterLeaderUnchanged(expect, stand, before)
})
