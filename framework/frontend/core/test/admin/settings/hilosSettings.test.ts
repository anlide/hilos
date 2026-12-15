import { describe, expect, it } from 'vitest'

import {
  createHilosSettingsActions,
  createHilosSettingsTable,
  hasCustomValue,
  isOrphanSetting,
  resolveHilosSettingRow,
  type HilosSettingRow,
  type HilosSettingsContext,
  type SettingValueSource,
} from '../../../src/admin/settings/hilosSettings.js'
import { HilosConnection } from '../../../src/connection/HilosConnection.js'
import {
  ActionLifecycle,
  type ActionHandle,
} from '../../../src/connection/actionLifecycle.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { HIDDEN_VALUE, type Hideable } from '../../../src/state/hiddenValue.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { type TableRow } from '../../../src/state/TableRowsStore.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { Socket } from '../../status/fixtures.js'
import { readWireContract } from '../../wireContract/wireContract.js'
import { proveSettingsAction } from './settingsActionWireContract.js'

/** Build a settings table row whose inline `settings` slot carries the given fields. */
function settingsRow(
  rowKey: string,
  slot: Record<string, unknown> | undefined,
): TableRow {
  return { rowKey, slots: slot === undefined ? {} : { settings: slot } }
}

/** Build a resolved settings view-model with the given value source and override. */
function rowWithSource(
  valueSource: SettingValueSource,
  overrideValue: Hideable<string | null> = null,
): HilosSettingRow {
  return {
    key: 'k',
    type: 'string',
    value: 'v',
    overrideValue,
    defaultValue: null,
    defaultReferenceKey: null,
    valueSource,
    resetDisabledReason: null,
  }
}

describe('resolveHilosSettingRow', () => {
  it('maps every slot field onto the view-model', () => {
    const row = resolveHilosSettingRow(
      settingsRow('chat_bot_timeout_sec', {
        key: 'chat_bot_timeout_sec',
        type: 'float',
        value: '1.5',
        overrideValue: '1.5',
        defaultValue: '1.0',
        defaultReferenceKey: 'default_bot_timeout_sec',
        valueSource: 'reference',
        resetDisabledReason: 'Nothing to reset: a sentence of the server.',
      }),
    )

    expect(row).toEqual({
      key: 'chat_bot_timeout_sec',
      type: 'float',
      value: '1.5',
      overrideValue: '1.5',
      defaultValue: '1.0',
      defaultReferenceKey: 'default_bot_timeout_sec',
      valueSource: 'reference',
      resetDisabledReason: 'Nothing to reset: a sentence of the server.',
    })
  })

  it('keeps a null reset reason as null', () => {
    const row = resolveHilosSettingRow(
      settingsRow('k', {
        key: 'k',
        valueSource: 'override',
        resetDisabledReason: null,
      }),
    )

    expect(row.resetDisabledReason).toBeNull()
  })

  it('maps hidden mark values to the canonical HIDDEN_VALUE', () => {
    const row = resolveHilosSettingRow(
      settingsRow('chat_bot_timeout_sec', {
        key: 'chat_bot_timeout_sec',
        type: 'float',
        value: { _hidden: true },
        overrideValue: { _hidden: true },
        defaultValue: { _hidden: true },
        defaultReferenceKey: { _hidden: true },
        valueSource: 'override',
        resetDisabledReason: { _hidden: true },
      }),
    )

    expect(row.key).toBe('chat_bot_timeout_sec')
    expect(row.type).toBe('float')
    expect(row.value).toBe(HIDDEN_VALUE)
    expect(row.overrideValue).toBe(HIDDEN_VALUE)
    expect(row.defaultValue).toBe(HIDDEN_VALUE)
    expect(row.defaultReferenceKey).toBe(HIDDEN_VALUE)
    expect(row.valueSource).toBe('override')
    expect(row.resetDisabledReason).toBe(HIDDEN_VALUE)
  })

  it('falls back to the row key and orphan source when the slot is absent', () => {
    const row = resolveHilosSettingRow(settingsRow('stray_key', undefined))

    expect(row.key).toBe('stray_key')
    expect(row.type).toBe('')
    expect(row.value).toBeNull()
    expect(row.overrideValue).toBeNull()
    expect(row.defaultValue).toBeNull()
    expect(row.defaultReferenceKey).toBeNull()
    expect(row.valueSource).toBe('orphan')
    expect(row.resetDisabledReason).toBeNull()
  })

  it('narrows an unknown valueSource to orphan', () => {
    const row = resolveHilosSettingRow(
      settingsRow('weird', { key: 'weird', valueSource: 'not-a-source' }),
    )

    expect(row.valueSource).toBe('orphan')
  })
})

