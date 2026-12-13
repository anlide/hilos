import { describe, expect, it } from 'vitest'

import {
  createHilosOAuthProviderFields,
  createHilosOAuthProviderSummary,
  createHilosOAuthProvidersTable,
  createHilosOAuthRedirect,
  createHilosSecurityOauthActions,
  hilosOAuthProviderName,
  hilosOAuthProviderKey,
  resolveHilosOAuthFieldRow,
  resolveHilosOAuthProviderRow,
  resolveHilosOAuthRedirectRow,
  type HilosSecurityOauthContext,
} from '../../../src/admin/security/hilosSecurityOauth.js'
import { createHilosOAuthProviderHead } from '../../../src/admin/security/index.js'
import {
  ActionError,
  ActionLifecycle,
  type ActionHandle,
  type ActionResult,
} from '../../../src/connection/actionLifecycle.js'
import {
  HilosConnection,
  type TableViewportDescriptor,
} from '../../../src/connection/HilosConnection.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { createSignal } from '../../../src/state/signal.js'
import { type TableRow } from '../../../src/state/TableRowsStore.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'
import { readWireContract } from '../../wireContract/wireContract.js'

it.each([
  ['oauth:oauth:github', 'oauth:github'],
  ['Acme.oauth:sso', 'Acme.oauth:sso'],
  ['github', 'github'],
  ['oauth: Acme /?% ', ' Acme /?% '],
  ['', ''],
])('preserves the provider name in %j as %j', (providerKey, providerName) => {
  expect(hilosOAuthProviderName(providerKey)).toBe(providerName)
})

it.each([
  ['oauth:github', 'oauth:oauth:github'],
  [' Acme /?% ', 'oauth: Acme /?% '],
  ['', 'oauth:'],
])('prefixes the provider name %j as %j', (providerName, providerKey) => {
  expect(hilosOAuthProviderKey(providerName)).toBe(providerKey)
})

it.each([createHilosOAuthProviderSummary, createHilosOAuthProviderFields])(
  'initializes an early provider change and keeps clearing and Reset after metadata for %s',
  (create) => {
    const sent: TableViewportDescriptor[] = []
    const provider = createSignal(hilosOAuthProviderKey('github'))
    const table = create(
      {
        connection: {
          on: () => () => {},
          registerTableWindow: () => {},
          unregisterTableWindow: () => {},
          sendTableRendered: () => true,
          sendTableViewport: (
            _page: string,
            _table: string,
            descriptor: TableViewportDescriptor,
          ) => sent.push(descriptor),
        } as unknown as HilosConnection,
        scopes: new ScopeManager(),
      } as HilosSecurityOauthContext,
      provider,
    )
    try {
      table.start()
      table.controller.initializeFilter({
        provider: 'oauth:github',
        retained: false,
      })
      table.controller.ingestRefusal('internal_error')
      provider.set(hilosOAuthProviderKey('google'))
      expect(table.controller.filter.get()).toEqual({
        provider: 'oauth:google',
        retained: false,
      })
      provider.set('')
      expect(table.controller.filter.get()).toEqual({ retained: false })
      expect(sent).toEqual([])
      provider.set(hilosOAuthProviderKey('google'))
      table.controller.ingestSubscriptionWindow(
        [],
        0,
        true,
        null,
        null,
        25,
        undefined,
        { provider: 'oauth:google', retained: false },
        [],
      )
      expect(sent).toEqual([])
      provider.set(hilosOAuthProviderKey('Acme.sso'))
      expect(sent.at(-1)?.filter).toEqual({
        provider: 'oauth:Acme.sso',
        retained: false,
      })
      provider.set('')
      expect(sent.at(-1)?.filter).toEqual({ retained: false })
      table.controller.resetFilters()
      expect(sent.at(-1)?.filter).toEqual({ provider: 'oauth:github' })
    } finally {
      table.dispose()
      table.controller.dispose()
    }
  },
)

/** Build a row whose inline slot of the given name carries the given fields. */
function slotRow(
  rowKey: string,
  slotName: string,
  slot: Record<string, unknown> | undefined,
): TableRow {
  return { rowKey, slots: slot === undefined ? {} : { [slotName]: slot } }
}

