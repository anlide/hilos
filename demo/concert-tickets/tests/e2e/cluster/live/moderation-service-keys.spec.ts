import { expect, test as base } from '../../test.js'

import { PROFILE_NAME_SET_ACTION } from '../../../../../../framework/frontend/core/src/profile/profileRename.js'
import {
  SIGNAL_HANDSHAKE_RESPONSE,
  SIGNAL_TYPE_ACTION,
} from '../../../../../../framework/frontend/core/src/protocol/constants.js'
import {
  profileNameStateSchema,
  SIGNAL_PROFILE_NAME_STATE,
  type HilosProfileNameChange,
} from '../../../../../../framework/frontend/core/src/protocol/profileNameStateSignal.js'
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
  watchDeliveryFrames,
  watchSocketFrames,
  type DeliveryFrameLog,
  type SignedInUser,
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

function renameRequests(delivery: DeliveryFrameLog) {
  return delivery.sent.filter(({ wire }) => {
    const request = deliveryObject(wire)
    return (
      request.type === SIGNAL_TYPE_ACTION &&
      request.action === PROFILE_NAME_SET_ACTION
    )
  })
}

function observeRename(
  delivery: DeliveryFrameLog,
  user: SignedInUser,
  name: string,
) {
  const request = renameRequests(delivery).find(
    ({ wire }) => deliveryObject(deliveryObject(wire).data).name === name,
  )
  type Position = { message: number; inner: number }
  const phases: Array<Position & { phase: HilosProfileNameChange['phase'] }> =
    []
  let requestId: string | null = null
  let firstResponse: (Position & { name: 'old' | 'new' | 'other' }) | null =
    null
  let firstNewName: Position | null = null

  // The handshake carries the identity. The rename state carries the attempt ID.
  for (const packet of delivery.packets) {
    if (!request || packet.socket !== request.socket || packet.at < request.at)
      continue
    for (const [inner, frame] of packet.frames.entries()) {
      const wire = deliveryObject(frame.wire)
      const position = { message: packet.message, inner }
      if (wire.type === SIGNAL_PROFILE_NAME_STATE) {
        const parsed = profileNameStateSchema.safeParse(wire.data)
        if (!parsed.success || parsed.data.userId !== user.userId) continue
        const change = parsed.data.change
        if (change?.name !== name) continue
        requestId ??= change.requestId
        if (change.requestId === requestId)
          phases.push({ ...position, phase: change.phase })
      } else if (wire.type === SIGNAL_HANDSHAKE_RESPONSE) {
        const entities = deliveryObject(deliveryObject(wire.data).entities)
        const currentUser = deliveryObject(entities.currentUser)
        if (
          currentUser.id !== user.userId ||
          typeof currentUser.name !== 'string'
        )
          continue
        const responseName =
          currentUser.name === name
            ? 'new'
            : currentUser.name === user.name
              ? 'old'
              : 'other'
        firstResponse ??= { ...position, name: responseName }
        if (responseName === 'new') firstNewName ??= position
      }
    }
  }

  return {
    socket: request?.socket ?? null,
    requestId,
    phases,
    firstResponse,
    firstNewName,
  }
}

// FIXME(F-168, 2026-12-22): the tab never shows nav-admin after admin:grant · foreign · attempt 1 · HIL-2775
test(
  'the resident moderator uses the effective provider key on the first rename after a remote write',
  { tag: '@quarantine:F-168' },
  async ({ browser, cleanup }) => {
    const before = await inspectClusterNode(stand, stand.follower)
    await expectClusterSingleAgents(expect, stand, [moderator])
    const profileNode = await clusterPlacementNode(expect, stand, moderator)
    const authorNode = stand.masters.find((node) => node !== profileNode)!
    const openParticipant = async (node: string) => {
      const page = await newClusterMasterPage(browser, stand, node)
      cleanup.defer(() => page.context().close())
      const upgrades = await watchClusterMasterUpgrades(
        expect,
        page,
        stand,
        node,
      )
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
        let shownSource: string | undefined
        await expect
          .poll(async () => {
            shownSource = (await current.textContent())?.trim()
            return shownSource
          })
          .toMatch(new RegExp(`^(${source}|Set here)$`))
        if (shownSource === 'Set here') {
          await row.getByTestId('integrations-service-key-reset').click()
          await clickSubmit(expect, confirmReset)
          await expect(modal).toHaveCount(0)
        }
        await expectServiceKeySource(expect, admin, code, source)
      })
    }

    const prepareRename = async (name: string) => {
      const { page, upgrades } = await openParticipant(profileNode)
      const delivery = watchDeliveryFrames(page)
      cleanup.defer(delivery.stop)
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
      await clickSubmit(
        expect,
        page.getByTestId('profile-name-step-up-confirm'),
      )
      await typeInto(page.getByTestId('profile-name-input'), name)
      const save = await page.getByTestId('profile-rename-save').elementHandle()
      await save.click({ trial: true })
      expect(renameRequests(delivery)).toHaveLength(0)
      return { page, save, delivery, user, upgrades }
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
          const { page, save, delivery, user, upgrades } =
            await prepareRename(name)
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
                if (!rect)
                  throw new Error('The prepared Save button has no box.')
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
                  throw new Error(
                    'The prepared Save button missed the hit test.',
                  )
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
            let dom = 'form open'
            try {
              await expect(page.getByTestId('modal')).toBeHidden()
              dom = 'name did not update'
              await expect(page.getByTestId('profile-name')).toHaveText(name)
              dom = 'name updated'
            } finally {
              await test
                .info()
                .attach(`${operation} ${provider} rename delivery`, {
                  body: JSON.stringify({
                    ...observeRename(delivery, user, name),
                    dom,
                  }),
                  contentType: 'application/json',
                })
            }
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
          expect(renameRequests(delivery)).toHaveLength(1)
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
    expect(await clusterPlacementNode(expect, stand, moderator)).toBe(
      profileNode,
    )
    expect(moderatorLifecycle(profileNode)).toEqual(lifecycle)
    await expectClusterLeaderUnchanged(expect, stand, before)
  },
)
