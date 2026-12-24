// @vitest-environment happy-dom

import { act } from 'react'
import { createRoot, type Root } from 'react-dom/client'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import {
  SIGNAL_TYPE_PAGE_RESPONSE,
  USER_ENTITY_TYPE,
  bindAdminAccess,
  bindPageScope,
  createHilosRouter,
  ingest,
  type HilosConnection,
} from '@hilos/core/base'
import { HilosRouterContext } from '@hilos/react/base'

import { connection } from '../../../src/bootstrap/connection.js'
import { scopes } from '../../../src/bootstrap/session.js'
import { PAGE_ADMIN_WAREHOUSES } from '../../../src/pages/keys.js'
import { router as routes } from '../../../src/pages/routes.js'
import AdminWarehouses from '../../../src/views/AdminWarehouses/AdminWarehouses.js'
import { createWarehousesTable } from '../../../src/views/AdminWarehouses/adminWarehousesPage.js'
import { type WarehouseRow } from '../../../src/views/AdminWarehouses/types/tables/WarehouseRow.js'
import {
  WAREHOUSE_STOCK_REASON,
  createWarehouseDelete,
} from '../../../src/views/AdminWarehouses/warehouseDelete.js'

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

const stockedWarehouse: WarehouseRow = {
  id: 1,
  name: 'Kyiv · Podil',
  address: 'Kyiv, 7 Kostiantynivska St',
  productCount: 19,
  unitCount: 38,
}

const emptyWarehouse: WarehouseRow = {
  id: 2,
  name: 'Lviv · Center',
  address: 'Lviv, 1 Rynok Sq',
  productCount: 0,
  unitCount: 0,
}

let root: Root | undefined
const release: Array<() => void> = []

beforeEach(() => {
  vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', true)
  wire.connection.sendAction.mockClear()
})

afterEach(async () => {
  await act(async () => {
    root?.unmount()
  })
  root = undefined
  for (const stop of release.splice(0).reverse()) stop()
  scopes.dropPage()
  document.body.replaceChildren()
  vi.unstubAllGlobals()
})