describe('resolveHilosOAuthProviderRow', () => {
  it('maps every slot field onto the view-model', () => {
    const row = resolveHilosOAuthProviderRow(
      slotRow('oauth:github', 'provider', {
        providerKey: 'oauth:github',
        label: 'GitHub',
        builtIn: true,
        configured: false,
        missingFields: 1,
        secretSet: false,
        clientIdSource: 'env',
        authorizeUrl: 'https://github.com/login/oauth/authorize',
        tokenUrl: 'https://github.com/login/oauth/access_token',
        userInfoUrl: 'https://api.github.com/user',
        subjectKey: 'id',
        emailKey: 'email',
        nameKey: 'login',
      }),
    )

    expect(row).toEqual({
      providerKey: 'oauth:github',
      label: 'GitHub',
      builtIn: true,
      configured: false,
      missingFields: 1,
      secretSet: false,
      clientIdSource: 'env',
      authorizeUrl: 'https://github.com/login/oauth/authorize',
      tokenUrl: 'https://github.com/login/oauth/access_token',
      userInfoUrl: 'https://api.github.com/user',
      subjectKey: 'id',
      emailKey: 'email',
      nameKey: 'login',
    })
  })

  it('falls back to the row key and the default source when the slot is absent', () => {
    const row = resolveHilosOAuthProviderRow(
      slotRow('oauth:google', 'provider', undefined),
    )

    expect(row.providerKey).toBe('oauth:google')
    expect(row.label).toBe('oauth:google')
    expect(row.clientIdSource).toBe('default')
    expect(row.configured).toBe(false)
  })
})

describe('resolveHilosOAuthFieldRow', () => {
  it('keeps an ordinary field value and its source', () => {
    const row = resolveHilosOAuthFieldRow(
      slotRow('oauth:github/client_id', 'field', {
        providerKey: 'oauth:github',
        field: 'client_id',
        label: 'Client ID',
        type: 'string',
        secret: false,
        value: 'abc123',
        source: 'db',
        setState: true,
        defaultValue: '',
        defaultSource: 'default',
        defaultSetState: false,
      }),
    )

    expect(row.key).toBe('oauth:github/client_id')
    expect(row.value).toBe('abc123')
    expect(row.source).toBe('db')
    expect(row.setState).toBe(true)
  })

  it('never reads a value out of the secret row, whatever the slot holds', () => {
    const row = resolveHilosOAuthFieldRow(
      slotRow('oauth:github/client_secret', 'field', {
        providerKey: 'oauth:github',
        field: 'client_secret',
        label: 'Client secret',
        type: 'string',
        secret: true,
        value: 'leaked-secret',
        source: 'db',
        setState: true,
        defaultValue: 'leaked-fallback-secret',
        defaultSource: 'default',
        defaultSetState: false,
      }),
    )

    expect(row.secret).toBe(true)
    expect(row.value).toBeNull()
    expect(row.defaultValue).toBeNull()
    expect(row.setState).toBe(true)
  })

  it.each([
    [
      'A sentence the server wrote about the env.',
      'A sentence the server wrote about the env.',
    ],
    [null, null],
    [{ _hidden: true }, HIDDEN_VALUE],
  ])(
    'reads the reset reason %j as %j, on the secret row too',
    (resetDisabledReason, expected) => {
      for (const secret of [false, true]) {
        const row = resolveHilosOAuthFieldRow(
          slotRow('oauth:github/client_secret', 'field', {
            secret,
            source: 'env',
            resetDisabledReason,
          }),
        )

        expect(row.resetDisabledReason).toBe(expected)
      }
    },
  )

  it.each(['env-client', '', null, { _hidden: true }])(
    'preserves a non-secret fallback %j',
    (defaultValue) => {
      const row = resolveHilosOAuthFieldRow(
        slotRow('oauth:github/client_id', 'field', {
          secret: false,
          defaultValue,
          defaultSource: 'env',
          defaultSetState: true,
        }),
      )
      expect(row.defaultValue).toBe(
        typeof defaultValue === 'object' && defaultValue !== null
          ? HIDDEN_VALUE
          : defaultValue,
      )
      expect(row.defaultSource).toBe('env')
      expect(row.defaultSetState).toBe(true)
    },
  )

  it.each(['db', 'settings', undefined])(
    'rejects %j as a fallback source',
    (defaultSource) => {
      const field = resolveHilosOAuthFieldRow(
        slotRow('k', 'field', { defaultSource, defaultSetState: false }),
      )
      const redirect = resolveHilosOAuthRedirectRow(
        slotRow('k', 'redirect', { defaultSource, defaultSetState: false }),
      )
      expect(field.defaultSource).toBe('default')
      expect(redirect.defaultSource).toBe('default')
      expect(field.defaultSetState).toBe(false)
      expect(redirect.defaultSetState).toBe(false)
    },
  )

  it('narrows an unknown source to the default one', () => {
    const row = resolveHilosOAuthFieldRow(
      slotRow('oauth:github/scope', 'field', {
        field: 'scope',
        source: 'settings',
      }),
    )

    expect(row.source).toBe('default')
    expect(row.label).toBe('scope')
  })
})

