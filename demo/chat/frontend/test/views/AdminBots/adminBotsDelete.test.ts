import { mount, type VueWrapper } from '@vue/test-utils'
import {
  SIGNAL_TYPE_PAGE_RESPONSE,
  USER_ENTITY_TYPE,
  bindAdminAccess,
  bindPageScope,
  createHilosRouter,
  hilosToasts,
  ingest,
  type HilosConnection,
} from '@hilos/core/base'
import { hilosRouterKey, hilosTakeoverViewOnlyKey } from '@hilos/vue/base'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'

import { connection } from '../../../src/bootstrap/connection.js'
import { scopes } from '../../../src/bootstrap/session.js'
import { pageEntityTypes } from '../../../src/pages/entityTypes.js'
import { PAGE_ADMIN_BOTS } from '../../../src/pages/keys.js'
import { router as routes } from '../../../src/pages/routes.js'
import AdminBots from '../../../src/views/AdminBots/AdminBots.vue'

interface BotSeed {
  readonly id: number
  readonly name: string
  readonly description: string | null
  readonly style: string | null
  readonly topics: string | null
  readonly personality: string | null
  readonly active: boolean
  readonly messageCount: number | null
  readonly agentStatus: 'joined' | 'offline'
}

const wire = vi.hoisted(() => {
  const listeners = new Map<string, Set<(signal: unknown) => void>>()
  return {
    connection: {
      state: 'connected',
      send: () => true,
      sendAction: vi.fn<HilosConnection['sendAction']>(() => true),
      forgetPageFrames: () => {},
      tableWindowDescriptors: () => ({}),
      registerTableWindow: () => {},
      unregisterTableWindow: () => {},
      sendTableViewport: () => {},
      sendTableRendered: () => {},
      sendTableRowFocus: () => {},
      sendTableFacets: () => {},
      on(event: string, listener: (signal: unknown) => void) {
        const members = listeners.get(event) ?? new Set()
        members.add(listener)
        listeners.set(event, members)
        return () => members.delete(listener)
      },
    },
    emit(event: string, signal: unknown) {
      for (const listener of listeners.get(event) ?? []) listener(signal)
    },
  }
})

vi.mock('../../../src/bootstrap/connection.js', async () => {
  const { ActionLifecycle } = await import('@hilos/core/base')
  return {
    connection: wire.connection,
    actions: new ActionLifecycle(wire.connection as unknown as HilosConnection),
  }
})

vi.mock('../../../src/bootstrap/session.js', async () => {
  const { ScopeManager } = await import('@hilos/core/base')
  return { scopes: new ScopeManager() }
})

const alphaBot: BotSeed = {
  id: 1,
  name: 'Alpha Bot',
  description: 'Answers general questions',
  style: 'friendly',
  topics: 'general',
  personality: 'patient',
  active: true,
  messageCount: 12,
  agentStatus: 'joined',
}

const betaBot: BotSeed = {
  id: 2,
  name: 'Beta Bot',
  description: 'Helps with triage',
  style: 'concise',
  topics: 'triage',
  personality: 'direct',
  active: false,
  messageCount: 3,
  agentStatus: 'offline',
}

const mounted: VueWrapper[] = []
const release: Array<() => void> = []

const PassthroughLoadingButton = defineComponent({
  name: 'LoadingButton',
  props: {
    disabled: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
  },
  emits: ['click'],
  setup(_props, { emit, slots }) {
    return () =>
      h(
        'button',
        {
          type: 'button',
          onClick: (event: MouseEvent) => emit('click', event),
        },
        slots.default?.(),
      )
  },
})

function resetMount(): void {
  for (const view of mounted.splice(0)) view.unmount()
  for (const stop of release.splice(0).reverse()) stop()
  scopes.dropPage()
  hilosToasts.clear()
  document.body.replaceChildren()
}

beforeEach(() => {
  wire.connection.sendAction.mockClear()
})

afterEach(() => {
  resetMount()
})

function wireRow(bot: BotSeed, rowKey: string | number = bot.id) {
  return {
    rowKey,
    slots: {
      bots: {
        id: bot.id,
        name: bot.name,
        description: bot.description,
        style: bot.style,
        topics: bot.topics,
        personality: bot.personality,
        active: bot.active,
        messageCount: bot.messageCount,
      },
      botAgentStatuses: {
        status: bot.agentStatus,
      },
    },
  }
}

