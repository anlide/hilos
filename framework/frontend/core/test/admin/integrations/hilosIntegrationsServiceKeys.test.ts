import { describe, expect, it } from 'vitest'
import {
  createHilosIntegrationsServiceKeyActions,
  createHilosIntegrationsServiceKeysTable,
  HILOS_MODEL_SERVICE_KEY_SETTINGS_SEARCH,
  hilosServiceKeySectionSearch,
  INTEGRATIONS_SERVICE_KEYS_DATA,
  integrationsServiceKeysDataSchema,
  serviceKeyRowSchema,
  type HilosServiceKeyRow,
} from '../../../src/admin/integrations/index.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import {
  ActionError,
  ActionLifecycle,
  type ActionHandle,
} from '../../../src/connection/actionLifecycle.js'
import {
  SIGNAL_TYPE_ACTION,
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_PAGE_RESPONSE,
} from '../../../src/protocol/constants.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'
import {
  readWireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../../wireContract/wireContract.js'
import { proveSettingsAction } from '../settings/settingsActionWireContract.js'

import {
  coverageKey,
  outsideKey,
  providerKey,
  serviceKeySections as sectionData,
} from '../../../../test-support/integrationsServiceKeysFixtures.js'

const mailKey = {
  ...outsideKey,
  code: 'SMTP_PASSWORD',
  label: 'SMTP password',
  service: 'Email',
  source: 'env',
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
      daemonMismatchPage: coverageKey.daemonMismatchPage,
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

describe('hilosServiceKeySectionSearch', () => {
  const settingsRow = (
    code: string,
    sectionPage: string | null = HilosPages.SETTINGS,
  ): HilosServiceKeyRow => ({
    ...outsideKey,
    code,
    sectionPage,
    sectionLabel: sectionPage === HilosPages.SETTINGS ? 'Settings' : null,
  })

  it.each(['LLM_EXTERNAL_API_KEY', 'LLM_OPENAI_API_KEY', 'LLM_CLAUDE_API_KEY'])(
    'returns moderation search for model key %s targeting Settings',
    (code) => {
      expect(HILOS_MODEL_SERVICE_KEY_SETTINGS_SEARCH).toBe('moderation.')
      expect(hilosServiceKeySectionSearch(settingsRow(code))).toBe(
        'moderation.',
      )
    },
  )

  it.each(['LLM_EXTERNAL_API_KEY', 'LLM_OPENAI_API_KEY', 'LLM_CLAUDE_API_KEY'])(
    'returns undefined when model key %s does not target Settings',
    (code) => {
      expect(
        hilosServiceKeySectionSearch(settingsRow(code, null)),
      ).toBeUndefined()
      expect(
        hilosServiceKeySectionSearch(settingsRow(code, HilosPages.MODERATION)),
      ).toBeUndefined()
    },
  )

  it('returns undefined for other keys, including project keys targeting Settings', () => {
    expect(
      hilosServiceKeySectionSearch(settingsRow('PROJECT_SETTINGS_API_KEY')),
    ).toBeUndefined()
    expect(
      hilosServiceKeySectionSearch(mailKey as HilosServiceKeyRow),
    ).toBeUndefined()
    expect(
      hilosServiceKeySectionSearch(providerKey as HilosServiceKeyRow),
    ).toBeUndefined()
    expect(
      hilosServiceKeySectionSearch(outsideKey as HilosServiceKeyRow),
    ).toBeUndefined()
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
              hasRowsBefore: false,
              hasRowsAfter: false,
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

  it('reads the page answer of its wire contract sample', async () => {
    await readWireContract('page/hilos_integrations_secrets.json').prove({
      admin: (contractCase) => {
        const socket = new Socket()
        const connection = new HilosConnection({
          url: 'ws://test/ws',
          webSocketFactory: () => socket,
          projectSchemas: PAGE_SIGNAL_SCHEMAS,
        })
        const scopes = new ScopeManager()
        const pages = bindPageScope(connection, scopes)
        const answer = contractCase.frame.data as WireJsonObject
        const data = (answer.payload as WireJsonObject).data as WireJsonObject

        try {
          connection.connect()
          socket.emit('open')
          pages.releaseOnSession()
          pages.subscribe(HilosPages.INTEGRATIONS_SECRETS)
          socket.emit('message', { data: contractCase.text })

          expect(
            integrationsServiceKeysDataSchema.parse(
              scopes.pageDataSignal(INTEGRATIONS_SERVICE_KEYS_DATA).get(),
            ),
          ).toEqual(data[INTEGRATIONS_SERVICE_KEYS_DATA])
          expect(pageIdentity(scopes).get()).toEqual({
            label: data.pageLabel,
            lead: data.pageLead,
            breadcrumb: data.pageBreadcrumb,
            children: data.pageChildren,
            // The wire carries no icon: the reader leaves the owner without one.
            pageHeadOwner: {
              ...(data.pageHeadOwner as WireJsonObject),
              icon: null,
            },
            pageTabs: data.pageTabs,
          })
        } finally {
          pages.unsubscribe()
          connection.close()
        }
      },
    })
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
    socket,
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

  it('proves the set action requests and correlated replies', async () => {
    await proveSettingsAction(
      readWireContract('action/integrations_service_key_set.json'),
      'integrations_service_key_set',
      {
        refused: {
          send: (context) =>
            createHilosIntegrationsServiceKeyActions(context).sendSet(
              'oauth:github',
              '',
            ),
          outcome: {
            refusal:
              'An empty value does not set the key. To return to the environment value, click ↺.',
          },
        },
        reply: {
          send: (context) =>
            createHilosIntegrationsServiceKeyActions(context).sendSet(
              'oauth:github',
              ' fictional-override ',
            ),
          outcome: { message: undefined },
        },
      },
    )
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

  it('sends the reset preview and settles its answers by their wire contract sample', async () => {
    const answer = async (contractCase: WireContractCase) => {
      const { sendResetInfo, socket, close } = keyActionsHarness()
      try {
        const handle = sendResetInfo('oauth:github')
        socket.emit('message', { data: contractCase.text })

        return await handle.done.then(
          (result) => ({ result }),
          (error: unknown) => ({ error }),
        )
      } finally {
        close()
      }
    }
    const reply = async (contractCase: WireContractCase) => {
      const data = contractCase.frame.data as WireJsonObject
      expect(await answer(contractCase)).toEqual({
        result: { message: undefined, reply: data.reply },
      })
    }

    await readWireContract(
      'action/integrations_service_key_reset_info.json',
    ).prove({
      request: async (contractCase) => {
        const { sendResetInfo, socket, close } = keyActionsHarness()
        const { done } = sendResetInfo('oauth:github')
        try {
          contractCase.expectSent(String(socket.send.mock.lastCall?.[0]))
        } finally {
          close()
        }
        // Closing the connection settles the request no answer followed.
        await expect(done).rejects.toBeInstanceOf(ActionError)
      },
      'reply-override': reply,
      'reply-default': reply,
      refused: async (contractCase) => {
        const data = contractCase.frame.data as WireJsonObject
        const { error } = (await answer(contractCase)) as { error: unknown }
        expect(error).toBeInstanceOf(ActionError)
        const { action, outcome, message, errorType, errorDetail, errorCode } =
          error as ActionError
        expect({
          action,
          outcome,
          message,
          errorType,
          errorDetail,
          errorCode,
        }).toEqual({
          action: data.action,
          outcome: contractCase.frame.outcome,
          message: data.reason,
          errorType: data.errorType,
          errorDetail: data.errorDetail,
          errorCode: data.errorCode,
        })
      },
    })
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

  it('proves the reset action requests and correlated replies', async () => {
    await proveSettingsAction(
      readWireContract('action/integrations_service_key_reset.json'),
      'integrations_service_key_reset',
      {
        refused: {
          send: (context) =>
            createHilosIntegrationsServiceKeyActions(context).sendReset(
              'oauth:github',
              'env',
              false,
            ),
          outcome: {
            refusal: 'This key has changed. Check the reset details again.',
          },
        },
        reply: {
          send: (context) =>
            createHilosIntegrationsServiceKeyActions(context).sendReset(
              'oauth:github',
              'none',
              false,
            ),
          outcome: { message: 'The service key was reset to its default.' },
        },
      },
    )
  })
})