describe('resolveHilosOAuthRedirectRow', () => {
  it('maps the one return-address row', () => {
    const row = resolveHilosOAuthRedirectRow(
      slotRow('oauth_redirect_uri', 'redirect', {
        value: 'https://app.example/auth/callback',
        source: 'env',
        setState: true,
        defaultValue: '',
        defaultSource: 'default',
        defaultSetState: false,
      }),
    )

    expect(row).toEqual({
      key: 'oauth_redirect_uri',
      value: 'https://app.example/auth/callback',
      source: 'env',
      setState: true,
      defaultValue: '',
      defaultSource: 'default',
      defaultSetState: false,
    })
  })

  it('preserves a hidden mark on the return-address value', () => {
    const row = resolveHilosOAuthRedirectRow(
      slotRow('oauth_redirect_uri', 'redirect', {
        value: { _hidden: true },
        source: 'env',
        setState: true,
        defaultValue: { _hidden: true },
        defaultSource: 'default',
        defaultSetState: false,
      }),
    )

    expect(row.value).toBe(HIDDEN_VALUE)
    expect(row.defaultValue).toBe(HIDDEN_VALUE)
  })
})

describe('row focus on the tables a dialog edits over', () => {
  type Focus = { page: string; tableKey: string; rowKey: string }

  /** A context whose connection records every row-focus frame it is asked to send. */
  function focusContext(focus: Focus[]): HilosSecurityOauthContext {
    const connection = {
      sendTableViewport: () => true,
      sendTableRendered: () => true,
      sendTableRowFocus: (page: string, tableKey: string, rowKey: string) =>
        focus.push({ page, tableKey, rowKey }) > 0,
    } as unknown as HilosConnection

    return {
      connection,
      scopes: new ScopeManager(),
      actions: {} as unknown as ActionLifecycle,
    }
  }

  it('hands the return-address row into focus to the dialog over it, and lets it go with an empty key', () => {
    const focus: Focus[] = []
    const redirect = createHilosOAuthRedirect(focusContext(focus))
    expect(redirect.controller.frame.declaration?.columns).toEqual([])
    redirect.controller.ingestSubscriptionWindow(
      [
        slotRow('oauth_redirect_uri', 'redirect', {
          value: 'https://app.example/auth/callback',
          source: 'db',
          setState: true,
          defaultValue: '',
          defaultSource: 'default',
          defaultSetState: false,
        }),
      ],
      1,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    expect(redirect.controller.focusRow('oauth_redirect_uri')?.value).toBe(
      'https://app.example/auth/callback',
    )
    expect(redirect.controller.focusedRow.get()).toMatchObject({
      defaultValue: '',
      defaultSource: 'default',
      defaultSetState: false,
    })
    redirect.controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'oauth_redirect_uri',
      row: slotRow('oauth_redirect_uri', 'redirect', {
        value: 'updated',
        source: 'db',
        setState: true,
        defaultValue: 'env-fallback',
        defaultSource: 'env',
        defaultSetState: true,
      }),
    })
    expect(redirect.controller.focusedRow.get()).toMatchObject({
      defaultValue: 'env-fallback',
      defaultSource: 'env',
      defaultSetState: true,
    })
    expect(redirect.controller.rows.get()[0]?.row).toMatchObject({
      defaultValue: 'env-fallback',
      defaultSource: 'env',
      defaultSetState: true,
    })
    redirect.controller.releaseFocus()

    expect(focus).toEqual([
      {
        page: 'hilos_security_oauth',
        tableKey: 'hilosSecurityOauthRedirect',
        rowKey: 'oauth_redirect_uri',
      },
      {
        page: 'hilos_security_oauth',
        tableKey: 'hilosSecurityOauthRedirect',
        rowKey: '',
      },
    ])
  })

  it('hands a provider field row into focus to the dialog over it, and lets it go with an empty key', () => {
    const focus: Focus[] = []
    const fields = createHilosOAuthProviderFields(
      focusContext(focus),
      createSignal('oauth:github'),
    )
    expect(
      fields.controller.frame.columns
        .get()
        .find((column) => column.key === 'actions')?.reads,
    ).toEqual([
      'providerKey',
      'field',
      'label',
      'secret',
      'value',
      'source',
      'resetDisabledReason',
      'defaultValue',
      'defaultSource',
      'defaultSetState',
    ])
    // The table opens with the provider preset, so its rows come in the answer to the
    // viewport it asks for, not in the page's own window.
    fields.controller.ingestWindow(
      [
        slotRow('oauth:github/client_id', 'field', {
          providerKey: 'oauth:github',
          field: 'client_id',
          label: 'Client ID',
          type: 'string',
          secret: false,
          value: 'abc123',
          source: 'db',
          setState: true,
          defaultValue: '',
          defaultSource: 'default',
          defaultSetState: false,
        }),
      ],
      1,
      true,
      null,
      null,
      10,
    )

    expect(fields.controller.focusRow('oauth:github/client_id')?.value).toBe(
      'abc123',
    )
    expect(fields.controller.focusedRow.get()).toMatchObject({
      defaultValue: '',
      defaultSource: 'default',
      defaultSetState: false,
    })
    fields.controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'oauth:github/client_id',
      row: slotRow('oauth:github/client_id', 'field', {
        providerKey: 'oauth:github',
        field: 'client_id',
        secret: false,
        value: 'updated',
        source: 'db',
        setState: true,
        defaultValue: 'env-fallback',
        defaultSource: 'env',
        defaultSetState: true,
      }),
    })
    expect(fields.controller.focusedRow.get()).toMatchObject({
      defaultValue: 'env-fallback',
      defaultSource: 'env',
      defaultSetState: true,
    })
    expect(fields.controller.rows.get()[0]?.row).toMatchObject({
      defaultValue: 'env-fallback',
      defaultSource: 'env',
      defaultSetState: true,
    })
    fields.controller.releaseFocus()

    expect(focus).toEqual([
      {
        page: 'hilos_security_oauth_provider',
        tableKey: 'hilosSecurityOauthProviderFields',
        rowKey: 'oauth:github/client_id',
      },
      {
        page: 'hilos_security_oauth_provider',
        tableKey: 'hilosSecurityOauthProviderFields',
        rowKey: '',
      },
    ])
  })
})