describe('isOrphanSetting', () => {
  it('is true only for an orphan source', () => {
    expect(isOrphanSetting(rowWithSource('orphan'))).toBe(true)
    expect(isOrphanSetting(rowWithSource('override'))).toBe(false)
    expect(isOrphanSetting(rowWithSource('default'))).toBe(false)
    expect(isOrphanSetting(rowWithSource('reference'))).toBe(false)
  })
})

describe('hasCustomValue', () => {
  it('reads the value source so a masked override still counts as custom', () => {
    expect(hasCustomValue(rowWithSource('override', 'mine'))).toBe(true)
    expect(hasCustomValue(rowWithSource('override', HIDDEN_VALUE))).toBe(true)
    expect(hasCustomValue(rowWithSource('orphan', 'mine'))).toBe(true)
    expect(hasCustomValue(rowWithSource('orphan', null))).toBe(true)
    expect(hasCustomValue(rowWithSource('default'))).toBe(false)
    expect(hasCustomValue(rowWithSource('reference'))).toBe(false)
  })
})

describe('createHilosSettingsTable', () => {
  it('shows the catalog empty message only for an unfiltered empty window', () => {
    const context = {
      connection: {
        sendTableViewport: () => undefined,
        sendTableRendered: () => true,
      },
      scopes: {},
      actions: {},
    } as unknown as HilosSettingsContext
    const { controller } = createHilosSettingsTable(context)

    expect(controller.frame.body.get()).toBe('loading')

    controller.ingestSubscriptionWindow(
      [],
      0,
      true,
      null,
      null,
      10,
      undefined,
      {},
      [],
    )

    expect(controller.frame.body.get()).toBe('empty')
    expect(controller.frame.declaration.empty).toEqual({
      title: 'This project declares no settings',
      hint: 'Setting keys are declared in the project catalog in code. They cannot be added from this screen.',
    })
    expect(controller.frame.declaration.mainAction).toBeUndefined()

    controller.setSearch('missing setting')
    controller.ingestWindow([], 0, true, null, null, 10)

    expect(controller.frame.body.get()).toBe('empty_filtered')

    controller.setSearch('')
    controller.ingestWindow([], 0, true, null, null, 10)

    expect(controller.frame.body.get()).toBe('empty')
    controller.dispose()
  })

  it('asks for the reset reason with the row actions and follows it live', () => {
    const context = {
      connection: { sendTableViewport: () => undefined },
      scopes: {},
      actions: {},
    } as unknown as HilosSettingsContext
    const { controller } = createHilosSettingsTable(context)
    const reason =
      'This setting is on its default, so there is nothing to reset.'
    const slot = { key: 'k', type: 'string', value: 'v' }

    expect(
      controller.frame.columns.get().find((column) => column.key === 'actions')
        ?.reads,
    ).toContain('resetDisabledReason')

    controller.ingestWindow(
      [
        settingsRow('k', {
          ...slot,
          valueSource: 'default',
          resetDisabledReason: reason,
        }),
      ],
      1,
      true,
      null,
      null,
      10,
    )
    expect(controller.rows.get()[0]?.row?.resetDisabledReason).toBe(reason)

    controller.ingestDelta({
      kind: 'row_updated',
      rowKey: 'k',
      row: settingsRow('k', {
        ...slot,
        valueSource: 'override',
        resetDisabledReason: null,
      }),
    })
    expect(controller.rows.get()[0]?.row?.resetDisabledReason).toBeNull()
    controller.dispose()
  })

  it('leaves row text height unconstrained and has no participating columns', () => {
    const context = {
      connection: { sendTableViewport: () => undefined },
      scopes: {},
      actions: {},
    } as unknown as HilosSettingsContext
    const { controller } = createHilosSettingsTable(context)

    expect(controller.frame.rowHeight.mode).toBe('content')
    expect(
      controller.frame.columns
        .get()
        .filter((column) => column.heightContent !== undefined),
    ).toEqual([])
    controller.dispose()
  })
})

describe('createHilosSettingsActions', () => {
  /** A context whose action lifecycle records every dispatch. */
  function recordingContext(): {
    context: HilosSettingsContext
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
    } as unknown as HilosSettingsContext

    return { context, calls }
  }

  it('dispatches reset with the key only', () => {
    const { context, calls } = recordingContext()
    createHilosSettingsActions(context).sendSettingReset('example_string')

    expect(calls).toEqual([
      {
        action: 'setting_reset',
        payload: { key: 'example_string' },
      },
    ])
  })
})