async function mountPage(
  rows: WarehouseRow[] = [stockedWarehouse, emptyWarehouse],
) {
  ingest(
    scopes.session,
    {
      data: { adminViewMode: true },
      entities: { currentUser: { id: 1, admin: true } },
    },
    { entityTypes: { currentUser: USER_ENTITY_TYPE } },
  )
  release.push(bindAdminAccess(scopes))

  const pages = bindPageScope(connection, scopes)
  const router = createHilosRouter(routes, pages, {
    pathname: () => routes.path(PAGE_ADMIN_WAREHOUSES)!,
    pushState: () => {},
    replaceState: () => {},
    onPopState: () => () => {},
  })
  router.start()
  release.push(() => router.stop())
  pages.releaseOnSession()

  const mounted = createRoot(
    document.body.appendChild(document.createElement('div')),
  )
  root = mounted
  await act(async () => {
    mounted.render(
      <HilosRouterContext.Provider value={router}>
        <AdminWarehouses />
      </HilosRouterContext.Provider>,
    )
  })

  await act(async () => {
    wire.emit('projectSignal', {
      type: SIGNAL_TYPE_PAGE_RESPONSE,
      data: {
        page: PAGE_ADMIN_WAREHOUSES,
        payload: {
          windows: {
            warehouses: {
              rows: rows.map((row) => ({
                rowKey: row.id,
                slots: { warehouse: row },
              })),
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
  })
}

async function emitWarehouseUpdated(row: WarehouseRow) {
  await act(async () => {
    wire.emit('tableViewportDelta', {
      data: {
        page: PAGE_ADMIN_WAREHOUSES,
        tableKey: 'warehouses',
        kind: 'row_updated',
        rowKey: String(row.id),
        row: {
          rowKey: row.id,
          slots: { warehouse: row },
        },
      },
    })
  })
}

async function emitWarehouseRemoved(id: number) {
  await act(async () => {
    wire.emit('tableViewportDelta', {
      data: {
        page: PAGE_ADMIN_WAREHOUSES,
        tableKey: 'warehouses',
        kind: 'row_removed',
        rowKey: String(id),
        reason: 'deleted',
      },
    })
  })
}

async function openEmptyWarehouseDelete() {
  const emptyBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-open"][aria-label="Delete · Lviv · Center"]',
  )
  await act(async () => {
    emptyBtn?.click()
  })
}

it('disables delete for stocked warehouse with reason description, and enables it for empty warehouse', async () => {
  await mountPage()

  const stockedBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-open"][aria-label="Delete · Kyiv · Podil"]',
  )
  expect(stockedBtn).not.toBeNull()
  expect(stockedBtn?.disabled).toBe(true)
  expect(stockedBtn?.getAttribute('aria-label')).toBe('Delete · Kyiv · Podil')
  const stockedDescId = stockedBtn?.getAttribute('aria-describedby')
  expect(stockedDescId).toBeTruthy()
  const stockedDescEl = document.getElementById(stockedDescId!)
  expect(stockedDescEl?.textContent).toBe(WAREHOUSE_STOCK_REASON)

  const emptyBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-open"][aria-label="Delete · Lviv · Center"]',
  )
  expect(emptyBtn).not.toBeNull()
  expect(emptyBtn?.disabled).toBe(false)
  expect(emptyBtn?.getAttribute('aria-label')).toBe('Delete · Lviv · Center')
  expect(emptyBtn?.getAttribute('aria-describedby')).toBeNull()
})

it('opens delete confirmation with the warehouse name, reserves notice space, and sends warehouse_delete on confirm', async () => {
  await mountPage()
  await openEmptyWarehouseDelete()

  const modal = document.querySelector('[role="dialog"]')
  expect(modal).not.toBeNull()
  expect(modal?.textContent).toContain('Delete warehouse?')
  expect(modal?.textContent).toContain('Permanently delete Lviv · Center?')
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone-slot"]'),
  ).not.toBeNull()
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone-idle"]'),
  ).not.toBeNull()
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone"]'),
  ).toBeNull()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-confirm"]',
  )
  expect(confirmBtn).not.toBeNull()
  expect(confirmBtn?.disabled).toBe(false)
  await act(async () => {
    confirmBtn?.click()
  })

  expect(wire.connection.sendAction).toHaveBeenCalledWith(
    'warehouse_delete',
    { id: emptyWarehouse.id },
    expect.any(String),
  )

  const [action, , requestId] = wire.connection.sendAction.mock.calls.at(-1)!
  await act(async () => {
    wire.emit('actionSuccess', { action, requestId })
  })
  expect(document.querySelector('[role="dialog"]')).toBeNull()
})

it('disables confirmation when stock arrives and re-enables it when stock drops back to zero', async () => {
  await mountPage()
  await openEmptyWarehouseDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-confirm"]',
  )
  const cancelBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-cancel"]',
  )
  expect(confirmBtn).not.toBeNull()
  expect(cancelBtn).not.toBeNull()

  await act(async () => {
    confirmBtn?.focus()
  })
  expect(document.activeElement).toBe(confirmBtn)

  await emitWarehouseUpdated({
    ...emptyWarehouse,
    productCount: 5,
    unitCount: 10,
  })

  expect(confirmBtn?.disabled).toBe(true)
  expect(confirmBtn?.getAttribute('aria-disabled')).toBe('true')
  const descId = confirmBtn?.getAttribute('aria-describedby')
  expect(descId).toBe('admin-warehouses-delete-stock-reason')
  const descEl = document.getElementById(descId!)
  expect(descEl?.textContent).toBe(WAREHOUSE_STOCK_REASON)
  expect(descEl?.getAttribute('aria-hidden')).toBe('false')
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone"]'),
  ).toBeNull()
  expect(document.activeElement).toBe(cancelBtn)

  wire.connection.sendAction.mockClear()
  await act(async () => {
    confirmBtn?.click()
  })
  expect(wire.connection.sendAction).not.toHaveBeenCalled()

  await emitWarehouseUpdated({
    ...emptyWarehouse,
    productCount: 0,
    unitCount: 0,
  })

  expect(confirmBtn?.disabled).toBe(false)
  expect(confirmBtn?.getAttribute('aria-disabled')).toBeNull()
  expect(confirmBtn?.getAttribute('aria-describedby')).toBeNull()
  expect(descEl?.getAttribute('aria-hidden')).toBe('true')
})

