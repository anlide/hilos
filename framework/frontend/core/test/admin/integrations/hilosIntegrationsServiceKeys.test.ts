import { describe, expect, it } from 'vitest'
import {
  HILOS_INTEGRATIONS_SERVICE_KEYS_COPY,
  createHilosIntegrationsServiceKeyActions,
  createHilosIntegrationsServiceKeysTable,
  integrationsServiceKeysDataSchema,
  serviceKeyRowSchema,
} from '../../../src/admin/integrations/index.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import {
  ActionLifecycle,
  type ActionHandle,
} from '../../../src/connection/actionLifecycle.js'
import {
  SIGNAL_TYPE_ACTION,
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_PAGE_RESPONSE,
} from '../../../src/protocol/constants.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'

const mailKey = {
  code: 'SMTP_PASSWORD',
  label: 'SMTP password',
  service: 'Email',
  sectionPage: null,
  sectionParams: {},
  sectionLabel: null,
  section: 'none',
  source: 'env',
  settable: false,
}
const providerKey = {
  code: 'GOOGLE_CLIENT_SECRET',
  label: 'Google client secret',
  service: 'Google sign-in',
  sectionPage: HilosPages.SECURITY_OAUTH_PROVIDER,
  sectionParams: { providerId: 'google' },
  sectionLabel: 'Google',
  section: HilosPages.SECURITY,
  source: 'here',
  settable: true,
}
const sectionData = {
  sections: [
    { value: HilosPages.SECURITY, label: 'Security' },
    { value: 'none', label: 'Outside sections' },
  ],
}

describe('Integrations Service keys wire data', () => {
  it('accepts empty route parameters and a provider route with parameters', () => {
    expect(serviceKeyRowSchema.parse(mailKey)).toEqual(mailKey)
    expect(serviceKeyRowSchema.parse(providerKey)).toEqual(providerKey)
    expect(integrationsServiceKeysDataSchema.parse(sectionData)).toEqual(
      sectionData,
    )
  })

  it('accepts pending and ready rows and rejects inconsistent environment reports', () => {
    const pending = { ...mailKey, envPresence: { state: 'pending' } }
    const envPresence = {
      state: 'ready',
      setNodes: 2,
      totalNodes: 4,
      unansweredNodes: 1,
    }
    const ready = {
      ...mailKey,
      envPresence,
      daemonMismatchPage: 'hilos_daemon_env_mismatch',
    }
    expect(serviceKeyRowSchema.parse(pending)).toEqual(pending)
    expect(serviceKeyRowSchema.parse(ready)).toEqual(ready)

    for (const report of [
      { ...pending.envPresence, totalNodes: 4 },
      { ...envPresence, setNodes: 0, totalNodes: 0, unansweredNodes: 0 },
      { ...envPresence, setNodes: -1 },
      { ...envPresence, unansweredNodes: -1 },
      { ...envPresence, setNodes: 1.5 },
      { ...envPresence, setNodes: 0, unansweredNodes: 5 },
      { ...envPresence, setNodes: 4 },
    ]) {
      expect(
        serviceKeyRowSchema.safeParse({ ...mailKey, envPresence: report })
          .success,
      ).toBe(false)
    }
    expect(
      serviceKeyRowSchema.safeParse({
        ...ready,
        daemonMismatchPage: HilosPages.DAEMON,
      }).success,
    ).toBe(false)
  })

  it.each([
    ['an extra display field', { ...mailKey, serviceLabel: 'Mail' }],
    ['a secret value', { ...providerKey, value: 'sample' }],
    ['no settable flag', { ...mailKey, settable: undefined }],
    ['a non-boolean settable flag', { ...providerKey, settable: 'true' }],
    ['an unknown source', { ...providerKey, source: 'configured' }],
    ['route parameters sent as a list', { ...mailKey, sectionParams: [] }],
  ])('rejects a row with %s', (_description, row) => {
    expect(serviceKeyRowSchema.safeParse(row).success).toBe(false)
  })
})

