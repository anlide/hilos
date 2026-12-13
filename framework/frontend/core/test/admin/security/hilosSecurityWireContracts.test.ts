import { describe, expect, it } from 'vitest'

import {
  createHilosSecurityImpersonationActions,
  createHilosSecurityImpersonationTable,
  createHilosSecurityOverview,
  createHilosSecurityStepUpActions,
  createHilosSecurityStepUpTable,
  createHilosSecurityTwoFactorActions,
  createHilosSecurityTwoFactorTable,
  createHilosSignInMethodsActions,
  createHilosSignInMethodsTable,
  HILOS_IMPERSONATION_SCOPE_VALUES,
  HilosImpersonationSettingKey,
  HilosSecondFactorSettingKey,
  type HilosSecurityOverview,
} from '../../../src/admin/security/index.js'
import {
  PASSKEY_METHOD_KEY,
  PASSWORD_METHOD_KEY,
} from '../../../src/auth/authFlow.js'
import {
  ActionError,
  ActionLifecycle,
  type ActionHandle,
} from '../../../src/connection/actionLifecycle.js'
import {
  HilosConnection,
  type TableViewportDescriptor,
} from '../../../src/connection/HilosConnection.js'
import {
  HilosPages,
  type HilosPageKey,
} from '../../../src/routing/hilosPages.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { type TableViewportController } from '../../../src/table/TableViewportController.js'
import { Socket } from '../../status/fixtures.js'
import {
  readWireContract,
  type WireContract,
  type WireContractCase,
} from '../../wireContract/wireContract.js'