it('disables confirmation, moves focus to Cancel, and keeps deleted notice sticky when row is removed elsewhere', async () => {
  await mountPage()
  await openEmptyWarehouseDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-confirm"]',
  )
  const cancelBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-cancel"]',
  )
  expect(confirmBtn).not.toBeNull()
  expect(cancelBtn).not.toBeNull()

  await act(async () => {
    confirmBtn?.focus()
  })
  expect(document.activeElement).toBe(confirmBtn)

  await emitWarehouseRemoved(emptyWarehouse.id)

  const goneEl = document.querySelector(
    '[data-id="admin-warehouses-delete-gone"]',
  )
  expect(goneEl).not.toBeNull()
  expect(goneEl?.textContent).toBe('This warehouse no longer exists.')
  expect(confirmBtn?.disabled).toBe(true)
  expect(confirmBtn?.getAttribute('aria-disabled')).toBe('true')
  expect(confirmBtn?.textContent).toBe('Delete warehouse')
  expect(confirmBtn?.getAttribute('aria-describedby')).toBe(
    'admin-warehouses-delete-gone',
  )
  expect(cancelBtn?.disabled).toBe(false)
  expect(document.activeElement).toBe(cancelBtn)

  wire.connection.sendAction.mockClear()
  await act(async () => {
    confirmBtn?.click()
  })
  expect(wire.connection.sendAction).not.toHaveBeenCalled()

  // Even if the row returns under the same key, this opening stays disabled.
  await emitWarehouseUpdated(emptyWarehouse)
  expect(confirmBtn?.disabled).toBe(true)
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone"]')
      ?.textContent,
  ).toBe('This warehouse no longer exists.')
})

it('keeps opening snapshot on rename, latches conflict notice, and lets deleted outrank conflict', async () => {
  await mountPage()
  await openEmptyWarehouseDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-confirm"]',
  )
  const cancelBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-cancel"]',
  )
  await act(async () => {
    confirmBtn?.focus()
  })
  expect(document.activeElement).toBe(confirmBtn)

  // Renaming while stock is also present hides stock reason and shows conflict.
  await emitWarehouseUpdated({
    ...emptyWarehouse,
    name: 'Lviv · West',
    productCount: 3,
    unitCount: 6,
  })

  const modal = document.querySelector('[role="dialog"]')
  expect(modal?.textContent).toContain('Permanently delete Lviv · Center?')
  expect(modal?.textContent).not.toContain('Lviv · West')
  const noticeEl = document.querySelector(
    '[data-id="admin-warehouses-delete-gone"]',
  )
  expect(noticeEl?.textContent).toBe(
    'This warehouse changed. Close this window and confirm again.',
  )
  expect(
    document
      .getElementById('admin-warehouses-delete-stock-reason')
      ?.getAttribute('aria-hidden'),
  ).toBe('true')
  expect(confirmBtn?.disabled).toBe(true)
  expect(confirmBtn?.getAttribute('aria-disabled')).toBe('true')
  expect(confirmBtn?.textContent).toBe('Delete warehouse')
  expect(confirmBtn?.getAttribute('aria-describedby')).toBe(
    'admin-warehouses-delete-gone',
  )
  expect(document.activeElement).toBe(cancelBtn)

  wire.connection.sendAction.mockClear()
  await act(async () => {
    confirmBtn?.click()
  })
  expect(wire.connection.sendAction).not.toHaveBeenCalled()

  // Restoring the original name does not revive the button in this opening.
  await emitWarehouseUpdated(emptyWarehouse)
  expect(confirmBtn?.disabled).toBe(true)
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone"]')
      ?.textContent,
  ).toBe('This warehouse changed. Close this window and confirm again.')

  // Deletion outranks conflict.
  await emitWarehouseRemoved(emptyWarehouse.id)
  expect(confirmBtn?.disabled).toBe(true)
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone"]')
      ?.textContent,
  ).toBe('This warehouse no longer exists.')
})