async function settled(): Promise<void> {
  await nextTick()
  await nextTick()
  await nextTick()
}

async function mountPage(
  options: {
    rows?: BotSeed[]
    admin?: boolean
    adminViewMode?: boolean
    takeoverLookOnly?: boolean
    stubLoadingButton?: boolean
  } = {},
) {
  const {
    rows = [alphaBot, betaBot],
    admin = true,
    adminViewMode = true,
    takeoverLookOnly = false,
    stubLoadingButton = false,
  } = options

  ingest(
    scopes.session,
    {
      data: { adminViewMode },
      entities: { currentUser: { id: 1, admin } },
    },
    { entityTypes: { currentUser: USER_ENTITY_TYPE } },
  )
  release.push(bindAdminAccess(scopes))

  const pages = bindPageScope(connection, scopes, {
    entityTypes: pageEntityTypes,
  })
  const router = createHilosRouter(routes, pages, {
    pathname: () => routes.path(PAGE_ADMIN_BOTS)!,
    pushState: () => {},
    replaceState: () => {},
    onPopState: () => () => {},
  })
  router.start()
  release.push(() => router.stop())
  pages.releaseOnSession()

  const view = mount(AdminBots, {
    attachTo: document.body,
    global: {
      provide: {
        [hilosRouterKey as symbol]: router,
        ...(takeoverLookOnly
          ? { [hilosTakeoverViewOnlyKey as symbol]: ref(true) }
          : {}),
      },
      ...(stubLoadingButton
        ? { stubs: { LoadingButton: PassthroughLoadingButton } }
        : {}),
    },
  })
  mounted.push(view)
  await settled()

  await emitBotsPageResponse(rows)
}

async function emitBotsPageResponse(rows: BotSeed[]) {
  wire.emit('projectSignal', {
    type: SIGNAL_TYPE_PAGE_RESPONSE,
    data: {
      page: PAGE_ADMIN_BOTS,
      payload: {
        windows: {
          bots: {
            rows: rows.map((row) => wireRow(row)),
            totalCount: rows.length,
            totalExact: true,
            hasRowsBefore: false,
            hasRowsAfter: false,
            firstAnchor: rows[0]
              ? { name: rows[0].name, id: rows[0].id }
              : null,
            lastAnchor: rows[rows.length - 1]
              ? {
                  name: rows[rows.length - 1].name,
                  id: rows[rows.length - 1].id,
                }
              : null,
            limit: 25,
            sort: [{ field: 'name', direction: 'asc' }],
            filter: {},
          },
        },
      },
    },
  })
  await settled()
}

async function emitBotUpdated(bot: BotSeed, rowKey: string = String(bot.id)) {
  wire.emit('tableViewportDelta', {
    data: {
      page: PAGE_ADMIN_BOTS,
      tableKey: 'bots',
      kind: 'row_updated',
      rowKey,
      row: wireRow(bot, rowKey),
    },
  })
  await settled()
}

async function emitBotRemoved(id: number) {
  wire.emit('tableViewportDelta', {
    data: {
      page: PAGE_ADMIN_BOTS,
      tableKey: 'bots',
      kind: 'row_removed',
      rowKey: String(id),
      reason: 'deleted',
    },
  })
  await settled()
}

async function openDelete(id: number) {
  const btn = document.querySelector<HTMLButtonElement>(
    `[data-id="admin-bots-delete-${id}"]`,
  )
  btn?.click()
  await settled()
}

function modal(): HTMLElement | null {
  return document.querySelector('[role="dialog"]')
}

function confirmButton(): HTMLButtonElement | null {
  return document.querySelector<HTMLButtonElement>(
    '[data-id="admin-bots-delete-confirm"]',
  )
}

function cancelButton(): HTMLButtonElement | null {
  return document.querySelector<HTMLButtonElement>(
    '[data-id="admin-bots-delete-cancel"]',
  )
}

function noticeEl(): HTMLElement | null {
  return document.querySelector('[data-id="admin-bots-delete-notice"]')
}