function securityWireConnection() {
  const socket = new Socket()
  const connection = new HilosConnection({
    url: 'ws://security.example/ws',
    webSocketFactory: () => socket,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  const context = {
    connection,
    scopes: new ScopeManager(),
    actions: new ActionLifecycle(connection),
  }
  connection.connect()
  socket.emit('open')

  return { context, socket }
}

type SecurityWireContext = ReturnType<typeof securityWireConnection>['context']

async function proveAction(
  contract: WireContract,
  action: string,
  submit: (context: SecurityWireContext) => ActionHandle,
  reason: string,
  message?: string,
  submitRefused = submit,
): Promise<void> {
  await contract.prove({
    request: async (sample) => {
      const { context, socket } = securityWireConnection()
      const { done } = submit(context)
      const closed = expect(done).rejects.toBeInstanceOf(ActionError)
      try {
        sample.expectSent(String(socket.send.mock.lastCall?.[0]))
      } finally {
        context.connection.close()
        await closed
      }
    },
    saved: async (sample) => {
      const { context, socket } = securityWireConnection()
      try {
        const { done } = submit(context)
        const settled = expect(done).resolves.toEqual({
          message,
          reply: undefined,
        })
        socket.emit('message', { data: sample.text })
        await settled
      } finally {
        context.connection.close()
      }
    },
    refused: async (sample) => {
      const { context, socket } = securityWireConnection()
      try {
        const { done } = submitRefused(context)
        const refused = expect(done).rejects.toMatchObject({
          action,
          outcome: 'fail',
          message: reason,
        })
        socket.emit('message', { data: sample.text })
        await refused
      } finally {
        context.connection.close()
      }
    },
  })
}

function provePage(
  sample: WireContractCase,
  page: HilosPageKey,
  label: string,
  verify: (context: SecurityWireContext) => void,
): void {
  const { context, socket } = securityWireConnection()
  const { connection, scopes } = context
  const pages = bindPageScope(connection, scopes)
  try {
    pages.releaseOnSession()
    const scope = pages.subscribe(page)
    socket.emit('message', { data: sample.text })
    expect(scopes.page()).toBe(scope)
    expect(pages.pageIdentity.get()?.label).toBe(label)
    verify(context)
  } finally {
    pages.unsubscribe()
    connection.close()
  }
}

function proveWindow<Row>(
  connection: HilosConnection,
  table: {
    controller: TableViewportController<Row>
    start(): void
    dispose(): void
  },
  descriptors: Record<string, Partial<TableViewportDescriptor>>,
  assertRows: (rows: readonly (Row | null)[]) => void,
): void {
  try {
    table.start()
    assertRows(table.controller.rows.get().map(({ row }) => row))
    expect(connection.tableWindowDescriptors()).toMatchObject(descriptors)
  } finally {
    table.dispose()
  }
}

describe('Security settings wire contracts', () => {
  it('saves a two-factor trust duration and reads the range refusal', async () => {
    await proveAction(
      readWireContract('action/security_2fa_setting_set.json'),
      'security_2fa_setting_set',
      (context) =>
        createHilosSecurityTwoFactorActions(context).sendSettingSet(
          HilosSecondFactorSettingKey.trustDays,
          '45',
        ),
      'Value must be a whole number of days from 0 to 365',
      'Two-factor setting saved.',
      (context) =>
        createHilosSecurityTwoFactorActions(context).sendSettingSet(
          HilosSecondFactorSettingKey.trustDays,
          '366',
        ),
    )
  })

  it('changes the two-factor trust switch and reads the outdated-key refusal', async () => {
    await proveAction(
      readWireContract('action/security_2fa_switch_set.json'),
      'security_2fa_switch_set',
      (context) =>
        createHilosSecurityTwoFactorActions(context).switchSet(
          HilosSecondFactorSettingKey.forgetTrustsOnDisable,
          false,
        ),
      'Unknown two-factor setting',
      undefined,
      (context) =>
        createHilosSecurityTwoFactorActions(context).switchSet(
          'auth.second_factor.remember_browser',
          false,
        ),
    )
  })

  it('switches off a sign-in method and reads the last-method refusal', async () => {
    await proveAction(
      readWireContract('action/security_sign_in_method_set.json'),
      'security_sign_in_method_set',
      (context) =>
        createHilosSignInMethodsActions(context).sendMethodSet(
          PASSKEY_METHOD_KEY,
          false,
        ),
      'At least one sign-in method must stay on',
      undefined,
      (context) =>
        createHilosSignInMethodsActions(context).sendMethodSet(
          PASSWORD_METHOD_KEY,
          false,
        ),
    )
  })

  it('sets the passkey policy and reads the refusal when no passkey is wired', async () => {
    await proveAction(
      readWireContract('action/security_passkey_unproven_set.json'),
      'security_passkey_unproven_set',
      (context) =>
        createHilosSignInMethodsActions(context).sendPasskeyUnprovenSet(true),
      'Unknown sign-in method: passkey',
    )
  })

  it('sets the step-up switch and reads the refusal for a retired operation', async () => {
    await proveAction(
      readWireContract('action/security_step_up_operation_set.json'),
      'security_step_up_operation_set',
      (context) =>
        createHilosSecurityStepUpActions(context).sendOperationSet(
          'change_name',
          true,
        ),
      'Unknown operation: retired_operation',
      undefined,
      (context) =>
        createHilosSecurityStepUpActions(context).sendOperationSet(
          'retired_operation',
          true,
        ),
    )
  })

  it('sets the impersonation scope and reads the library refusal', async () => {
    const [view] = HILOS_IMPERSONATION_SCOPE_VALUES
    await proveAction(
      readWireContract('action/security_impersonation_scope_set.json'),
      'security_impersonation_scope_set',
      (context) =>
        createHilosSecurityImpersonationActions(context).sendScopeSet(view),
      'Choose view only or view and act',
      'Impersonation setting saved.',
    )
  })

  it('changes an impersonation switch and reads the outdated-key refusal', async () => {
    await proveAction(
      readWireContract('action/security_impersonation_switch_set.json'),
      'security_impersonation_switch_set',
      (context) =>
        createHilosSecurityImpersonationActions(context).sendSwitchSet(
          HilosImpersonationSettingKey.blocked,
          false,
        ),
      'Unknown impersonation setting',
      undefined,
      (context) =>
        createHilosSecurityImpersonationActions(context).sendSwitchSet(
          'auth.impersonation.enabled',
          false,
        ),
    )
  })

  it('opens the two-factor page with the saved trust duration and window', async () => {
    await readWireContract('page/hilos_security_2fa.json').prove({
      subscribed: (sample) =>
        provePage(sample, HilosPages.SECURITY_2FA, 'Two-factor', (context) => {
          proveWindow(
            context.connection,
            createHilosSecurityTwoFactorTable(context),
            { hilosSecurityTwoFactor: { limit: 8, filter: {}, sort: null } },
            (rows) => {
              expect(rows).toHaveLength(8)
              expect(rows).toContainEqual({
                rowKey: HilosSecondFactorSettingKey.trustDays,
                value: '45',
                defaultValue: '30',
                enabled: false,
                editDisabledReason: null,
              })
            },
          )
        }),
    })
  })

  it('opens the sign-in methods page with the wired methods and window', async () => {
    await readWireContract('page/hilos_security_sign_in_methods.json').prove({
      subscribed: (sample) =>
        provePage(
          sample,
          HilosPages.SECURITY_SIGN_IN_METHODS,
          'Sign-in methods',
          (context) => {
            proveWindow(
              context.connection,
              createHilosSignInMethodsTable(context),
              {
                hilosSecuritySignInMethods: {
                  limit: 25,
                  filter: {},
                  sort: null,
                },
              },
              (rows) =>
                expect(rows).toEqual([
                  {
                    methodKey: PASSWORD_METHOD_KEY,
                    label: 'Password',
                    enabled: true,
                    ready: true,
                    providerKey: null,
                  },
                  {
                    methodKey: PASSKEY_METHOD_KEY,
                    label: 'Passkey',
                    enabled: false,
                    ready: true,
                    providerKey: null,
                  },
                ]),
            )
          },
        ),
    })
  })

  it('opens the step-up page with the operation switches and window', async () => {
    await readWireContract('page/hilos_security_step_up.json').prove({
      subscribed: (sample) =>
        provePage(
          sample,
          HilosPages.SECURITY_STEP_UP,
          'Operations that ask for confirmation',
          (context) => {
            proveWindow(
              context.connection,
              createHilosSecurityStepUpTable(context),
              { hilosSecurityStepUp: { limit: 2, filter: {}, sort: null } },
              (rows) =>
                expect(rows).toEqual([
                  {
                    operationKey: 'change_email',
                    label: 'Change email',
                    owner: 'framework',
                    enabled: true,
                  },
                  {
                    operationKey: 'change_name',
                    label: 'Change name',
                    owner: 'framework',
                    enabled: true,
                  },
                ]),
            )
          },
        ),
    })
  })

  it('opens the impersonation page with the saved scope and window', async () => {
    await readWireContract('page/hilos_security_impersonation.json').prove({
      subscribed: (sample) =>
        provePage(
          sample,
          HilosPages.SECURITY_IMPERSONATION,
          'Impersonation',
          (context) => {
            proveWindow(
              context.connection,
              createHilosSecurityImpersonationTable(context),
              {
                hilosSecurityImpersonation: {
                  limit: 7,
                  filter: {},
                  sort: null,
                },
              },
              (rows) => {
                expect(rows).toHaveLength(7)
                expect(rows).toContainEqual({
                  rowKey: HilosImpersonationSettingKey.scope,
                  value: 'view',
                  defaultValue: 'act',
                  enabled: false,
                })
              },
            )
          },
        ),
    })
  })

  it('opens the security overview for the administrator and the viewer', async () => {
    const overview: HilosSecurityOverview = {
      twoFactor: { enabled: true, required: 'none' },
      stepUp: { enabledCount: 2, totalCount: 3 },
      oauth: {
        configuredCount: 1,
        totalCount: 5,
        unconfigured: [
          {
            providerKey: 'oauth:google',
            label: 'Empty preset',
            missingFields: 2,
          },
          {
            providerKey: 'oauth:partial',
            label: 'Partial recipe',
            missingFields: 1,
          },
          {
            providerKey: 'oauth:github',
            label: 'Env provider',
            missingFields: 2,
          },
          {
            providerKey: 'oauth:stored',
            label: 'Stored provider',
            missingFields: 2,
          },
        ],
      },
      signInMethods: {
        enabledCount: 10,
        totalCount: 10,
        unready: [
          { methodKey: 'sms', label: 'Phone code' },
          { methodKey: 'magic_link', label: 'Email link' },
        ],
      },
      impersonation: { allowed: true, scope: 'act' },
    }

    await readWireContract('page/hilos_security.json').prove({
      subscribed: (sample) =>
        provePage(sample, HilosPages.SECURITY, 'Security Center', (context) => {
          expect(createHilosSecurityOverview(context).get()).toEqual(overview)
          expect(context.connection.tableWindowDescriptors()).toEqual({})
        }),
      viewer: (sample) =>
        provePage(sample, HilosPages.SECURITY, 'Security Center', (context) => {
          expect(createHilosSecurityOverview(context).get()).toEqual({
            ...overview,
            twoFactor: { ...overview.twoFactor, required: HIDDEN_VALUE },
            signInMethods: {
              ...overview.signInMethods,
              enabledCount: HIDDEN_VALUE,
              unready: HIDDEN_VALUE,
            },
          })
          expect(context.connection.tableWindowDescriptors()).toEqual({})
        }),
    })
  })
})
