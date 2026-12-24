import { describe, expect, it } from 'vitest'

import {
  createHilosSecurityStepUpActions,
  createHilosSecurityStepUpTable,
  resolveHilosStepUpOperationRow,
} from '../../../src/admin/security/hilosSecurityStepUp.js'
import { HIDDEN_VALUE } from '../../../src/state/hiddenValue.js'
import { type ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { type HilosTwoFactorContext } from '../../../src/admin/security/hilosSecurityTwoFactor.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { createTableWindowServer } from '../../../src/testing/index.js'

describe('createHilosSecurityStepUpTable', () => {
  it('leaves the table untitled: the page heading names it', () => {
    const table = createHilosSecurityStepUpTable(
      {} as unknown as HilosTwoFactorContext,
    )

    expect(table.controller.frame.declaration?.title).toBeUndefined()
    expect(table.controller.frame.declaration?.subtitle).toBeUndefined()
  })

  it('opens its window on the step-up operations page', () => {
    const windows = createTableWindowServer({
      page: HilosPages.SECURITY_STEP_UP,
      tables: { hilosSecurityStepUp: { rows: [], limit: 25 } },
    })
    const scopes = new ScopeManager()
    scopes.openPage(HilosPages.SECURITY_STEP_UP)
    const context = {
      connection: {
        ...windows.connection,
        sendTableRendered: () => true,
      },
      scopes,
    } as unknown as HilosTwoFactorContext

    const table = createHilosSecurityStepUpTable(context)
    table.start()
    table.controller.refresh()

    expect(
      windows.requests.map(({ page, tableKey }) => ({ page, tableKey })),
    ).toStrictEqual([
      { page: 'hilos_security_step_up', tableKey: 'hilosSecurityStepUp' },
    ])
    table.dispose()
  })
})

describe('resolveHilosStepUpOperationRow', () => {
  it('maps the operation slot onto the view-model', () => {
    expect(
      resolveHilosStepUpOperationRow({
        rowKey: 'change_email',
        slots: {
          operation: {
            operationKey: 'change_email',
            label: 'Change email',
            owner: 'framework',
            enabled: true,
          },
        },
      }),
    ).toStrictEqual({
      operationKey: 'change_email',
      label: 'Change email',
      owner: 'framework',
      enabled: true,
    })
  })

  it('preserves a hidden value mark on the enabled field', () => {
    const row = resolveHilosStepUpOperationRow({
      rowKey: 'change_email',
      slots: {
        operation: {
          operationKey: 'change_email',
          label: 'Change email',
          owner: 'framework',
          enabled: { _hidden: true },
        },
      },
    })

    expect(row.enabled).toBe(HIDDEN_VALUE)
  })
})

describe('createHilosSecurityStepUpActions', () => {
  it('sends one operation and its next state', () => {
    const sent: Array<{ name: string; payload: unknown }> = []
    const actions = {
      dispatch: (name: string, payload: unknown) => {
        sent.push({ name, payload })

        return { done: Promise.resolve({}) }
      },
    } as unknown as ActionLifecycle

    createHilosSecurityStepUpActions({ actions }).sendOperationSet(
      'change_email',
      false,
    )

    expect(sent).toStrictEqual([
      {
        name: 'security_step_up_operation_set',
        payload: { operationKey: 'change_email', enabled: false },
      },
    ])
  })
})
