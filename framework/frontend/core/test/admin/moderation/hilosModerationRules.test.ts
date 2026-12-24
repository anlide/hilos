import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../../src/connection/HilosConnection.js'
import { ActionLifecycle } from '../../../src/connection/actionLifecycle.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { ScopeManager } from '../../../src/state/ScopeManager.js'
import { createSignal, subscribeSignal } from '../../../src/state/signal.js'
import {
  bindPageScope,
  PAGE_SIGNAL_SCHEMAS,
} from '../../../src/subscription/bindPageScope.js'
import { type TableSortOrder } from '../../../src/table/TableViewportController.js'
import {
  createHilosModerationKind,
  createHilosModerationRules,
  createHilosModerationRuleDelete,
  createHilosModerationRuleEdit,
  HILOS_MODERATION_RULE_SLOT,
  moderationKindRulesPath,
  resolveHilosModerationRuleRow,
} from '../../../src/admin/moderation/index.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { readWireContract } from '../../wireContract/wireContract.js'

const PAGE = HilosPages.MODERATION_KIND_RULES
const TABLE = 'hilosModerationRules'
const cleanups: Array<() => void> = []
afterEach(() => {
  for (const cleanup of cleanups.splice(0)) cleanup()
  vi.useRealTimers()
})
function wireRule(id = 1, kind = 'first', rule = `Rule ${id}`) {
  return { rowKey: String(id), slots: { rule: { id, kind, rule } } }
}

/** Real parsing, page scopes, replay and both viewport bindings, with only the socket scripted. */
function setup(view?: { readonly openAdd: () => void }, initialKind = 'first') {
  const listeners = new Map<string, (event: { data?: unknown }) => void>()
  const sent: Array<Record<string, unknown>> = []
  const socket: WebSocketLike = {
    send: (text) => sent.push(JSON.parse(String(text))),
    close: () => {},
    addEventListener: (name, listener) => listeners.set(name, listener),
  }
  const connection = new HilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
    projectSchemas: PAGE_SIGNAL_SCHEMAS,
  })
  const scopes = new ScopeManager()
  const pages = bindPageScope(connection, scopes)
  const kind = createSignal(initialKind)
  connection.connect()
  listeners.get('open')?.({})
  pages.releaseOnSession()
  pages.subscribe(PAGE, { kind: kind.get() })
  const registered = vi.spyOn(connection, 'registerTableWindow')
  const rules = createHilosModerationRules({ connection, scopes }, kind, view)
  const detail = createHilosModerationKind({ connection, scopes }, kind, PAGE)
  cleanups.push(() => {
    detail.dispose()
    rules.dispose()
    connection.close()
  })
  const receive = (type: string, data: unknown) =>
    listeners.get('message')?.({ data: JSON.stringify({ type, data }) })
  function window(
    rows = [wireRule()],
    totalCount = rows.length,
    options: {
      readonly filter?: Readonly<Record<string, unknown>>
      readonly sort?: TableSortOrder
      readonly rowsBefore?: number
      readonly limit?: number
    } = {},
  ) {
    return {
      filter: options.filter ?? { kind: kind.get() },
      rows,
      sort: options.sort ?? [{ field: 'id', direction: 'asc' }],
      totalCount,
      totalExact: true,
      hasRowsBefore: (options.rowsBefore ?? 0) > 0,
      hasRowsAfter: (options.rowsBefore ?? 0) + rows.length < totalCount,
      firstAnchor: rows.length ? { id: rows[0].slots.rule.id } : null,
      lastAnchor: rows.length ? { id: rows.at(-1)!.slots.rule.id } : null,
      limit: options.limit ?? 25,
      rowsBefore: options.rowsBefore ?? 0,
    }
  }
  function answer(
    rows = [wireRule()],
    totalCount = rows.length,
    options: Parameters<typeof window>[2] = {},
  ) {
    receive('page_response', {
      page: PAGE,
      payload: {
        windows: {
          hilosModerationKinds: {
            ...window([]),
            rows: [
              {
                rowKey: kind.get(),
                slots: {
                  kind: {
                    kind: kind.get(),
                    title: `Title ${kind.get()}`,
                    ownRuleCount: totalCount,
                    defaultRules: ['Built-in rule'],
                  },
                },
              },
            ],
            limit: 1,
            totalCount: 1,
          },
          [TABLE]: window(rows, totalCount, options),
        },
      },
    })
  }
  const viewports = () =>
    sent.filter((frame) => frame.type === 'table_viewport')
  function reply(
    rows = [wireRule()],
    requestId = String(viewports().at(-1)?.requestId),
    totalCount = rows.length,
    options: Parameters<typeof window>[2] = {},
  ) {
    receive('table_window', {
      page: PAGE,
      tableKey: TABLE,
      ...window(rows, totalCount, options),
      requestId,
    })
  }
  return {
    connection,
    scopes,
    pages,
    kind,
    rules,
    detail,
    sent,
    receiveText: (data: string) => listeners.get('message')?.({ data }),
    receive,
    answer,
    reply,
    viewports,
    registered,
    start() {
      detail.start()
      rules.start()
    },
    reopen() {
      connection.close()
      connection.connect()
      listeners.get('open')?.({})
      pages.releaseOnSession()
    },
  }
}