describe('createHilosSecurityOauthActions', () => {
  /** A context whose action lifecycle records every dispatch. */
  function recordingContext(): {
    context: HilosSecurityOauthContext
    calls: Array<{ action: string; payload: Record<string, unknown> }>
  } {
    const calls: Array<{
      action: string
      payload: Record<string, unknown>
    }> = []
    const context = {
      connection: {},
      scopes: {},
      actions: {
        dispatch(
          action: string,
          payload: Record<string, unknown>,
        ): ActionHandle {
          calls.push({ action, payload })

          return {} as ActionHandle
        },
      },
    } as unknown as HilosSecurityOauthContext

    return { context, calls }
  }

  it('dispatches a provider field write with the provider, field, and value', () => {
    const { context, calls } = recordingContext()
    createHilosSecurityOauthActions(context).sendProviderSet(
      hilosOAuthProviderKey('google'),
      'client_id',
      'new-client',
    )

    expect(calls).toEqual([
      {
        action: 'security_oauth_provider_set',
        payload: {
          providerKey: 'oauth:google',
          field: 'client_id',
          value: 'new-client',
        },
      },
    ])
  })

  it('dispatches a provider field reset with the provider and field', () => {
    const { context, calls } = recordingContext()
    createHilosSecurityOauthActions(context).sendProviderReset(
      hilosOAuthProviderKey('google'),
      'scope',
    )

    expect(calls).toEqual([
      {
        action: 'security_oauth_provider_reset',
        payload: { providerKey: 'oauth:google', field: 'scope' },
      },
    ])
  })

  it('dispatches the return-address write and reset', () => {
    const { context, calls } = recordingContext()
    const actions = createHilosSecurityOauthActions(context)
    actions.sendRedirectSet('https://app.example/auth/callback')
    actions.sendRedirectReset()

    expect(calls).toEqual([
      {
        action: 'security_oauth_redirect_set',
        payload: { value: 'https://app.example/auth/callback' },
      },
      { action: 'security_oauth_redirect_reset', payload: {} },
    ])
  })
})

