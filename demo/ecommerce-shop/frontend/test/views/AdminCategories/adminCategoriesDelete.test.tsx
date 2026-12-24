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
import { PAGE_ADMIN_CATEGORIES } from '../../../src/pages/keys.js'
import { router as routes } from '../../../src/pages/routes.js'
import AdminCategories from '../../../src/views/AdminCategories/AdminCategories.js'
import { createCategoriesTable } from '../../../src/views/AdminCategories/adminCategoriesPage.js'
import {
  CATEGORY_PRODUCTS_REASON,
  createCategoryDelete,
} from '../../../src/views/AdminCategories/categoryDelete.js'
import { type CategoryRow } from '../../../src/views/AdminCategories/types/tables/CategoryRow.js'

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

const stockedCategory: CategoryRow = {
  id: 1,
  name: 'Bouquets',
  description: 'Fresh seasonal arrangements',
  position: 1,
  picture: '/files/1/catalog_sm',
  pictureFileId: 1,
  picturePreview: '/files/1/catalog_preview',
  productCount: 19,
  first: true,
}

const emptyCategory: CategoryRow = {
  id: 2,
  name: 'Dried flowers',
  description: 'Long-lasting natural stems',
  position: 2,
  picture: '/files/2/catalog_sm',
  pictureFileId: 2,
  picturePreview: '/files/2/catalog_preview',
  productCount: 0,
  first: false,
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
  rows: CategoryRow[] = [stockedCategory, emptyCategory],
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
    pathname: () => routes.path(PAGE_ADMIN_CATEGORIES)!,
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
        <AdminCategories />
      </HilosRouterContext.Provider>,
    )
  })

  await act(async () => {
    wire.emit('projectSignal', {
      type: SIGNAL_TYPE_PAGE_RESPONSE,
      data: {
        page: PAGE_ADMIN_CATEGORIES,
        payload: {
          windows: {
            categories: {
              rows: rows.map((row) => ({
                rowKey: row.id,
                slots: { category: row },
              })),
              totalCount: rows.length,
              totalExact: true,
              hasRowsBefore: false,
              hasRowsAfter: false,
              firstAnchor: rows[0]
                ? { position: rows[0].position, id: rows[0].id }
                : null,
              lastAnchor: rows[rows.length - 1]
                ? {
                    position: rows[rows.length - 1].position,
                    id: rows[rows.length - 1].id,
                  }
                : null,
              limit: 25,
              sort: [{ field: 'position', direction: 'asc' }],
              filter: {},
            },
          },
        },
      },
    })
  })
}

async function emitCategoryUpdated(row: CategoryRow) {
  await act(async () => {
    wire.emit('tableViewportDelta', {
      data: {
        page: PAGE_ADMIN_CATEGORIES,
        tableKey: 'categories',
        kind: 'row_updated',
        rowKey: String(row.id),
        row: {
          rowKey: row.id,
          slots: { category: row },
        },
      },
    })
  })
}

async function emitCategoryRemoved(id: number) {
  await act(async () => {
    wire.emit('tableViewportDelta', {
      data: {
        page: PAGE_ADMIN_CATEGORIES,
        tableKey: 'categories',
        kind: 'row_removed',
        rowKey: String(id),
        reason: 'deleted',
      },
    })
  })
}

async function openEmptyCategoryDelete() {
  const emptyBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-open"][aria-label="Delete · Dried flowers"]',
  )
  await act(async () => {
    emptyBtn?.click()
  })
}

it('disables delete for category with products with reason description, and enables it for empty category', async () => {
  await mountPage()

  const stockedBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-open"][aria-label="Delete · Bouquets"]',
  )
  expect(stockedBtn).not.toBeNull()
  expect(stockedBtn?.disabled).toBe(true)
  expect(stockedBtn?.getAttribute('aria-label')).toBe('Delete · Bouquets')
  const stockedDescId = stockedBtn?.getAttribute('aria-describedby')
  expect(stockedDescId).toBeTruthy()
  const stockedDescEl = document.getElementById(stockedDescId!)
  expect(stockedDescEl?.textContent).toBe(CATEGORY_PRODUCTS_REASON)

  const emptyBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-open"][aria-label="Delete · Dried flowers"]',
  )
  expect(emptyBtn).not.toBeNull()
  expect(emptyBtn?.disabled).toBe(false)
  expect(emptyBtn?.getAttribute('aria-label')).toBe('Delete · Dried flowers')
  expect(emptyBtn?.getAttribute('aria-describedby')).toBeNull()
})

it('opens delete confirmation with the category name, reserves notice space, and sends category_delete on confirm', async () => {
  await mountPage()
  await openEmptyCategoryDelete()

  const modal = document.querySelector('[role="dialog"]')
  expect(modal).not.toBeNull()
  expect(modal?.textContent).toContain('Delete category?')
  expect(modal?.textContent).toContain('Permanently delete Dried flowers?')
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone-slot"]'),
  ).not.toBeNull()
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone-idle"]'),
  ).not.toBeNull()
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone"]'),
  ).toBeNull()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-confirm"]',
  )
  expect(confirmBtn).not.toBeNull()
  expect(confirmBtn?.disabled).toBe(false)
  await act(async () => {
    confirmBtn?.click()
  })

  expect(wire.connection.sendAction).toHaveBeenCalledWith(
    'category_delete',
    { id: emptyCategory.id },
    expect.any(String),
  )

  const [action, , requestId] = wire.connection.sendAction.mock.calls.at(-1)!
  await act(async () => {
    wire.emit('actionSuccess', { action, requestId })
  })
  expect(document.querySelector('[role="dialog"]')).toBeNull()
})