describe('moderation Rules', () => {
  it('reads the selected kind and its page context from the wire contract', async () => {
    await readWireContract('page/hilos_moderation_kind_rules.json').prove({
      subscribed: (sample) => {
        const h = setup(undefined, 'test_note')
        h.start()
        h.receiveText(sample.text)

        expect(h.detail.row.get()).toMatchObject({
          kind: 'test_note',
          title: 'Project note',
          owner: 'project',
          model: 'text-default',
          ownRuleCount: 1,
          defaultRules: ['Polite notes.', 'No spam.'],
        })
        expect(h.rules.current.get()).toBe(true)
        expect(h.rules.controller.rows.get().map((view) => view.row)).toEqual([
          { id: 1, kind: 'test_note', rule: 'Rule 00.' },
        ])
        expect(pageIdentity(h.scopes).get()).toMatchObject({
          label: 'Rules',
          pageHeadOwner: { page: HilosPages.MODERATION_KIND, label: 'Kind' },
          pageTabs: [
            { page: HilosPages.MODERATION_KIND, label: 'Overview' },
            { page: HilosPages.MODERATION_KIND_RULES, label: 'Rules' },
          ],
        })
      },
    })
  })

  it('resolves only typed scalar fields and encodes the kind in its section URL', () => {
    expect(resolveHilosModerationRuleRow(wireRule())).toEqual({
      id: 1,
      kind: 'first',
      rule: 'Rule 1',
    })
    expect(
      resolveHilosModerationRuleRow({
        rowKey: '1',
        slots: { rule: { id: [], kind: {}, rule: ['bad'] } },
      }),
    ).toEqual({ id: 0, kind: '', rule: '' })
    expect(moderationKindRulesPath('project/kind with spaces')).toBe(
      '/hilos/moderation/kind/project%2Fkind%20with%20spaces/rules',
    )
  })

  it('offers one optional Add rule callback in the frame for empty and populated windows', () => {
    const openAdd = vi.fn()
    const h = setup({ openAdd })
    h.start()
    h.answer([])
    const c = h.rules.controller
    expect(c.frame.body.get()).toBe('empty')
    expect(c.frame.declaration.mainAction).toEqual({
      label: 'Add rule',
      press: openAdd,
    })
    c.frame.declaration.mainAction?.press()
    h.answer()
    expect(c.frame.body.get()).toBe('rows')
    expect(c.frame.declaration.mainAction?.press).toBe(openAdd)
    c.frame.declaration.mainAction?.press()
    expect(openAdd).toHaveBeenCalledTimes(2)
    expect(h.rules.current.get()).toBe(true)
    expect(c.descriptor()).toMatchObject({
      filter: { kind: 'first' },
      rendered: ['rule', 'id', 'kind'],
    })
    expect(c.rows.get()[0].row).toEqual({
      id: 1,
      kind: 'first',
      rule: 'Rule 1',
    })
    expect(h.viewports()).toEqual([])
  })

  it.each(['before start', 'after start'])(
    'uses one complete page answer %s without a viewport request',
    (timing) => {
      const h = setup()
      expect(h.rules.current.get()).toBe(false)
      expect(h.rules.controller.descriptor()).toBeNull()
      if (timing === 'before start') h.answer()
      h.start()
      h.start()
      if (timing === 'after start') h.answer()
      expect(h.rules.current.get()).toBe(true)
      expect(h.rules.controller.rows.get().map((view) => view.row)).toEqual([
        { id: 1, kind: 'first', rule: 'Rule 1' },
      ])
      expect(h.detail.row.get()?.kind).toBe('first')
      expect(h.registered).toHaveBeenCalledTimes(2)
      expect(h.viewports()).toEqual([])
      expect(h.rules.controller.descriptor()).toMatchObject({
        filter: { kind: 'first' },
        limit: 25,
        sort: [{ field: 'id', direction: 'asc' }],
        rendered: ['rule', 'id', 'kind'],
      })
      expect(h.rules.controller.frame.declaration).toMatchObject({
        search: { placeholder: 'Search rules…' },
      })
      expect(h.rules.controller.frame.columns.get()).toEqual([
        {
          key: 'rule',
          label: 'Rule',
          sortable: true,
          card: 'title',
          heightContent: 'text',
          reads: ['id', 'kind'],
        },
        {
          key: 'actions',
          label: '',
          reads: ['id', 'kind', 'rule'],
          headerClass: 'text-end',
          cellClass: 'text-end text-nowrap',
        },
      ])
      for (const key of [
        'title',
        'mainAction',
        'bulkActions',
        'empty',
        'filteredEmpty',
        'filters',
      ])
        expect(h.rules.controller.frame.declaration).not.toHaveProperty(key)
      expect(
        h.sent.filter((frame) => frame.type === 'table_rendered'),
      ).toContainEqual({
        type: 'table_rendered',
        page: PAGE,
        tableKey: TABLE,
        rendered: ['rule', 'id', 'kind'],
      })
    },
  )

  it('keeps the URL kind through search, sort, filter replacement, Reset and pagination, then reconnects from N rules to zero without a late reply rollback', () => {
    const h = setup()
    h.start()
    h.answer([wireRule()], 70)
    const c = h.rules.controller
    c.setSearch('term')
    h.reply([wireRule(1, 'first', 'term rule')], undefined, 70, {
      filter: { kind: 'first', search: 'term' },
    })
    c.setSort('rule')
    h.reply([wireRule(1, 'first', 'term rule')], undefined, 70, {
      filter: { kind: 'first', search: 'term' },
      sort: [{ field: 'rule', direction: 'asc' }],
    })
    expect(c.descriptor()).toMatchObject({
      filter: { kind: 'first', search: 'term' },
      sort: [{ field: 'rule', direction: 'asc' }],
    })
    c.setFilters({ kind: 'forged', search: 'kept' })
    h.reply([wireRule(1, 'first', 'kept rule')], undefined, 70, {
      filter: { kind: 'first', search: 'kept' },
      sort: [{ field: 'rule', direction: 'asc' }],
    })
    expect(h.viewports().at(-1)?.filter).toEqual({
      kind: 'first',
      search: 'kept',
    })
    c.resetFilters()
    h.reply([wireRule()], undefined, 70, {
      sort: [{ field: 'rule', direction: 'asc' }],
    })
    expect(c.descriptor()?.filter).toEqual({ kind: 'first' })
    c.nextPage()
    h.reply([wireRule()], undefined, 70, {
      sort: [{ field: 'rule', direction: 'asc' }],
      rowsBefore: 25,
    })
    c.prevPage()
    h.reply([wireRule()], undefined, 70, {
      sort: [{ field: 'rule', direction: 'asc' }],
    })
    c.setSearch('retained')
    h.reply([wireRule(1, 'first', 'retained old rule')], undefined, 70, {
      filter: { kind: 'first', search: 'retained' },
      sort: [{ field: 'rule', direction: 'asc' }],
    })
    c.setPage(2)
    expect(h.viewports().at(-1)).toMatchObject({
      pageIndex: 2,
      filter: { kind: 'first', search: 'retained' },
      requestId: expect.any(String),
    })
    for (const frame of h.viewports())
      expect(frame.filter).toMatchObject({ kind: 'first' })
    const oldRequestId = String(h.viewports().at(-1)?.requestId)
    expect(c.acceptsWindowResponse(oldRequestId)).toBe(true)
    expect(c.rows.get().map((view) => view.row)).toEqual([
      { id: 1, kind: 'first', rule: 'retained old rule' },
    ])
    expect(c.frame.footer.get()).toMatchObject({
      totalCount: 70,
      totalExact: true,
    })
    expect(h.rules.current.get()).toBe(true)
    expect(h.detail.row.get()).toMatchObject({
      kind: 'first',
      ownRuleCount: 70,
    })
    const held = c.descriptor()
    expect(held).toEqual({
      filter: { kind: 'first', search: 'retained' },
      sort: [{ field: 'rule', direction: 'asc' }],
      limit: 25,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: 2,
      rendered: ['rule', 'id', 'kind'],
    })
    const requests = h.viewports().length
    h.reopen()
    const subscribe = h.sent
      .filter((frame) => frame.type === 'page_subscribe')
      .at(-1)
    expect(subscribe).toMatchObject({
      page: PAGE,
      params: { kind: 'first' },
    })
    const windows = subscribe?.tableWindows as Record<string, unknown>
    expect(windows[TABLE]).toEqual({
      filter: { kind: 'first', search: 'retained' },
      sort: [{ field: 'rule', direction: 'asc' }],
      limit: 25,
      pageIndex: 2,
      rendered: ['rule', 'id', 'kind'],
    })
    expect(held).not.toHaveProperty('requestId')
    h.answer([], 0, {
      filter: { kind: 'first', search: 'retained' },
      sort: [{ field: 'rule', direction: 'asc' }],
    })
    expect(c.rows.get()).toEqual([])
    expect(c.frame.footer.get()).toMatchObject({
      totalCount: 0,
      totalExact: true,
    })
    expect(h.rules.current.get()).toBe(true)
    expect(h.detail.row.get()).toMatchObject({ kind: 'first', ownRuleCount: 0 })
    expect(c.descriptor()).toEqual(held)

    h.reply([wireRule(1, 'first', 'retained stale rule')], oldRequestId, 70, {
      filter: { kind: 'first', search: 'retained' },
      sort: [{ field: 'rule', direction: 'asc' }],
      rowsBefore: 50,
    })
    expect(c.rows.get()).toEqual([])
    expect(c.frame.footer.get()).toMatchObject({
      totalCount: 0,
      totalExact: true,
    })
    expect(h.rules.current.get()).toBe(true)
    expect(h.detail.row.get()).toMatchObject({ kind: 'first', ownRuleCount: 0 })
    expect(c.descriptor()).toEqual(held)
    expect(h.viewports()).toHaveLength(requests)
  })

  it('replaces zero rules with a full reconnect answer while preserving search, sort and the window address', () => {
    const h = setup()
    h.start()
    h.answer([])
    const c = h.rules.controller
    c.setSearch('retained')
    h.reply([], undefined, 0, {
      filter: { kind: 'first', search: 'retained' },
    })
    c.setSort('id')
    h.reply([], undefined, 0, {
      filter: { kind: 'first', search: 'retained' },
      sort: [{ field: 'id', direction: 'desc' }],
    })
    c.setPage(0)
    h.reply([], undefined, 0, {
      filter: { kind: 'first', search: 'retained' },
      sort: [{ field: 'id', direction: 'desc' }],
    })
    expect(c.rows.get()).toEqual([])
    expect(c.frame.footer.get()).toMatchObject({
      totalCount: 0,
      totalExact: true,
    })
    expect(h.rules.current.get()).toBe(true)
    expect(h.detail.row.get()).toMatchObject({ kind: 'first', ownRuleCount: 0 })
    const held = c.descriptor()
    expect(held).toEqual({
      filter: { kind: 'first', search: 'retained' },
      sort: [{ field: 'id', direction: 'desc' }],
      limit: 25,
      anchor: null,
      anchorDirection: 'after',
      pageIndex: 0,
      rendered: ['rule', 'id', 'kind'],
    })
    const requests = h.viewports().length
    h.reopen()
    const subscribe = h.sent
      .filter((frame) => frame.type === 'page_subscribe')
      .at(-1)
    expect(subscribe).toMatchObject({
      page: PAGE,
      params: { kind: 'first' },
    })
    const windows = subscribe?.tableWindows as Record<string, unknown>
    expect(windows[TABLE]).toEqual({
      filter: { kind: 'first', search: 'retained' },
      sort: [{ field: 'id', direction: 'desc' }],
      limit: 25,
      pageIndex: 0,
      rendered: ['rule', 'id', 'kind'],
    })
    h.answer(
      [
        wireRule(2, 'first', 'retained second rule'),
        wireRule(1, 'first', 'retained first rule'),
      ],
      2,
      {
        filter: { kind: 'first', search: 'retained' },
        sort: [{ field: 'id', direction: 'desc' }],
      },
    )
    expect(c.rows.get().map((view) => view.row)).toEqual([
      { id: 2, kind: 'first', rule: 'retained second rule' },
      { id: 1, kind: 'first', rule: 'retained first rule' },
    ])
    expect(c.frame.footer.get()).toMatchObject({
      totalCount: 2,
      totalExact: true,
    })
    expect(h.rules.current.get()).toBe(true)
    expect(h.detail.row.get()).toMatchObject({ kind: 'first', ownRuleCount: 2 })
    expect(c.descriptor()).toEqual(held)
    expect(h.viewports()).toHaveLength(requests)
  })

  it('resets provenance on kind/scope changes, ignores late tracked windows and refuses foreign row windows', () => {
    const h = setup()
    h.start()
    h.answer()
    h.rules.controller.setSearch('old')
    const old = String(h.viewports().at(-1)?.requestId)
    h.kind.set('second')
    expect(h.rules.current.get()).toBe(false)
    expect(h.rules.controller.descriptor()).toBeNull()
    h.pages.subscribe(PAGE, { kind: 'second' })
    h.reply([], old)
    expect(h.rules.current.get()).toBe(false)
    const revision = h.rules.controller.appliedWindowRevision.get()
    h.answer([wireRule(1, 'first')])
    expect(h.rules.current.get()).toBe(false)
    expect(h.rules.controller.appliedWindowRevision.get()).toBe(revision)
    h.answer([])
    expect(h.rules.current.get()).toBe(true)
    expect(h.rules.controller.rows.get()).toEqual([])
    expect(h.rules.controller.descriptor()?.filter.kind).toBe('second')
    h.scopes.openPage(PAGE)
    expect(h.rules.current.get()).toBe(false)
    expect(h.rules.controller.descriptor()).toBeNull()
    h.receive('table_viewport_count', {
      page: PAGE,
      tableKey: TABLE,
      totalCount: 0,
      totalExact: true,
    })
    expect(h.rules.current.get()).toBe(false)
  })

  it.each([true, false])(
    'restores the searched window before a buffered access reply (filter matches: %s)',
    (matching) => {
      vi.useFakeTimers()
      const h = setup()
      h.start()
      h.answer()
      h.kind.set('second')
      h.pages.subscribe(PAGE, { kind: 'second' })
      h.answer([wireRule(2, 'second')])
      h.rules.controller.setSearch('retained')
      h.reply([wireRule(2, 'second', 'retained rule')])
      const held = h.rules.controller.retainWindow()
      expect(held?.opening.filter).toEqual({ kind: 'second' })
      expect(held?.current.filter).toEqual({
        kind: 'second',
        search: 'retained',
      })
      h.pages.awaitPageAnswer()
      h.rules.dispose()
      h.receive('page_response', {
        page: PAGE,
        payload: {
          windows: {
            [TABLE]: {
              filter: matching
                ? { kind: 'second', search: 'retained' }
                : { kind: 'second' },
              rows: [
                wireRule(
                  2,
                  'second',
                  matching ? 'retained rule' : 'wrong result',
                ),
              ],
              totalCount: 1,
              totalExact: true,
              hasRowsBefore: false,
              hasRowsAfter: false,
              firstAnchor: { id: 2 },
              lastAnchor: { id: 2 },
              rowsBefore: 0,
              limit: 25,
              sort: [{ field: 'id', direction: 'asc' }],
            },
          },
        },
      })
      const before = h.viewports().length
      const replacement = createHilosModerationRules(
        { connection: h.connection, scopes: h.scopes },
        h.kind,
      )
      cleanups.push(() => replacement.dispose())
      replacement.start()
      expect(h.viewports()).toHaveLength(before + (matching ? 0 : 1))
      if (!matching) {
        expect(h.viewports().at(-1)).toMatchObject({
          page: PAGE,
          tableKey: TABLE,
          filter: { kind: 'second', search: 'retained' },
          requestId: expect.any(String),
        })
        expect(replacement.current.get()).toBe(false)
        expect(replacement.controller.rows.get()).toEqual([])
        expect(replacement.controller.descriptor()).toBeNull()
        h.reply([wireRule(9, 'foreign')])
        expect(replacement.current.get()).toBe(false)
        expect(replacement.controller.rows.get()).toEqual([])
        h.reply([wireRule(2, 'second', 'retained rule')])
      }
      expect(replacement.current.get()).toBe(true)
      expect(replacement.controller.filter.get()).toEqual({
        kind: 'second',
        search: 'retained',
      })
      expect(replacement.controller.rows.get()[0]?.row?.rule).toBe(
        'retained rule',
      )
      expect(h.viewports()).toHaveLength(before + (matching ? 0 : 1))
      replacement.controller.resetFilters()
      expect(replacement.controller.filter.get()).toEqual({ kind: 'second' })
    },
  )

  it.each(['page', 'kind', 'address'])(
    'does not send a provenance-free corrector for a foreign %s',
    (guard) => {
      vi.useFakeTimers()
      const h = setup()
      if (guard === 'page') h.scopes.openPage(HilosPages.MODERATION)
      if (guard === 'kind') h.kind.set('')
      h.start()
      h.rules.controller.ingestSubscriptionWindow(
        [wireRule(9, 'foreign')],
        1,
        true,
        null,
        null,
        25,
        [{ field: 'id', direction: 'asc' }],
        { kind: 'foreign' },
        [],
      )
      if (guard === 'address') {
        // The legitimate first corrector may run; a forged current address may not.
        h.sent.splice(0)
        const opening = {
          filter: { kind: 'first' },
          sort: null,
          limit: 25,
          anchor: null,
          anchorDirection: 'after' as const,
          pageIndex: null,
        }
        h.rules.controller.restoreWindow({
          opening,
          current: { ...opening, filter: { kind: 'foreign' } },
        })
        h.rules.controller.refresh()
      }
      expect(h.viewports()).toEqual([])
      expect(h.rules.current.get()).toBe(false)
      expect(h.rules.controller.rows.get()).toEqual([])
    },
  )

  it.each(['ingestWindow', 'ingestRefusal'] as const)(
    'refuses %s from its own notification even for an answer it would ignore',
    (input) => {
      const h = setup()
      h.start()
      h.answer([wireRule()], 1)
      const { controller } = h.rules
      const ignored = () =>
        input === 'ingestWindow'
          ? controller.ingestWindow([], 0, true, null, null, 25, null, 'late')
          : controller.ingestRefusal('internal_error', 'late')
      cleanups.push(subscribeSignal(controller.frozenSince, ignored))

      expect(() => controller.ingestFrozen(5)).toThrow(
        `${input} is refused: it was called from inside this table's own notification`,
      )

      ignored()
      expect(controller.rows.get()).toHaveLength(1)
      expect(controller.frame.refusal.get()).toBeNull()
    },
  )

  it('holds the visible rule through two edits in the same delivered slot', () => {
    const h = setup()
    h.start()
    h.answer(
      [
        wireRule(1, 'first', 'Alpha'),
        wireRule(2, 'first', 'Beta'),
        wireRule(3, 'first', 'Gamma'),
      ],
      3,
      { sort: [{ field: 'rule', direction: 'asc' }] },
    )
    const c = h.rules.controller
    expect(c.focusRow('2')?.rule).toBe('Beta')
    const visible = () => c.rows.get().map((view) => view.row?.rule)
    const published: Array<Array<string | undefined>> = []
    cleanups.push(
      subscribeSignal(c.rows, (rows) => {
        published.push(rows.map((view) => view.row?.rule))
      }),
    )
    const entity = h.scopes
      .page()
      ?.entities.signal({ type: HILOS_MODERATION_RULE_SLOT, id: 2 })
    const edit = (rule: string, position?: number) => {
      h.receive('table_viewport_delta', {
        page: PAGE,
        tableKey: TABLE,
        kind: position === undefined ? 'row_updated' : 'row_moved',
        rowKey: '2',
        position,
        row: { rowKey: '2', slots: { rule: { id: 2, rule } } },
      })
    }

    edit('Zulu', 2)
    expect(visible()).toEqual(['Alpha', 'Beta', 'Gamma'])
    expect(c.pendingCount.get()).toBe(1)
    expect(c.rows.get()[1].pending).toBe('move')
    expect(c.focusedRow.get()?.rule).toBe('Zulu')
    expect(entity?.get()?.fields.rule).toBe('Zulu')

    edit('Yankee')
    expect(visible()).toEqual(['Alpha', 'Beta', 'Gamma'])
    expect(c.pendingCount.get()).toBe(1)
    expect(c.rows.get()[1].pending).toBe('move')
    expect(c.focusedRow.get()?.rule).toBe('Yankee')
    expect(entity?.get()?.fields.rule).toBe('Yankee')
    expect(published.length).toBeGreaterThan(0)
    for (const values of published) {
      expect(values).toEqual(['Alpha', 'Beta', 'Gamma'])
    }

    h.receive('table_viewport_delta', {
      page: PAGE,
      tableKey: TABLE,
      kind: 'row_stale',
      rowKey: '2',
      staleSources: [HILOS_MODERATION_RULE_SLOT],
    })
    expect(visible()).toEqual(['Alpha', 'Beta', 'Gamma'])
    expect(c.rows.get()[1].staleSources).toEqual([HILOS_MODERATION_RULE_SLOT])
    expect(c.rows.get()[1].pending).toBe('move')

    c.apply()
    expect(visible()).toEqual(['Alpha', 'Gamma', 'Yankee'])
    expect(c.rows.get()[2].row).toEqual({
      id: 2,
      kind: 'first',
      rule: 'Yankee',
    })
    expect(c.rows.get()[2].pending).toBeNull()
    expect(c.rows.get()[2].staleSources).toEqual([HILOS_MODERATION_RULE_SLOT])
    expect(c.pendingCount.get()).toBe(0)

    edit('Zebra')
    expect(visible()).toEqual(['Alpha', 'Gamma', 'Zebra'])
    expect(c.rows.get()[2].row?.kind).toBe('first')
    expect(c.pendingCount.get()).toBe(0)
  })

  it('clears a returned rule move without publishing an intermediate list value', () => {
    const h = setup()
    h.start()
    h.answer(
      [
        wireRule(1, 'first', 'Alpha'),
        wireRule(2, 'first', 'Beta'),
        wireRule(3, 'first', 'Gamma'),
      ],
      3,
      { sort: [{ field: 'rule', direction: 'asc' }] },
    )
    const c = h.rules.controller
    expect(c.focusRow('2')?.rule).toBe('Beta')
    const published: Array<string | undefined> = []
    cleanups.push(
      subscribeSignal(c.rows, (rows) => published.push(rows[1]?.row?.rule)),
    )
    for (const [rule, position] of [
      ['Zulu', 2],
      ['Beta', 1],
    ] as const) {
      h.receive('table_viewport_delta', {
        page: PAGE,
        tableKey: TABLE,
        kind: 'row_moved',
        rowKey: '2',
        position,
        row: wireRule(2, 'first', rule),
      })
      expect(c.focusedRow.get()?.rule).toBe(rule)
      expect(c.pendingCount.get()).toBe(rule === 'Zulu' ? 1 : 0)
    }

    expect(c.rows.get()[1]).toMatchObject({ pending: null, highlighted: false })
    expect(published.length).toBeGreaterThan(0)
    for (const rule of published) expect(rule).toBe('Beta')
  })

  it.each(['edit', 'create'] as const)(
    'places an own %s beside a rule whose position has returned but whose fields still wait',
    (action) => {
      const h = setup()
      h.start()
      h.answer(
        [
          wireRule(1, 'first', 'Alpha'),
          wireRule(2, 'first', 'Beta'),
          wireRule(3, 'first', 'Gamma'),
        ],
        3,
        { sort: [{ field: 'rule', direction: 'asc' }] },
      )
      const c = h.rules.controller
      for (const [rule, position] of [
        ['Zulu', 2],
        ['Bravo', 1],
      ] as const) {
        h.receive('table_viewport_delta', {
          page: PAGE,
          tableKey: TABLE,
          kind: 'row_moved',
          rowKey: '2',
          position,
          row: wireRule(2, 'first', rule),
        })
      }
      const occurrence = c.rows.get()[1]?.occurrence
      const visible = () =>
        c.rows.get().map((view) => [view.row?.rule, view.pending])
      expect(visible()).toEqual([
        ['Alpha', null],
        ['Beta', 'move'],
        ['Gamma', null],
      ])

      if (action === 'edit') {
        h.receive('table_viewport_delta', {
          page: PAGE,
          tableKey: TABLE,
          kind: 'row_moved',
          rowKey: '3',
          position: 1,
          own: true,
          row: wireRule(3, 'first', 'Baker'),
        })
      } else {
        h.receive('table_viewport_own_create', {
          page: PAGE,
          tableKey: TABLE,
          row: wireRule(4, 'first', 'Baker'),
          position: 1,
          totalCount: 4,
          totalExact: true,
          pageCount: 1,
          firstAnchor: { rule: 'Alpha', id: 1 },
          lastAnchor: { rule: 'Gamma', id: 3 },
          requestId: null,
        })
      }

      expect(visible()).toEqual([
        ['Alpha', null],
        ['Baker', null],
        ['Beta', 'move'],
        ...(action === 'create' ? [['Gamma', null]] : []),
      ])
      expect(c.rows.get()[2]?.occurrence).toBe(occurrence)
      expect(c.pendingCount.get()).toBe(1)
    },
  )

  it.each(['edit', 'create'] as const)(
    'uses a returned rule as an anchor for an own %s while another rule crosses the anchors',
    (action) => {
      const h = setup()
      h.start()
      h.answer(
        [
          wireRule(1, 'first', 'Alpha'),
          wireRule(2, 'first', 'Beta'),
          wireRule(3, 'first', 'Gamma'),
          wireRule(4, 'first', 'Omega'),
        ],
        4,
        { sort: [{ field: 'rule', direction: 'asc' }] },
      )
      const c = h.rules.controller
      const [alpha, beta] = c.rows.get()
      for (const [id, rule, position] of [
        [2, 'Zulu', 3],
        [2, 'Bravo', 1],
        [1, 'Yankee', 3],
      ] as const) {
        h.receive('table_viewport_delta', {
          page: PAGE,
          tableKey: TABLE,
          kind: 'row_moved',
          rowKey: String(id),
          position,
          row: wireRule(id, 'first', rule),
        })
      }

      if (action === 'edit') {
        h.receive('table_viewport_delta', {
          page: PAGE,
          tableKey: TABLE,
          kind: 'row_moved',
          rowKey: '3',
          position: 0,
          own: true,
          row: wireRule(3, 'first', 'Baker'),
        })
      } else {
        h.receive('table_viewport_own_create', {
          page: PAGE,
          tableKey: TABLE,
          row: wireRule(5, 'first', 'Baker'),
          position: 0,
          totalCount: 5,
          totalExact: true,
          pageCount: 1,
          firstAnchor: { rule: 'Baker', id: 5 },
          lastAnchor: { rule: 'Yankee', id: 1 },
          requestId: null,
        })
      }

      const shown = c.rows.get()
      expect(shown.map((view) => [view.row?.rule, view.pending])).toEqual([
        ['Alpha', 'move'],
        ['Baker', null],
        ['Beta', 'move'],
        ...(action === 'create' ? [['Gamma', null]] : []),
        ['Omega', null],
      ])
      expect(shown[0]?.occurrence).toBe(alpha?.occurrence)
      expect(shown[2]?.occurrence).toBe(beta?.occurrence)
      expect(c.pendingCount.get()).toBe(2)
      c.apply()
      expect(c.rows.get().map((view) => view.row?.rule)).toEqual([
        'Baker',
        'Bravo',
        ...(action === 'create' ? ['Gamma'] : []),
        'Omega',
        'Yankee',
      ])
      expect(c.pendingCount.get()).toBe(0)
    },
  )

  it.each(['none', 'changed', 'returned'] as const)(
    'publishes the held rule until an own create evicts it (other move: %s)',
    (otherMove) => {
      const h = setup()
      h.start()
      h.answer(
        [
          wireRule(1, 'first', 'Alpha'),
          wireRule(2, 'first', 'Beta'),
          wireRule(3, 'first', 'Gamma'),
        ],
        3,
        { sort: [{ field: 'rule', direction: 'asc' }], limit: 3 },
      )
      const c = h.rules.controller
      const read = (rows = c.rows.get()) => ({
        rules: rows.map((view) => view.row?.rule),
        pending: rows.map((view) => view.pending),
        count: c.pendingCount.get(),
        live: c.live.get().top,
      })
      const published: ReturnType<typeof read>[] = []
      cleanups.push(
        subscribeSignal(c.rows, (rows) => published.push(read(rows))),
      )
      h.receive('table_viewport_delta', {
        page: PAGE,
        tableKey: TABLE,
        kind: 'row_moved',
        rowKey: '1',
        position: 2,
        row: wireRule(1, 'first', 'Zulu'),
      })
      expect(c.rows.get()[0]).toMatchObject({
        row: { rule: 'Alpha' },
        pending: 'move',
      })
      if (otherMove !== 'none') {
        for (const [rule, position] of [
          ['Holly', 1],
          [otherMove === 'returned' ? 'Beta' : 'Bravo', 0],
        ] as const) {
          h.receive('table_viewport_delta', {
            page: PAGE,
            tableKey: TABLE,
            kind: 'row_moved',
            rowKey: '2',
            position,
            row: wireRule(2, 'first', rule),
          })
        }
        expect(c.rows.get()[1]?.pending).toBe('move')
      }

      h.receive('table_viewport_own_create', {
        page: PAGE,
        tableKey: TABLE,
        row: wireRule(4, 'first', 'Aachen'),
        position: 0,
        totalCount: 4,
        totalExact: true,
        pageCount: 2,
        firstAnchor: { rule: 'Aachen', id: 4 },
        lastAnchor: { rule: 'Gamma', id: 3 },
        requestId: null,
      })

      const final = {
        rules: ['Aachen', 'Beta', 'Gamma'],
        pending: [null, otherMove === 'changed' ? 'move' : null, null],
        count: otherMove === 'changed' ? 1 : 0,
        live: otherMove === 'changed' ? 'pending' : null,
      }
      expect(read()).toEqual(final)
      const firstEvicted = published.findIndex(
        ({ rules }) => rules[0] === 'Aachen',
      )
      expect(firstEvicted).toBeGreaterThan(0)
      for (const { rules } of published.slice(0, firstEvicted)) {
        expect(rules).toEqual(['Alpha', 'Beta', 'Gamma'])
      }
      for (const snapshot of published.slice(firstEvicted)) {
        expect(snapshot).toEqual(final)
      }
      for (const { pending, count, live } of published) {
        expect(count).toBe(pending.filter((kind) => kind !== null).length)
        expect(live).toBe(count > 0 ? 'pending' : null)
      }
    },
  )

  it('keeps the returned rule visible when a focused edit takes it out of the filter', () => {
    const h = setup()
    h.start()
    h.answer()
    const c = h.rules.controller
    c.setSearch('target')
    h.reply(
      [
        wireRule(1, 'first', 'Alpha target'),
        wireRule(2, 'first', 'Beta target'),
        wireRule(3, 'first', 'Gamma target'),
      ],
      undefined,
      3,
      {
        filter: { kind: 'first', search: 'target' },
        sort: [{ field: 'rule', direction: 'asc' }],
      },
    )
    expect(c.focusRow('2')?.rule).toBe('Beta target')
    const occurrence = c.rows.get()[1]?.occurrence
    const entity = h.scopes
      .page()
      ?.entities.signal({ type: HILOS_MODERATION_RULE_SLOT, id: 2 })
    const published: Array<Array<string | undefined>> = []
    cleanups.push(
      subscribeSignal(c.rows, (rows) =>
        published.push(rows.map((view) => view.row?.rule)),
      ),
    )
    for (const [rule, position] of [
      ['Zulu target', 2],
      ['Beta target', 1],
    ] as const) {
      h.receive('table_viewport_delta', {
        page: PAGE,
        tableKey: TABLE,
        kind: 'row_moved',
        rowKey: '2',
        position,
        row: wireRule(2, 'first', rule),
      })
    }
    expect(c.pendingCount.get()).toBe(0)

    const leave = (rule: string) =>
      h.receive('table_viewport_delta', {
        page: PAGE,
        tableKey: TABLE,
        kind: 'row_removed',
        rowKey: '2',
        reason: 'left_set',
        row: wireRule(2, 'first', rule),
      })
    leave('Different')

    expect(c.focusedRow.get()?.rule).toBe('Different')
    expect(entity?.get()?.fields.rule).toBe('Different')
    expect(c.rows.get()[1]).toMatchObject({
      occurrence,
      row: { rule: 'Beta target' },
      pending: 'remove',
      removal: 'left_set',
    })
    expect(c.pendingCount.get()).toBe(1)
    expect(published.length).toBeGreaterThan(0)
    for (const rules of published) {
      expect(rules).toEqual(['Alpha target', 'Beta target', 'Gamma target'])
    }

    c.apply()
    leave('Still different')
    expect(c.rows.get().map((view) => view.row?.rule)).toEqual([
      'Alpha target',
      undefined,
      'Gamma target',
    ])
    expect(c.rows.get()[1]).toMatchObject({
      occurrence,
      row: null,
      pending: null,
      placeholder: true,
      removal: 'left_set',
    })
    expect(c.pendingCount.get()).toBe(0)
    expect(c.focusedRow.get()?.rule).toBe('Still different')
    expect(entity?.get()?.fields.rule).toBe('Still different')
    expect(published.flat()).not.toContain('Different')
  })

  it('keeps the displayed rule when a pending move becomes a deletion', () => {
    const h = setup()
    h.start()
    h.answer(
      [
        wireRule(1, 'first', 'Alpha'),
        wireRule(2, 'first', 'Beta'),
        wireRule(3, 'first', 'Gamma'),
      ],
      3,
      { sort: [{ field: 'rule', direction: 'asc' }] },
    )
    const c = h.rules.controller
    expect(c.focusRow('2')?.rule).toBe('Beta')
    const occurrence = c.rows.get()[1].occurrence
    const entity = h.scopes
      .page()
      ?.entities.signal({ type: HILOS_MODERATION_RULE_SLOT, id: 2 })
    h.receive('table_viewport_delta', {
      page: PAGE,
      tableKey: TABLE,
      kind: 'row_moved',
      rowKey: '2',
      position: 2,
      row: wireRule(2, 'first', 'Zulu'),
    })
    h.receive('table_viewport_delta', {
      page: PAGE,
      tableKey: TABLE,
      kind: 'row_updated',
      rowKey: '2',
      row: wireRule(2, 'first', 'Yankee'),
    })
    expect(c.rows.get()[1]).toMatchObject({
      occurrence,
      row: { id: 2, kind: 'first', rule: 'Beta' },
      pending: 'move',
    })
    expect(c.focusedRow.get()?.rule).toBe('Yankee')
    expect(entity?.get()?.fields.rule).toBe('Yankee')

    const published: Array<string | undefined> = []
    cleanups.push(
      subscribeSignal(c.rows, (rows) => published.push(rows[1]?.row?.rule)),
    )
    h.receive('table_viewport_delta', {
      page: PAGE,
      tableKey: TABLE,
      kind: 'row_removed',
      rowKey: '2',
      reason: 'deleted',
    })

    expect(c.rows.get().map((view) => view.row?.rule)).toEqual([
      'Alpha',
      'Beta',
      'Gamma',
    ])
    expect(c.rows.get()[1]).toMatchObject({
      occurrence,
      pending: 'remove',
      removal: 'deleted',
    })
    expect(c.pendingCount.get()).toBe(1)
    expect(c.focusedRow.get()).toBeUndefined()
    expect(entity?.get()?.fields.rule).toBe('Yankee')
    expect(published.length).toBeGreaterThan(0)
    for (const rule of published) expect(rule).toBe('Beta')

    c.apply()

    expect(c.rows.get().map((view) => view.row?.rule)).toEqual([
      'Alpha',
      undefined,
      'Gamma',
    ])
    expect(c.rows.get()[1]).toMatchObject({
      occurrence,
      row: null,
      pending: null,
      placeholder: true,
      removal: 'deleted',
    })
    expect(c.pendingCount.get()).toBe(0)
    expect(entity?.get()?.fields.rule).toBe('Yankee')
    expect(published).not.toContain('Yankee')
  })

  it('retains the controller Apply, append and count semantics with live values', () => {
    const h = setup()
    h.start()
    h.answer()
    const c = h.rules.controller
    h.receive('table_viewport_delta', {
      page: PAGE,
      tableKey: TABLE,
      kind: 'row_updated',
      rowKey: '1',
      row: wireRule(1, 'first', 'Updated'),
    })
    expect(c.rows.get()[0].row?.rule).toBe('Updated')
    expect(c.pendingCount.get()).toBe(0)
    h.receive('table_viewport_delta', {
      page: PAGE,
      tableKey: TABLE,
      kind: 'row_moved',
      rowKey: '1',
      position: 0,
      row: wireRule(1, 'first', 'Moved'),
    })
    expect(c.rows.get()[0].pending).toBe('move')
    expect(c.rows.get()[0].row?.rule).toBe('Updated')
    c.apply()
    expect(c.pendingCount.get()).toBe(0)
    expect(c.rows.get()[0].row?.rule).toBe('Moved')
    h.receive('table_viewport_append', {
      page: PAGE,
      tableKey: TABLE,
      row: wireRule(2),
      totalCount: 2,
      totalExact: true,
      firstAnchor: { id: 1 },
      lastAnchor: { id: 2 },
    })
    expect(c.rows.get().map((view) => view.row?.id)).toEqual([1, 2])
    h.receive('table_viewport_count', {
      page: PAGE,
      tableKey: TABLE,
      totalCount: 0,
      totalExact: true,
    })
    expect(c.rows.get()).toHaveLength(2)
    h.receive('table_viewport_delta', {
      page: PAGE,
      tableKey: TABLE,
      kind: 'row_removed',
      rowKey: '1',
      reason: 'deleted',
    })
    expect(c.rows.get()[0].pending).toBe('remove')
    c.apply()
    expect(c.rows.get()[0].placeholder).toBe(true)
    expect(h.rules.current.get()).toBe(true)
  })

  it('follows normalized rule values outside the window and releases focus on close', () => {
    const h = setup()
    h.start()
    h.answer()
    const remove = createHilosModerationRuleDelete(
      { ...h, actions: new ActionLifecycle(h.connection) },
      h.detail.row,
      h.rules,
    )
    cleanups.push(remove.dispose)
    remove.start()
    remove.open('1')
    expect(remove.target.get()).toEqual({
      id: 1,
      kind: 'first',
      title: 'Title first',
      expectedRule: 'Rule 1',
    })
    expect(h.sent.at(-1)).toEqual({
      type: 'table_row_focus',
      page: PAGE,
      tableKey: TABLE,
      rowKey: '1',
    })
    h.receive('table_viewport_delta', {
      page: PAGE,
      tableKey: TABLE,
      kind: 'row_removed',
      rowKey: '1',
      reason: 'left_set',
      row: wireRule(1, 'first', 'Changed outside'),
    })
    expect(remove.notice.get()?.kind).toBe('conflict')
    expect(remove.target.get()?.expectedRule).toBe('Rule 1')
    expect(remove.canSubmit.get()).toBe(false)
    expect(h.rules.controller.rows.get()[0].pending).toBe('remove')
    h.rules.controller.apply()
    expect(h.rules.controller.rows.get()[0].placeholder).toBe(true)
    expect(h.rules.controller.focusedRow.get()?.rule).toBe('Changed outside')
    h.receive('table_viewport_delta', {
      page: PAGE,
      tableKey: TABLE,
      kind: 'row_removed',
      rowKey: '1',
      reason: 'deleted',
    })
    expect(remove.notice.get()?.kind).toBe('deleted')
    expect(remove.openState.get()).toBe(true)
    remove.close()
    expect(h.rules.controller.focusedRow.get()).toBeUndefined()
  })

  it('wires Edit to normalized focused rows and shares one actions column with Delete', () => {
    const h = setup()
    h.start()
    h.answer()
    const edit = createHilosModerationRuleEdit(
      { ...h, actions: new ActionLifecycle(h.connection) },
      h.detail.row,
      h.rules,
    )
    cleanups.push(edit.dispose)
    edit.start()
    const columns = h.rules.controller.frame.columns.get()
    expect(columns.filter((column) => column.key === 'actions')).toEqual([
      {
        key: 'actions',
        label: '',
        reads: ['id', 'kind', 'rule'],
        headerClass: 'text-end',
        cellClass: 'text-end text-nowrap',
      },
    ])
    expect(edit.open('1')).toBe(true)
    expect(h.sent.at(-1)).toEqual({
      type: 'table_row_focus',
      page: PAGE,
      tableKey: TABLE,
      rowKey: '1',
    })
    h.receive('table_viewport_delta', {
      page: PAGE,
      tableKey: TABLE,
      kind: 'row_removed',
      rowKey: '1',
      reason: 'left_set',
      row: wireRule(1, 'first', '  Raw outside\n'),
    })
    h.rules.controller.apply()
    expect(h.rules.controller.rows.get()[0].placeholder).toBe(true)
    expect(h.rules.current.get()).toBe(true)
    expect(edit.form.get()).toEqual({ rule: '  Raw outside\n' })
    expect(edit.notice.get()?.kind).toBe('updated')
    expect(edit.state.get().gone).toBe(false)
    edit.close()
    expect(h.sent.at(-1)).toMatchObject({ type: 'table_row_focus', rowKey: '' })
    expect(h.rules.controller.focusedRow.get()).toBeUndefined()
  })

  it.each([true, false])(
    'applies an own deletion immediately (%s) and gates a foreign deletion',
    (own) => {
      const h = setup()
      h.start()
      h.answer()
      const c = h.rules.controller
      c.focusRow('1')
      h.receive('table_viewport_delta', {
        page: PAGE,
        tableKey: TABLE,
        kind: 'row_removed',
        rowKey: '1',
        reason: 'deleted',
        own,
      })
      expect(c.focusedRow.get()).toBeUndefined()
      expect(c.pendingCount.get()).toBe(own ? 0 : 1)
      expect(c.rows.get()[0].placeholder).toBe(own)
      if (!own) c.apply()
      expect(c.rows.get()[0].placeholder).toBe(true)
      expect(h.rules.current.get()).toBe(true)
      expect(h.viewports()).toEqual([])
    },
  )

  it('keeps refusals and freeze distinct from an empty success, including cold refusal', () => {
    const h = setup()
    h.start()
    h.receive('page_response', {
      page: PAGE,
      payload: {
        refusedWindows: { [TABLE]: { errorCode: 'source_unavailable' } },
      },
    })
    expect(h.rules.current.get()).toBe(true)
    expect(h.rules.controller.frame.body.get()).toBe('unavailable')
    h.answer([])
    expect(h.rules.controller.frame.body.get()).toBe('empty')
    h.receive('table_viewport_frozen', {
      page: PAGE,
      tableKey: TABLE,
      since: 1000,
    })
    expect(h.rules.controller.frozenSince.get()).toBe(1000)
    h.answer()
    expect(h.rules.controller.frozenSince.get()).toBeNull()
    h.receive('table_window_refused', {
      page: HilosPages.MODERATION_KIND,
      tableKey: TABLE,
      errorCode: 'unavailable',
    })
    expect(h.rules.controller.frame.body.get()).toBe('rows')
  })

  it('releases both bindings before departure and an old disposer preserves the replacement', () => {
    const h = setup()
    h.start()
    h.answer()
    const c = h.rules.controller
    const ingest = vi.spyOn(c, 'ingestCount')
    h.pages.subscribe(HilosPages.MODERATION_KIND, { kind: 'first' })
    expect(h.connection.tableWindowDescriptors()).toEqual({})
    expect(h.rules.current.get()).toBe(false)
    expect(
      h.sent.filter((frame) => frame.type === 'page_subscribe').at(-1),
    ).not.toHaveProperty('tableWindows')
    h.pages.subscribe(PAGE, { kind: 'first' })
    const replacement = createHilosModerationRules(h, h.kind)
    cleanups.push(replacement.dispose)
    replacement.start()
    h.answer()
    h.rules.dispose()
    expect(h.connection.tableWindowDescriptors()[TABLE]).toEqual(
      replacement.controller.descriptor(),
    )
    h.receive('table_viewport_count', {
      page: PAGE,
      tableKey: TABLE,
      totalCount: 5,
      totalExact: true,
    })
    expect(ingest).not.toHaveBeenCalled()
    expect(c.rows.get()).toEqual([])
  })
})