describe('Integrations Service keys table', () => {
  it('reads the Section options in server order and offers the three Source options', () => {
    const scopes = new ScopeManager()
    const page = scopes.openPage(HilosPages.INTEGRATIONS_SECRETS)
    const connection = new HilosConnection({ url: 'ws://test/ws' })
    const table = createHilosIntegrationsServiceKeysTable({
      scopes,
      connection,
      actions: new ActionLifecycle(connection),
    })
    const { frame } = table.controller
    const options = (key: string) => {
      const filter = frame.filters
        .get()
        .find(
          ({ filter }) => filter.kind === 'select' && filter.key === key,
        )?.filter
      return filter?.kind === 'select' ? filter.options() : undefined
    }

    try {
      expect(options('section')).toEqual([])
      page.data.set('integrationsServiceKeys', sectionData)
      expect(options('section')).toEqual(sectionData.sections)
      page.data.set('integrationsServiceKeys', {
        sections: [{ value: 'none' }],
      })
      expect(options('section')).toEqual([])
      expect(options('source')).toEqual([
        { value: 'here', label: 'Set here' },
        { value: 'env', label: 'From env' },
        { value: 'none', label: 'Not set' },
      ])
      expect(
        frame.columns.get().map(({ key, label }) => ({ key, label })),
      ).toEqual([
        { key: 'label', label: 'Key' },
        { key: 'service', label: 'Used for' },
        { key: 'source', label: 'Value' },
        { key: 'actions', label: '' },
      ])
      expect(
        frame.columns
          .get()
          .filter(({ sortable }) => sortable)
          .map(({ key }) => key),
      ).toEqual(['label'])
      expect(frame.searchPlaceholder.get()).toBe('Key or service…')
    } finally {
      table.dispose()
    }
  })

  it('replays the opening window in catalog order and drops it on navigation', () => {
    const socket = new Socket()
    const connection = new HilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: () => socket,
      projectSchemas: PAGE_SIGNAL_SCHEMAS,
    })
    const scopes = new ScopeManager()
    const pages = bindPageScope(connection, scopes)
    const page = HilosPages.INTEGRATIONS_SECRETS
    const table = createHilosIntegrationsServiceKeysTable({
      connection,
      scopes,
      actions: new ActionLifecycle(connection),
    })

    try {
      connection.connect()
      socket.emit('open')
      pages.releaseOnSession()
      pages.subscribe(page)
      socket.push(SIGNAL_TYPE_PAGE_RESPONSE, {
        page,
        payload: {
          data: { integrationsServiceKeys: sectionData },
          windows: {
            hilosIntegrationsServiceKeys: {
              filter: {},
              sort: [],
              rows: [mailKey, providerKey].map((key) => ({
                rowKey: key.code,
                slots: { key },
              })),
              totalCount: 2,
              totalExact: true,
              firstAnchor: null,
              lastAnchor: null,
              limit: 25,
            },
          },
        },
      })
      table.start()
      table.start()
      expect(table.controller.rows.get().map(({ row }) => row)).toEqual([
        mailKey,
        providerKey,
      ])
      expect(connection.tableWindowDescriptors()).toHaveProperty(
        'hilosIntegrationsServiceKeys',
      )

      pages.subscribe(HilosPages.INTEGRATIONS)
      expect(table.controller.rows.get()).toEqual([])
      expect(connection.tableWindowDescriptors()).toEqual({})
    } finally {
      table.dispose()
      pages.unsubscribe()
      connection.close()
    }
  })

  it('declares both Value dependencies and reads a coverage update with the same source', () => {
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.INTEGRATIONS_SECRETS)
    const connection = new HilosConnection({ url: 'ws://test/ws' })
    const table = createHilosIntegrationsServiceKeysTable({
      scopes,
      connection,
      actions: new ActionLifecycle(connection),
    })
    const { controller } = table
    const rowKey = mailKey.code
    const pending = { ...mailKey, envPresence: { state: 'pending' } }
    const ready = {
      ...mailKey,
      envPresence: {
        state: 'ready',
        setNodes: 2,
        totalNodes: 2,
        unansweredNodes: 0,
      },
    }

    try {
      controller.ingestSubscriptionWindow(
        [{ rowKey, slots: { key: pending } }],
        1,
        true,
        null,
        null,
        25,
        [],
        {},
        [],
      )
      expect(controller.rows.get()[0]?.row).toEqual(pending)
      expect(controller.descriptor()?.rendered).toEqual(
        expect.arrayContaining(['source', 'envPresence', 'daemonMismatchPage']),
      )

      controller.ingestDelta({
        kind: 'row_updated',
        rowKey,
        row: { rowKey, slots: { key: ready } },
      })
      expect(controller.rows.get()[0]?.row).toEqual(ready)
    } finally {
      table.dispose()
    }
  })

  it('provides the labels used to display the key status and filters', () => {
    expect(HILOS_INTEGRATIONS_SERVICE_KEYS_COPY).toEqual({
      key: 'Key',
      usedFor: 'Used for',
      value: 'Value',
      search: 'Key or service…',
      source: 'Source',
      section: 'Section',
      set: 'Set',
      notSet: 'Not set',
      sources: { here: 'Set here', env: 'From env', none: 'Not set' },
    })
  })
})