describe('Settings wire contracts', () => {
  const key = 'example_integer'
  const orphan = 'retired_label'
  const saved = 'Setting "example_integer" saved.'
  const wrongType =
    "Setting 'example_integer' takes a whole number; 'many' is not one"

  it('sends an add and settles a save or a value refusal', async () => {
    await proveSettingsAction(
      readWireContract('action/setting_add.json'),
      'setting_add',
      {
        refused: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingAdd(key, 'many'),
          outcome: { refusal: wrongType },
        },
        saved: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingAdd(key, '7'),
          outcome: { message: saved },
        },
      },
    )
  })

  it('sends an update and settles a save or a value refusal', async () => {
    await proveSettingsAction(
      readWireContract('action/setting_update.json'),
      'setting_update',
      {
        saved: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingUpdate(key, '12'),
          outcome: { message: saved },
        },
        refused: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingUpdate(key, 'many'),
          outcome: { refusal: wrongType },
        },
      },
    )
  })

  it('sends a delete and settles a silent success or a catalog refusal', async () => {
    await proveSettingsAction(
      readWireContract('action/setting_delete.json'),
      'setting_delete',
      {
        deleted: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingDelete(orphan),
          outcome: { message: undefined },
        },
        refused: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingDelete(key),
          outcome: {
            refusal: 'Only orphan settings (not in catalog) can be deleted',
          },
        },
      },
    )
  })

  it('sends a reset and settles a return to default or an orphan refusal', async () => {
    await proveSettingsAction(
      readWireContract('action/setting_reset.json'),
      'setting_reset',
      {
        reset: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingReset(key),
          outcome: {
            message: 'Setting "example_integer" is back to its default.',
          },
        },
        refused: {
          send: (context) =>
            createHilosSettingsActions(context).sendSettingReset(orphan),
          outcome: {
            refusal:
              "Setting 'retired_label' is an orphan and has no catalog default to reset to",
          },
        },
      },
    )
  })

  it('reads the Settings page identity and initial settings table', async () => {
    await readWireContract('page/hilos_settings.json').prove({
      subscribed: (sample) => {
        const socket = new Socket()
        const connection = new HilosConnection({
          url: 'ws://test/ws',
          webSocketFactory: () => socket,
          projectSchemas: PAGE_SIGNAL_SCHEMAS,
        })
        const scopes = new ScopeManager()
        const pages = bindPageScope(connection, scopes)
        const table = createHilosSettingsTable({
          connection,
          scopes,
          actions: new ActionLifecycle(connection),
        })

        try {
          connection.connect()
          socket.emit('open')
          pages.releaseOnSession()
          pages.subscribe(HilosPages.SETTINGS)
          socket.emit('message', { data: sample.text })
          table.start()

          expect(pageIdentity(scopes).get()).toMatchObject({
            label: 'Settings',
            breadcrumb: [
              { page: HilosPages.DASHBOARD, label: 'Hilos' },
              { page: HilosPages.SETTINGS, label: 'Settings' },
            ],
          })
          const valueOptions = [
            { value: 'local', label: 'Local (Ollama)' },
            { value: 'external', label: 'OpenAI-compatible service' },
            { value: 'openai', label: 'OpenAI' },
            { value: 'claude', label: 'Claude' },
          ]
          const rows = table.controller.rows.get().map(({ row }) => row)
          expect(rows).toEqual([
            {
              key,
              type: 'integer',
              value: '7',
              overrideValue: '7',
              defaultValue: '3',
              defaultReferenceKey: null,
              valueSource: 'override',
              resetDisabledReason: null,
            },
            {
              key: 'moderation.image.provider',
              type: 'string',
              value: 'claude',
              overrideValue: 'claude',
              defaultValue: 'local',
              defaultReferenceKey: null,
              valueSource: 'override',
              resetDisabledReason: null,
              valueOptions,
            },
            {
              key: 'moderation.text.provider',
              type: 'string',
              value: 'local',
              overrideValue: null,
              defaultValue: 'local',
              defaultReferenceKey: null,
              valueSource: 'default',
              resetDisabledReason:
                'This setting already uses its default value, so there is no override to reset.',
              valueOptions,
            },
          ])
          expect(rows[0]).not.toHaveProperty('valueOptions')

          const imageKey = 'moderation.image.provider'
          socket.emit('message', {
            data: JSON.stringify({
              type: 'table_viewport_delta',
              data: {
                page: HilosPages.SETTINGS,
                tableKey: 'settings',
                kind: 'row_updated',
                rowKey: imageKey,
                row: settingsRow(imageKey, {
                  ...rows[1],
                  value: 'openai',
                  overrideValue: 'openai',
                }),
              },
            }),
          })
          expect(table.controller.rows.get()[1]?.row).toEqual({
            ...rows[1],
            value: 'openai',
            overrideValue: 'openai',
            valueOptions,
          })
        } finally {
          table.dispose()
          pages.unsubscribe()
          connection.close()
        }
      },
    })
  })
})