it('disables confirmation when products arrive and re-enables it when products drop back to zero', async () => {
  await mountPage()
  await openEmptyCategoryDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-confirm"]',
  )
  const cancelBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-cancel"]',
  )
  expect(confirmBtn).not.toBeNull()
  expect(cancelBtn).not.toBeNull()

  await act(async () => {
    confirmBtn?.focus()
  })
  expect(document.activeElement).toBe(confirmBtn)

  await emitCategoryUpdated({ ...emptyCategory, productCount: 5 })

  expect(confirmBtn?.disabled).toBe(true)
  expect(confirmBtn?.getAttribute('aria-disabled')).toBe('true')
  const descId = confirmBtn?.getAttribute('aria-describedby')
  expect(descId).toBe('admin-categories-delete-products-reason')
  const descEl = document.getElementById(descId!)
  expect(descEl?.textContent).toBe(CATEGORY_PRODUCTS_REASON)
  expect(descEl?.getAttribute('aria-hidden')).toBe('false')
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone"]'),
  ).toBeNull()
  expect(document.activeElement).toBe(cancelBtn)

  wire.connection.sendAction.mockClear()
  await act(async () => {
    confirmBtn?.click()
  })
  expect(wire.connection.sendAction).not.toHaveBeenCalled()

  await emitCategoryUpdated({ ...emptyCategory, productCount: 0 })

  expect(confirmBtn?.disabled).toBe(false)
  expect(confirmBtn?.getAttribute('aria-disabled')).toBeNull()
  expect(confirmBtn?.getAttribute('aria-describedby')).toBeNull()
  expect(descEl?.getAttribute('aria-hidden')).toBe('true')
})

it('disables confirmation, moves focus to Cancel, and keeps deleted notice sticky when row is removed elsewhere', async () => {
  await mountPage()
  await openEmptyCategoryDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-confirm"]',
  )
  const cancelBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-cancel"]',
  )
  expect(confirmBtn).not.toBeNull()
  expect(cancelBtn).not.toBeNull()

  await act(async () => {
    confirmBtn?.focus()
  })
  expect(document.activeElement).toBe(confirmBtn)

  await emitCategoryRemoved(emptyCategory.id)

  const goneEl = document.querySelector(
    '[data-id="admin-categories-delete-gone"]',
  )
  expect(goneEl).not.toBeNull()
  expect(goneEl?.textContent).toBe('This category no longer exists.')
  expect(confirmBtn?.disabled).toBe(true)
  expect(confirmBtn?.getAttribute('aria-disabled')).toBe('true')
  expect(confirmBtn?.textContent).toBe('Delete category')
  expect(confirmBtn?.getAttribute('aria-describedby')).toBe(
    'admin-categories-delete-gone',
  )
  expect(cancelBtn?.disabled).toBe(false)
  expect(document.activeElement).toBe(cancelBtn)

  wire.connection.sendAction.mockClear()
  await act(async () => {
    confirmBtn?.click()
  })
  expect(wire.connection.sendAction).not.toHaveBeenCalled()

  // Even if the row returns under the same key, this opening stays disabled.
  await emitCategoryUpdated(emptyCategory)
  expect(confirmBtn?.disabled).toBe(true)
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone"]')
      ?.textContent,
  ).toBe('This category no longer exists.')
})

it('keeps opening snapshot on rename, latches conflict notice, and lets deleted outrank conflict', async () => {
  await mountPage()
  await openEmptyCategoryDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-confirm"]',
  )
  const cancelBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-cancel"]',
  )
  await act(async () => {
    confirmBtn?.focus()
  })
  expect(document.activeElement).toBe(confirmBtn)

  // Renaming while products are also present hides products reason and shows conflict.
  await emitCategoryUpdated({
    ...emptyCategory,
    name: 'Dried stems',
    productCount: 3,
  })

  const modal = document.querySelector('[role="dialog"]')
  expect(modal?.textContent).toContain('Permanently delete Dried flowers?')
  expect(modal?.textContent).not.toContain('Dried stems')
  const noticeEl = document.querySelector(
    '[data-id="admin-categories-delete-gone"]',
  )
  expect(noticeEl?.textContent).toBe(
    'This category changed. Close this window and confirm again.',
  )
  expect(
    document
      .getElementById('admin-categories-delete-products-reason')
      ?.getAttribute('aria-hidden'),
  ).toBe('true')
  expect(confirmBtn?.disabled).toBe(true)
  expect(confirmBtn?.getAttribute('aria-disabled')).toBe('true')
  expect(confirmBtn?.textContent).toBe('Delete category')
  expect(confirmBtn?.getAttribute('aria-describedby')).toBe(
    'admin-categories-delete-gone',
  )
  expect(document.activeElement).toBe(cancelBtn)

  wire.connection.sendAction.mockClear()
  await act(async () => {
    confirmBtn?.click()
  })
  expect(wire.connection.sendAction).not.toHaveBeenCalled()

  // Restoring the original name does not revive the button in this opening.
  await emitCategoryUpdated(emptyCategory)
  expect(confirmBtn?.disabled).toBe(true)
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone"]')
      ?.textContent,
  ).toBe('This category changed. Close this window and confirm again.')

  // Deletion outranks conflict.
  await emitCategoryRemoved(emptyCategory.id)
  expect(confirmBtn?.disabled).toBe(true)
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone"]')
      ?.textContent,
  ).toBe('This category no longer exists.')
})