it('does not disable confirmation when only address changes', async () => {
  await mountPage()
  await openEmptyWarehouseDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-confirm"]',
  )
  await emitWarehouseUpdated({
    ...emptyWarehouse,
    address: 'Lviv, 10 Svobody Ave',
  })

  expect(confirmBtn?.disabled).toBe(false)
  expect(confirmBtn?.getAttribute('aria-disabled')).toBeNull()
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone"]'),
  ).toBeNull()
})

it('holds snapshot through own deletion echo in flight and closes only on success', async () => {
  await mountPage()
  await openEmptyWarehouseDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-confirm"]',
  )
  const cancelBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-cancel"]',
  )
  await act(async () => {
    confirmBtn?.focus()
    confirmBtn?.click()
  })

  expect(wire.connection.sendAction).toHaveBeenCalledTimes(1)
  const [action, , requestId] = wire.connection.sendAction.mock.calls[0]!
  expect(confirmBtn?.disabled).toBe(false)
  expect(confirmBtn?.getAttribute('aria-busy')).toBe('true')
  expect(cancelBtn?.disabled).toBe(true)
  expect(document.activeElement).toBe(confirmBtn)

  // Own deletion echo arrives before actionSuccess.
  await emitWarehouseRemoved(emptyWarehouse.id)

  const modal = document.querySelector('[role="dialog"]')
  expect(modal).not.toBeNull()
  expect(modal?.textContent).toContain('Permanently delete Lviv · Center?')
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone"]'),
  ).toBeNull()
  expect(confirmBtn?.disabled).toBe(false)
  expect(confirmBtn?.getAttribute('aria-busy')).toBe('true')
  expect(document.activeElement).toBe(confirmBtn)

  await act(async () => {
    wire.emit('actionSuccess', { action, requestId })
  })
  expect(document.querySelector('[role="dialog"]')).toBeNull()
})

it('shows server refusal, allows retry after failure, and resets notice on reopen', async () => {
  await mountPage()
  await openEmptyWarehouseDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-confirm"]',
  )
  await act(async () => {
    confirmBtn?.click()
  })
  const [action, , requestId] = wire.connection.sendAction.mock.calls[0]!

  await act(async () => {
    wire.emit('actionError', {
      action,
      requestId,
      reason: 'Warehouse has pending shipments.',
    })
  })

  const modal = document.querySelector('[role="dialog"]')
  expect(modal).not.toBeNull()
  expect(modal?.textContent).toContain('Warehouse has pending shipments.')
  expect(confirmBtn?.disabled).toBe(false)

  // Retry succeeds.
  await act(async () => {
    confirmBtn?.click()
  })
  expect(wire.connection.sendAction).toHaveBeenCalledTimes(2)
  const [retryAction, , retryRequestId] =
    wire.connection.sendAction.mock.calls[1]!
  await act(async () => {
    wire.emit('actionSuccess', {
      action: retryAction,
      requestId: retryRequestId,
    })
  })
  expect(document.querySelector('[role="dialog"]')).toBeNull()

  // Reopen after a conflict notice clears the previous notice.
  await openEmptyWarehouseDelete()
  await emitWarehouseUpdated({ ...emptyWarehouse, name: 'Lviv · West' })
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone"]')
      ?.textContent,
  ).toBe('This warehouse changed. Close this window and confirm again.')

  const cancelBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-cancel"]',
  )
  await act(async () => {
    cancelBtn?.click()
  })
  expect(document.querySelector('[role="dialog"]')).toBeNull()

  const reopenedBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-open"][aria-label="Delete · Lviv · West"]',
  )
  await act(async () => {
    reopenedBtn?.click()
  })
  const reopenedModal = document.querySelector('[role="dialog"]')
  expect(reopenedModal?.textContent).toContain(
    'Permanently delete Lviv · West?',
  )
  expect(
    document.querySelector('[data-id="admin-warehouses-delete-gone"]'),
  ).toBeNull()
  const reopenedConfirm = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-confirm"]',
  )
  expect(reopenedConfirm?.disabled).toBe(false)
})