function keyActionsHarness() {
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  const actions = createHilosIntegrationsServiceKeyActions({
    connection,
    scopes: new ScopeManager(),
    actions: new ActionLifecycle(connection),
  })
  connection.connect()
  socket.emit('open')

  return {
    ...actions,
    close: () => connection.close(),
    frame: () => JSON.parse(String(socket.send.mock.lastCall?.[0])),
    acknowledge(handle: ActionHandle, data: object) {
      socket.emit('message', {
        data: JSON.stringify({
          type: SIGNAL_TYPE_ACTION_SUCCESS,
          data,
          requestId: handle.requestId,
          outcome: 'success',
        }),
      })
    },
  }
}

describe('Integrations Service key actions', () => {
  it('sends only the code and entered value and tracks their acknowledgement', async () => {
    const { sendSet, frame, acknowledge, close } = keyActionsHarness()
    const action = 'integrations_service_key_set'
    const value = ' sample value '

    try {
      const handle = sendSet(providerKey.code, value)
      expect(handle.requestId).not.toBe('')
      expect(frame()).toEqual({
        type: SIGNAL_TYPE_ACTION,
        action,
        data: { code: providerKey.code, value },
        requestId: handle.requestId,
      })

      acknowledge(handle, { action })
      await expect(handle.done).resolves.toEqual({
        message: undefined,
        reply: undefined,
      })
    } finally {
      close()
    }
  })

  it('sends just the key code for reset guidance and requires the exact reply shape', async () => {
    const { sendResetInfo, frame, acknowledge, close } = keyActionsHarness()
    const action = 'integrations_service_key_reset_info'
    const reason = 'There is no value set here to reset.'
    const forecast = { source: 'here', afterSource: 'env', warning: null }

    try {
      for (const reply of [
        forecast,
        { source: 'here', afterSource: 'none', warning: 'Sign-in will stop.' },
        { source: 'env', reason },
        { source: 'none', reason },
      ]) {
        const handle = sendResetInfo(providerKey.code)
        expect(frame()).toEqual({
          type: SIGNAL_TYPE_ACTION,
          action,
          data: { code: providerKey.code },
          requestId: handle.requestId,
        })
        acknowledge(handle, { action, reply })
        await expect(handle.done).resolves.toEqual({
          message: undefined,
          reply,
        })
      }

      for (const reply of [
        { source: 'here', afterSource: 'env' },
        { ...forecast, afterSource: 'here' },
        { ...forecast, warning: false },
        { ...forecast, label: providerKey.label },
        { source: 'none', reason: null },
        { source: 'env', reason, warning: null },
      ]) {
        const handle = sendResetInfo(providerKey.code)
        acknowledge(handle, { action, reply })
        await expect(handle.done).rejects.toMatchObject({
          outcome: 'invalid-reply',
        })
      }
    } finally {
      close()
    }
  })

  it('sends the confirmed source and warning flag and resolves the reset acknowledgement', async () => {
    const { sendReset, frame, acknowledge, close } = keyActionsHarness()
    const action = 'integrations_service_key_reset'
    const message = 'The service key was reset to its default.'

    try {
      const handle = sendReset(providerKey.code, 'none', true)
      expect(frame()).toEqual({
        type: SIGNAL_TYPE_ACTION,
        action,
        data: {
          code: providerKey.code,
          expectedAfterSource: 'none',
          warningShown: true,
        },
        requestId: handle.requestId,
      })
      acknowledge(handle, { action, message })
      await expect(handle.done).resolves.toEqual({ message, reply: undefined })
    } finally {
      close()
    }
  })
})