it('does not disable confirmation when only description changes', async () => {
  await mountPage()
  await openEmptyCategoryDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-confirm"]',
  )
  await emitCategoryUpdated({
    ...emptyCategory,
    description: 'Updated description text',
  })

  expect(confirmBtn?.disabled).toBe(false)
  expect(confirmBtn?.getAttribute('aria-disabled')).toBeNull()
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone"]'),
  ).toBeNull()
})

it('holds snapshot through own deletion echo in flight and closes only on success', async () => {
  await mountPage()
  await openEmptyCategoryDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-confirm"]',
  )
  const cancelBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-cancel"]',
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
  await emitCategoryRemoved(emptyCategory.id)

  const modal = document.querySelector('[role="dialog"]')
  expect(modal).not.toBeNull()
  expect(modal?.textContent).toContain('Permanently delete Dried flowers?')
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone"]'),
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
  await openEmptyCategoryDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-confirm"]',
  )
  await act(async () => {
    confirmBtn?.click()
  })
  const [action, , requestId] = wire.connection.sendAction.mock.calls[0]!

  await act(async () => {
    wire.emit('actionError', {
      action,
      requestId,
      reason: 'Category is referenced by an active promotion.',
    })
  })

  const modal = document.querySelector('[role="dialog"]')
  expect(modal).not.toBeNull()
  expect(modal?.textContent).toContain(
    'Category is referenced by an active promotion.',
  )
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
  await openEmptyCategoryDelete()
  await emitCategoryUpdated({ ...emptyCategory, name: 'Dried stems' })
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone"]')
      ?.textContent,
  ).toBe('This category changed. Close this window and confirm again.')

  const cancelBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-cancel"]',
  )
  await act(async () => {
    cancelBtn?.click()
  })
  expect(document.querySelector('[role="dialog"]')).toBeNull()

  const reopenedBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-open"][aria-label="Delete · Dried stems"]',
  )
  await act(async () => {
    reopenedBtn?.click()
  })
  const reopenedModal = document.querySelector('[role="dialog"]')
  expect(reopenedModal?.textContent).toContain(
    'Permanently delete Dried stems?',
  )
  expect(
    document.querySelector('[data-id="admin-categories-delete-gone"]'),
  ).toBeNull()
  const reopenedConfirm = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-confirm"]',
  )
  expect(reopenedConfirm?.disabled).toBe(false)
})

it('has no delete button or delete confirmation modal inside Edit category', async () => {
  await mountPage()

  const editBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-edit-open"][aria-label="Edit · Dried flowers"]',
  )
  await act(async () => {
    editBtn?.click()
  })

  const editModal = document.querySelector('[data-id="admin-categories-edit"]')
  expect(editModal).not.toBeNull()

  const editDeleteBtn = document.querySelector(
    '[data-id="admin-categories-edit-delete"]',
  )
  expect(editDeleteBtn).toBeNull()

  const deleteDialog = document.querySelector(
    '[role="dialog"][aria-label="Delete category?"]',
  )
  expect(deleteDialog).toBeNull()
})

it('refuses to open delete confirmation on a category with remaining products', async () => {
  await mountPage()
  const table = createCategoriesTable(() => {})
  const remove = createCategoryDelete(table.controller, {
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
        page: PAGE_ADMIN_CATEGORIES,
        payload: {
          windows: {
            categories: {
              rows: [stockedCategory, emptyCategory].map((row) => ({
                rowKey: row.id,
                slots: { category: row },
              })),
              totalCount: 2,
              totalExact: true,
              hasRowsBefore: false,
              hasRowsAfter: false,
              firstAnchor: {
                position: stockedCategory.position,
                id: stockedCategory.id,
              },
              lastAnchor: {
                position: emptyCategory.position,
                id: emptyCategory.id,
              },
              limit: 25,
              sort: [{ field: 'position', direction: 'asc' }],
              filter: {},
            },
          },
        },
      },
    })
  })

  expect(remove.open(String(stockedCategory.id))).toBe(false)
  expect(remove.openState.get()).toBe(false)
  expect(remove.target.get()).toBeNull()
})

it('closes delete modal on page change even while deletion is in flight', async () => {
  await mountPage()
  await openEmptyCategoryDelete()

  const confirmBtn = document.querySelector<HTMLButtonElement>(
    '[data-id="admin-categories-delete-confirm"]',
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