const redirect = 'https://app.example/auth/callback'
const providerKey = hilosOAuthProviderKey('github')
const clientId = 'wire-client'

/** Opens the OAuth SDK on a fresh socket so the first action has request id 1. */
function oauthWireConnection() {
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://oauth.example/ws',
    webSocketFactory: () => socket,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  const scopes = new ScopeManager()
  const context = {
    connection,
    scopes,
    actions: new ActionLifecycle(connection),
  }
  connection.connect()
  socket.emit('open')

  return { context, socket }
}

/**
 * Sends through the OAuth SDK and lets the lifecycle settle both outcomes.
 *
 * @param contract The action's shared sample.
 * @param submit The SDK call for this action.
 * @param action The action the rejection identifies.
 * @param accepted The name of the successful case.
 * @param success The reply and message the caller receives.
 * @param reason The reason the caller receives for a refusal.
 */
async function proveOAuthAction(
  contract: ReturnType<typeof readWireContract>,
  submit: (
    actions: ReturnType<typeof createHilosSecurityOauthActions>,
  ) => ActionHandle,
  action: string,
  accepted: 'saved' | 'reset',
  success: ActionResult,
  reason: string,
): Promise<void> {
  await contract.prove({
    request: async (contractCase) => {
      const { context, socket } = oauthWireConnection()
      const { done } = submit(createHilosSecurityOauthActions(context))
      const closed = expect(done).rejects.toBeInstanceOf(ActionError)
      try {
        contractCase.expectSent(String(socket.send.mock.lastCall?.[0]))
      } finally {
        context.connection.close()
        await closed
      }
    },
    [accepted]: async (contractCase) => {
      const { context, socket } = oauthWireConnection()
      try {
        const { done } = submit(createHilosSecurityOauthActions(context))
        socket.emit('message', { data: contractCase.text })
        await expect(done).resolves.toEqual(success)
      } finally {
        context.connection.close()
      }
    },
    refused: async (contractCase) => {
      const { context, socket } = oauthWireConnection()
      try {
        const { done } = submit(createHilosSecurityOauthActions(context))
        const refusal = expect(done).rejects.toMatchObject({
          action,
          outcome: 'fail',
          message: reason,
        })
        socket.emit('message', { data: contractCase.text })
        await refusal
      } finally {
        context.connection.close()
      }
    },
  })
}