describe('AdminBots delete confirmation', () => {
  it('opens with the bot snapshot, reserves notice space, sends bot_delete, and closes on success', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    expect(modal()).not.toBeNull()
    expect(modal()?.textContent).toContain('Delete · Alpha Bot')
    expect(
      document.querySelector('[data-id="admin-bots-delete-notice-slot"]'),
    ).not.toBeNull()
    expect(
      document.querySelector('[data-id="admin-bots-delete-notice-idle"]'),
    ).not.toBeNull()
    expect(noticeEl()).toBeNull()

    const confirm = confirmButton()
    expect(confirm?.disabled).toBe(false)
    expect(confirm?.textContent?.trim()).toBe('Delete')

    confirm?.click()
    await settled()

    expect(wire.connection.sendAction).toHaveBeenCalledWith(
      'bot_delete',
      { id: alphaBot.id },
      expect.any(String),
    )

    const [action, , requestId] = wire.connection.sendAction.mock.calls[0]!
    wire.emit('actionSuccess', { action, requestId })
    await settled()

    expect(modal()).toBeNull()
  })

  it('disables Delete with deleted notice when the bot is deleted in another tab', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    await emitBotRemoved(alphaBot.id)

    expect(modal()).not.toBeNull()
    expect(noticeEl()?.textContent).toContain('This bot no longer exists.')
    const confirm = confirmButton()
    expect(confirm?.disabled).toBe(true)
    expect(confirm?.getAttribute('aria-disabled')).toBe('true')
    expect(confirm?.textContent?.trim()).toBe('Delete')
    expect(cancelButton()?.disabled).toBe(false)

    confirm?.click()
    await settled()
    expect(wire.connection.sendAction).not.toHaveBeenCalled()
  })

  it('treats focus replacement by another row or another bot id under the key as deleted', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    // Opening another dialog on the same table moves focus to Beta Bot; the
    // key check in hilosTableRowEditSource sees Alpha Bot's focus is gone.
    const editBeta = document.querySelector<HTMLButtonElement>(
      `[data-id="admin-bots-edit-${betaBot.id}"]`,
    )
    editBeta?.click()
    await settled()

    expect(noticeEl()?.textContent).toContain('This bot no longer exists.')
    expect(confirmButton()?.disabled).toBe(true)
    expect(confirmButton()?.textContent?.trim()).toBe('Delete')

    confirmButton()?.click()
    await settled()
    expect(wire.connection.sendAction).not.toHaveBeenCalled()

    // Close both dialogs and verify a different id under the same row key is
    // rejected as deleted: hilosTableRowEditSource's keyOf check returns
    // undefined when the row's id no longer matches the opened key.
    cancelButton()?.click()
    await settled()
    document
      .querySelector<HTMLButtonElement>('[data-id="admin-bots-cancel"]')
      ?.click()
    await settled()

    await openDelete(alphaBot.id)
    await emitBotUpdated({ ...alphaBot, id: 99 }, String(alphaBot.id))

    expect(noticeEl()?.textContent).toContain('This bot no longer exists.')
    expect(confirmButton()?.disabled).toBe(true)
    confirmButton()?.click()
    await settled()
    expect(wire.connection.sendAction).not.toHaveBeenCalled()
  })

  it('keeps the opening snapshot on rename and locks Delete with the conflict notice', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    await emitBotUpdated({ ...alphaBot, name: 'Alpha Renamed' })

    expect(modal()?.textContent).toContain('Delete · Alpha Bot')
    expect(modal()?.textContent).not.toContain('Alpha Renamed')
    expect(noticeEl()?.textContent).toContain(
      'This bot changed. Close this window and confirm again.',
    )
    const confirm = confirmButton()
    expect(confirm?.disabled).toBe(true)
    expect(confirm?.textContent?.trim()).toBe('Delete')
    expect(cancelButton()?.disabled).toBe(false)

    confirm?.click()
    await settled()
    expect(wire.connection.sendAction).not.toHaveBeenCalled()
  })

  it('does not disable Delete when non-named fields change', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    await emitBotUpdated({
      ...alphaBot,
      description: 'Updated description',
      style: 'formal',
      topics: 'support',
      personality: 'calm',
      active: false,
      messageCount: 99,
      agentStatus: 'offline',
    })

    expect(noticeEl()).toBeNull()
    expect(confirmButton()?.disabled).toBe(false)
  })

  it('keeps a locked button sticky when the original name or row returns, and lets deleted outrank conflict', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    // Rename locks with conflict; restoring the original name does not revive it.
    await emitBotUpdated({ ...alphaBot, name: 'Alpha Renamed' })
    expect(noticeEl()?.textContent).toContain(
      'This bot changed. Close this window and confirm again.',
    )
    expect(confirmButton()?.disabled).toBe(true)

    await emitBotUpdated(alphaBot)
    expect(confirmButton()?.disabled).toBe(true)
    expect(noticeEl()?.textContent).toContain(
      'This bot changed. Close this window and confirm again.',
    )

    // Deletion outranks conflict and stays sticky even if the row comes back.
    await emitBotRemoved(alphaBot.id)
    expect(confirmButton()?.disabled).toBe(true)
    expect(noticeEl()?.textContent).toContain('This bot no longer exists.')

    await emitBotUpdated({ ...alphaBot, name: 'Alpha Again' })
    expect(confirmButton()?.disabled).toBe(true)
    expect(noticeEl()?.textContent).toContain('This bot no longer exists.')
  })

  it('holds the snapshot through own row_removed echo in flight and closes only on actionSuccess', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    confirmButton()?.click()
    await settled()

    expect(wire.connection.sendAction).toHaveBeenCalledTimes(1)
    const [action, , requestId] = wire.connection.sendAction.mock.calls[0]!
    expect(confirmButton()?.disabled).toBe(false)
    expect(confirmButton()?.getAttribute('aria-busy')).toBe('true')
    expect(cancelButton()?.disabled).toBe(true)

    // Own deletion echo lands before actionSuccess.
    await emitBotRemoved(alphaBot.id)

    expect(modal()).not.toBeNull()
    expect(modal()?.textContent).toContain('Delete · Alpha Bot')
    expect(noticeEl()).toBeNull()
    expect(confirmButton()?.disabled).toBe(false)
    expect(confirmButton()?.getAttribute('aria-busy')).toBe('true')

    // Closing while saving is ignored.
    document
      .querySelector<HTMLButtonElement>('[data-id="modal-close"]')
      ?.click()
    await settled()
    expect(modal()).not.toBeNull()

    wire.emit('actionSuccess', { action, requestId })
    await settled()
    expect(modal()).toBeNull()
  })

  it('surfaces a server refusal, allows retry, and watches the target again after refusal', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    confirmButton()?.click()
    await settled()
    const [action1, , requestId1] = wire.connection.sendAction.mock.calls[0]!

    wire.emit('actionError', {
      action: action1,
      requestId: requestId1,
      reason: 'Bot is busy with an active task.',
    })
    await settled()

    expect(modal()).not.toBeNull()
    expect(modal()?.textContent).toContain('Bot is busy with an active task.')
    expect(cancelButton()?.disabled).toBe(false)
    expect(confirmButton()?.disabled).toBe(false)

    // Retry and have the bot deleted elsewhere while the second attempt is in flight,
    // then refuse: after refusal the modal watches the target again and shows deleted.
    confirmButton()?.click()
    await settled()
    const [action2, , requestId2] = wire.connection.sendAction.mock.calls[1]!

    await emitBotRemoved(alphaBot.id)
    expect(noticeEl()).toBeNull()

    wire.emit('actionError', {
      action: action2,
      requestId: requestId2,
      reason: 'Bot not found.',
    })
    await settled()

    expect(modal()).not.toBeNull()
    expect(modal()?.textContent).toContain('Bot not found.')
    expect(noticeEl()?.textContent).toContain('This bot no longer exists.')
    expect(confirmButton()?.disabled).toBe(true)
  })

  it('clears previous notice on reopen and isolates late refusals of an earlier opening', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    await emitBotUpdated({ ...alphaBot, name: 'Alpha Fresh' })
    expect(noticeEl()?.textContent).toContain(
      'This bot changed. Close this window and confirm again.',
    )

    cancelButton()?.click()
    await settled()
    expect(modal()).toBeNull()

    await openDelete(alphaBot.id)
    expect(modal()?.textContent).toContain('Delete · Alpha Fresh')
    expect(noticeEl()).toBeNull()
    expect(confirmButton()?.disabled).toBe(false)

    // Start a delete in opening 1, close via page change, then open opening 2
    // before opening 1's refusal arrives.
    confirmButton()?.click()
    await settled()
    const [action, , requestId] = wire.connection.sendAction.mock.calls[0]!

    scopes.openPage('other')
    await settled()
    expect(modal()).toBeNull()

    // Return to the bots page and open a new confirmation before opening 1's
    // late refusal arrives.
    scopes.openPage(PAGE_ADMIN_BOTS)
    await emitBotsPageResponse([alphaBot, betaBot])

    await openDelete(betaBot.id)
    expect(modal()?.textContent).toContain('Delete · Beta Bot')
    hilosToasts.clear()

    wire.emit('actionError', {
      action,
      requestId,
      reason: 'Stale refusal from previous opening.',
    })
    await settled()

    expect(modal()?.textContent).not.toContain(
      'Stale refusal from previous opening.',
    )
    expect(
      hilosToasts.toasts
        .get()
        .some(
          (toast) => toast.message === 'Stale refusal from previous opening.',
        ),
    ).toBe(true)
  })

  it('ignores a late actionSuccess from an earlier opening after a second opening is shown', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    confirmButton()?.click()
    await settled()
    const [action, , requestId] = wire.connection.sendAction.mock.calls[0]!

    scopes.openPage('other')
    await settled()
    expect(modal()).toBeNull()

    scopes.openPage(PAGE_ADMIN_BOTS)
    await emitBotsPageResponse([alphaBot, betaBot])

    await openDelete(betaBot.id)
    expect(modal()?.textContent).toContain('Delete · Beta Bot')

    wire.emit('actionSuccess', { action, requestId })
    await settled()

    expect(modal()).not.toBeNull()
    expect(modal()?.textContent).toContain('Delete · Beta Bot')
    expect(confirmButton()?.disabled).toBe(false)
    expect(confirmButton()?.getAttribute('aria-busy')).toBeNull()
  })

  it('blocks deletion in look-only admin view mode and under a look-only takeover', async () => {
    await mountPage({ admin: false, adminViewMode: true })
    await openDelete(alphaBot.id)

    expect(confirmButton()?.disabled).toBe(true)
    expect(confirmButton()?.getAttribute('aria-disabled')).toBe('true')
    confirmButton()?.click()
    await settled()
    expect(wire.connection.sendAction).not.toHaveBeenCalled()

    // Unmount and verify look-only takeover lock as well.
    resetMount()

    await mountPage({
      admin: true,
      adminViewMode: false,
      takeoverLookOnly: true,
    })
    await openDelete(alphaBot.id)

    expect(confirmButton()?.disabled).toBe(true)
    confirmButton()?.click()
    await settled()
    expect(wire.connection.sendAction).not.toHaveBeenCalled()
  })

  it('guards the delete submit handler inside HilosAdminPage in admin view mode and takeover look-only', async () => {
    // Prove the passthrough stub reaches submitDelete when unlocked.
    await mountPage({
      admin: true,
      adminViewMode: false,
      stubLoadingButton: true,
    })
    await openDelete(alphaBot.id)
    expect(confirmButton()?.disabled).toBe(false)
    confirmButton()?.click()
    await settled()
    expect(wire.connection.sendAction).toHaveBeenCalledWith(
      'bot_delete',
      { id: alphaBot.id },
      expect.any(String),
    )

    // Admin view mode (hilosAdminAccess === 'view' provided by HilosAdminPage):
    // even without LoadingButton disabling the click, the guard blocks bot_delete.
    resetMount()
    wire.connection.sendAction.mockClear()

    await mountPage({
      admin: false,
      adminViewMode: true,
      stubLoadingButton: true,
    })
    await openDelete(alphaBot.id)
    expect(confirmButton()?.disabled).toBe(false)
    confirmButton()?.click()
    await settled()
    expect(wire.connection.sendAction).not.toHaveBeenCalled()

    // Takeover look-only (hilosTakeoverViewOnlyKey): same guard blocks bot_delete.
    resetMount()
    wire.connection.sendAction.mockClear()

    await mountPage({
      admin: true,
      adminViewMode: false,
      takeoverLookOnly: true,
      stubLoadingButton: true,
    })
    await openDelete(alphaBot.id)
    expect(confirmButton()?.disabled).toBe(false)
    confirmButton()?.click()
    await settled()
    expect(wire.connection.sendAction).not.toHaveBeenCalled()
  })

  it('closes the delete modal on page change even while deletion is in flight', async () => {
    await mountPage()
    await openDelete(alphaBot.id)

    confirmButton()?.click()
    await settled()
    const [action, , requestId] = wire.connection.sendAction.mock.calls[0]!
    expect(modal()).not.toBeNull()

    scopes.openPage('other')
    await settled()
    expect(modal()).toBeNull()

    wire.emit('actionError', {
      action,
      requestId,
      reason: 'Too late.',
    })
    await settled()
    expect(modal()).toBeNull()
  })
})
