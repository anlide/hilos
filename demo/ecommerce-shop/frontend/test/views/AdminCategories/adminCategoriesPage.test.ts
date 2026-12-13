import { describe, expect, it, vi } from 'vitest'
import {
  HilosPages,
  Scope,
  ingest,
  pageIdentity,
  type EntityRef,
} from '@hilos/core/base'

import { scopes } from '../../../src/bootstrap/session.js'
import { PAGE_ADMIN_CATEGORIES } from '../../../src/pages/keys.js'
import {
  createCategoriesTable,
  resolveCategoryRow,
} from '../../../src/views/AdminCategories/adminCategoriesPage.js'
import { type CategoryRow } from '../../../src/views/AdminCategories/types/tables/CategoryRow.js'
import {
  openShopWirePage,
  readShopWireContract,
} from '../../wireContract/shopWireContract.js'

// EcommerceShopTableContext::categories and CategoriesTable::ROW_SLOT.
const CATEGORIES_TABLE = 'categories'
const CATEGORY_SLOT = 'category'

vi.mock(
  import('../../../src/bootstrap/connection.js'),
  async (importOriginal) => {
    const { shopWireConnectionExports } =
      await import('../../wireContract/shopWireContract.js')
    return shopWireConnectionExports(await importOriginal())
  },
)

const bouquets: CategoryRow = {
  id: 2,
  name: 'Bouquets',
  description: 'Fresh seasonal arrangements',
  position: 1,
  picture: '/pictures/bouquets.webp',
  pictureFileId: 12,
  picturePreview: '/files/12/catalog_sm',
  productCount: 14,
  first: true,
}

const pots: CategoryRow = {
  id: 7,
  name: 'Pots',
  description: 'Ceramic and clay planters',
  position: 2,
  picture: '/pictures/pots.webp',
  pictureFileId: 17,
  picturePreview: '/files/17/catalog_sm',
  productCount: 5,
  first: false,
}

it('reads the categories page identity and ordered table window from the wire', async () => {
  await readShopWireContract('page/admin_categories.json').prove({
    admin: (contractCase) => {
      const { pages, socket, close } = openShopWirePage(scopes)
      const identity = pageIdentity(scopes)
      const table = createCategoriesTable(() => {})
      try {
        pages.subscribe(PAGE_ADMIN_CATEGORIES)
        table.start()
        socket.emit('message', { data: contractCase.text })

        expect(identity.get()).toEqual({
          label: 'Categories',
          lead: 'How the catalog is grouped on the shop front.',
          breadcrumb: [
            { page: HilosPages.DASHBOARD, label: 'Hilos' },
            { page: PAGE_ADMIN_CATEGORIES, label: 'Categories' },
          ],
          children: [],
          pageHeadOwner: {
            page: PAGE_ADMIN_CATEGORIES,
            label: 'Categories',
            lead: 'How the catalog is grouped on the shop front.',
            icon: null,
          },
          pageTabs: [{ page: PAGE_ADMIN_CATEGORIES, label: 'Overview' }],
        })
        expect(table.controller.loaded.get()).toBe(true)
        expect(table.controller.rows.get().map(({ row }) => row)).toEqual([
          {
            id: 11,
            name: 'Roses',
            description: 'Flowers of the case',
            position: 1,
            picture: '/_hilos/file?id=21002&variant=catalog_xs&v=61817294',
            pictureFileId: 21002,
            picturePreview:
              '/_hilos/file?id=21002&variant=catalog_sm&v=c8068463',
            productCount: 1,
            first: true,
          },
          {
            id: 12,
            name: 'Lilies',
            description: 'Flowers of the case',
            position: 2,
            picture: '/_hilos/file?id=21001&variant=catalog_xs&v=61817294',
            pictureFileId: 21001,
            picturePreview:
              '/_hilos/file?id=21001&variant=catalog_sm&v=c8068463',
            productCount: 0,
            first: false,
          },
        ])
      } finally {
        table.dispose()
        close()
      }
    },
  })
})

describe('Categories table rows', () => {
  it('resolves a snapshot of two rows into every field of CategoryRow', () => {
    const scope = new Scope('page', PAGE_ADMIN_CATEGORIES)
    const fieldsOf = (ref: EntityRef) =>
      scope.entities.signal(ref).get()?.fields
    ingest(scope, {
      tables: {
        [CATEGORIES_TABLE]: {
          rows: [
            {
              rowKey: bouquets.id,
              slots: { [CATEGORY_SLOT]: { ...bouquets } },
            },
            {
              rowKey: pots.id,
              slots: { [CATEGORY_SLOT]: { ...pots } },
            },
          ],
        },
      },
    })

    const rows = scope.tables
      .signal(CATEGORIES_TABLE)
      .get()
      .map((row) => resolveCategoryRow(row, fieldsOf))

    expect(rows).toEqual([bouquets, pots])
    expect(rows[0]?.first).toBe(true)
    expect(rows[1]?.first).toBe(false)
  })

  it('follows an entity delta for the category name and productCount', () => {
    const scope = new Scope('page', PAGE_ADMIN_CATEGORIES)
    const fieldsOf = (ref: EntityRef) =>
      scope.entities.signal(ref).get()?.fields
    ingest(scope, {
      tables: {
        [CATEGORIES_TABLE]: {
          rows: [
            {
              rowKey: bouquets.id,
              slots: { [CATEGORY_SLOT]: { ...bouquets } },
            },
          ],
        },
      },
    })
    ingest(scope, {
      tables: {
        [CATEGORIES_TABLE]: {
          rows: [
            {
              rowKey: bouquets.id,
              slots: {
                [CATEGORY_SLOT]: {
                  id: bouquets.id,
                  name: 'Winter Bouquets',
                  productCount: 21,
                },
              },
            },
          ],
        },
      },
    })
    const [row] = scope.tables.signal(CATEGORIES_TABLE).get()

    expect(resolveCategoryRow(row!, fieldsOf)).toEqual({
      ...bouquets,
      name: 'Winter Bouquets',
      productCount: 21,
    })
  })

  it('uses the row key and empty fields without a category slot', () => {
    const scope = new Scope('page', PAGE_ADMIN_CATEGORIES)
    ingest(scope, {
      tables: {
        [CATEGORIES_TABLE]: {
          rows: [{ rowKey: 19, slots: {} }],
        },
      },
    })
    const [row] = scope.tables.signal(CATEGORIES_TABLE).get()

    expect(
      resolveCategoryRow(
        row!,
        (ref) => scope.entities.signal(ref).get()?.fields,
      ),
    ).toEqual({
      id: 19,
      name: '',
      description: '',
      position: 0,
      picture: '',
      pictureFileId: 0,
      picturePreview: '',
      productCount: 0,
      first: false,
    })
  })
})