it('has no delete button or delete confirmation modal inside Edit warehouse', async () => {
  await mountPage()

  const editBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-edit-open"][aria-label="Edit · Lviv · Center"]',
  )
  await act(async () => {
    editBtn?.click()
  })

  const editModal = document.querySelector('[data-id="admin-warehouses-edit"]')
  expect(editModal).not.toBeNull()

  const editDeleteBtn = document.querySelector(
    '[data-id="admin-warehouses-edit-delete"]',
  )
  expect(editDeleteBtn).toBeNull()

  const deleteDialog = document.querySelector(
    '[role="dialog"][aria-label="Delete warehouse?"]',
  )
  expect(deleteDialog).toBeNull()
})

it('refuses to open delete confirmation on a warehouse with remaining stock', async () => {
  await mountPage()
  const table = createWarehousesTable(() => {})
  const remove = createWarehouseDelete(table.controller, {
    get: () => scopes.page(),
  })
  table.start()
  remove.start()
  release.push(
    () => remove.dispose(),
    () => table.dispose(),
  )

  await act(async () => {
    wire.emit('projectSignal', {
      type: SIGNAL_TYPE_PAGE_RESPONSE,
      data: {
        page: PAGE_ADMIN_WAREHOUSES,
        payload: {
          windows: {
            warehouses: {
              rows: [stockedWarehouse, emptyWarehouse].map((row) => ({
                rowKey: row.id,
                slots: { warehouse: row },
              })),
              totalCount: 2,
              totalExact: true,
              hasRowsBefore: false,
              hasRowsAfter: false,
              firstAnchor: {
                name: stockedWarehouse.name,
                id: stockedWarehouse.id,
              },
              lastAnchor: {
                name: emptyWarehouse.name,
                id: emptyWarehouse.id,
              },
              limit: 25,
              sort: [{ field: 'name', direction: 'asc' }],
              filter: {},
            },
          },
        },
      },
    })
  })

  expect(remove.open(String(stockedWarehouse.id))).toBe(false)
  expect(remove.openState.get()).toBe(false)
  expect(remove.target.get()).toBeNull()
})

it('closes delete modal on page change even while deletion is in flight', async () => {
  await mountPage()
  await openEmptyWarehouseDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-warehouses-delete-confirm"]',
  )
  await act(async () => {
    confirmBtn?.click()
  })
  const [action, , requestId] = wire.connection.sendAction.mock.calls[0]!
  expect(document.querySelector('[role="dialog"]')).not.toBeNull()

  await act(async () => {
    scopes.openPage('other')
  })
  expect(document.querySelector('[role="dialog"]')).toBeNull()

  // A late refusal from the closed opening does not reopen the window.
  await act(async () => {
    wire.emit('actionError', {
      action,
      requestId,
      reason: 'Too late.',
    })
  })
  expect(document.querySelector('[role="dialog"]')).toBeNull()
})