describe('OAuth wire contracts', () => {
  it('saves the shared return address and reads the outcome', async () => {
    await proveOAuthAction(
      readWireContract('action/security_oauth_redirect_set.json'),
      (actions) => actions.sendRedirectSet(redirect),
      'security_oauth_redirect_set',
      'saved',
      { message: 'OAuth return address saved.', reply: undefined },
      'The return address must be an absolute http or https URL.',
    )
  })

  it('resets the shared return address and reads the outcome', async () => {
    await proveOAuthAction(
      readWireContract('action/security_oauth_redirect_reset.json'),
      (actions) => actions.sendRedirectReset(),
      'security_oauth_redirect_reset',
      'reset',
      {
        message: 'OAuth return address is back to its default.',
        reply: undefined,
      },
      "Setting 'oauth_redirect_uri' is an orphan and has no catalog default to reset to",
    )
  })

  it('saves a client ID and reads the stored source in the reply', async () => {
    await proveOAuthAction(
      readWireContract('action/security_oauth_provider_set.json'),
      (actions) => actions.sendProviderSet(providerKey, 'client_id', clientId),
      'security_oauth_provider_set',
      'saved',
      {
        message: 'Example sign-in Client ID saved.',
        reply: {
          providerKey,
          field: 'client_id',
          source: 'db',
          value: clientId,
          setState: true,
        },
      },
      'Client ID cannot be empty. Reset it to fall back to the environment value.',
    )
  })

  it('resets a client ID and reads the default source in the reply', async () => {
    await proveOAuthAction(
      readWireContract('action/security_oauth_provider_reset.json'),
      (actions) => actions.sendProviderReset(providerKey, 'client_id'),
      'security_oauth_provider_reset',
      'reset',
      {
        message: 'Example sign-in Client ID is back to its default.',
        reply: {
          providerKey,
          field: 'client_id',
          source: 'default',
          value: '',
          setState: false,
        },
      },
      'Unknown OAuth provider: oauth:removed-provider',
    )
  })

  it('opens the OAuth overview from its page response', async () => {
    await readWireContract('page/hilos_security_oauth.json').prove({
      subscribed: (contractCase) => {
        const { context, socket } = oauthWireConnection()
        const { connection, scopes } = context
        const pages = bindPageScope(connection, scopes)
        const address = createHilosOAuthRedirect(context)
        const providers = createHilosOAuthProvidersTable(context)
        try {
          pages.releaseOnSession()
          const scope = pages.subscribe(HilosPages.SECURITY_OAUTH)
          socket.emit('message', { data: contractCase.text })
          address.start()
          providers.start()

          expect(scopes.page()).toBe(scope)
          expect(pages.pageIdentity.get()?.label).toBe('OAuth providers')
          expect(
            address.controller.rows.get().map(({ row }) => row),
          ).toMatchObject([{ value: redirect, source: 'db' }])
          expect(
            providers.controller.rows.get().map(({ row }) => row),
          ).toMatchObject([
            { providerKey, label: 'Example sign-in', clientIdSource: 'db' },
          ])
          expect(connection.tableWindowDescriptors()).toMatchObject({
            hilosSecurityOauthRedirect: { limit: 1, sort: null },
            hilosSecurityOauthProviders: { limit: 25, sort: null },
          })
        } finally {
          address.dispose()
          providers.dispose()
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })

  it('opens the provider head and its tables from the provider page response', async () => {
    await readWireContract('page/hilos_security_oauth_provider.json').prove({
      subscribed: (contractCase) => {
        const { context, socket } = oauthWireConnection()
        const { connection, scopes } = context
        const pages = bindPageScope(connection, scopes)
        const provider = createSignal(providerKey)
        const summary = createHilosOAuthProviderSummary(context, provider)
        const fields = createHilosOAuthProviderFields(context, provider)
        const head = createHilosOAuthProviderHead(context)
        try {
          pages.releaseOnSession()
          const scope = pages.subscribe(HilosPages.SECURITY_OAUTH_PROVIDER, {
            providerId: 'github',
          })
          socket.emit('message', { data: contractCase.text })
          summary.start()
          fields.start()

          expect(scopes.page()).toBe(scope)
          expect(head.get()).toEqual({
            providerKey,
            label: 'Example sign-in',
            configured: false,
            missingFields: 1,
          })
          // A cold response teaches the window size. The route's narrower filter
          // is already selected, so the controllers ask for matching rows.
          expect(summary.controller.rows.get()).toEqual([])
          expect(fields.controller.rows.get()).toEqual([])
          expect(connection.tableWindowDescriptors()).toMatchObject({
            hilosSecurityOauthProviders: {
              limit: 25,
              sort: null,
              filter: { provider: providerKey },
            },
            hilosSecurityOauthProviderFields: {
              limit: 25,
              sort: null,
              filter: { provider: providerKey },
            },
          })
        } finally {
          summary.dispose()
          fields.dispose()
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })
})
