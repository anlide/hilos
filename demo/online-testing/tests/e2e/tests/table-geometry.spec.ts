import type { Locator, Page, TestInfo } from '@playwright/test'
import { test, expect } from '../test.js'

import {
  expectDataFreeDeparture,
  expectDocumentUnchanged,
  expectInertTableHolders,
  expectTableIntrinsicRows,
  expectTableNativeLifecycle,
  expectTableProgressCoverage,
  expectTableRowOrder,
  expectTableTextControl,
  expectTableTextGeometry,
  expectTableTextParts,
  expectTableTileDeparture,
  expectTableTilePictures,
  expectTableWrappingStress,
  fitsWithoutOverflow,
  fitsWithoutSidewaysScroll,
  loadLateTableFont,
  markDocument,
  openTableFixture,
  reloadTableTilePicture,
  setTableTileColumns,
  setTableEnvironment,
  settleTableLayout,
  shownByTestId,
  tableTextRegion,
  tableTextToggle,
  watchHeight,
  watchTableAllocation,
  watchTableFirstLive,
  watchTableGeometry,
  watchTableGeometryCallbacks,
  watchTableColumnTracks,
  watchTableHandoff,
  watchTableModalFocus,
  watchTableNativeLifecycle,
  watchTableTextInline,
  watchTableTextRoom,
  type TableGeometryWatch,
  type TableTextPolicy,
  typeInto,
} from '../../../../../framework/frontend/e2e/index.js'

// spec-owner: demo — Angular AOT fixture consuming the installed SDK and Sass.
// Native renderer proof with synthetic ingress; server delivery is a separate spec.
const SURVIVORS = ['d', 'e', 'f']
const KEYS = ['a', 'b', 'c', ...SURVIVORS, 'g']
const REASONS = [
  ['deleted', 'Removed'],
  ['left_set', 'No longer in this list'],
  ['moved_out', 'Moved to another page'],
  ['future_reason', 'Removed'],
] as const

async function press(page: Page, id: string): Promise<void> {
  const button = shownByTestId(page, id)
  await button.scrollIntoViewIfNeeded()
  await expect(button).toBeVisible()
  await expect(button).toBeEnabled()
  await button.focus()
  await button.click()
}

async function number(page: Page, value: number): Promise<void> {
  const input = page.getByTestId('geometry-position')
  await typeInto(input, String(value))
}

async function retired(page: Page, key: string, reason = 'Removed') {
  await expectDataFreeDeparture(expect, page, key, reason, [
    `geometry-name-${key}`,
    `geometry-text-${key}`,
    `geometry-text-badge-${key}`,
    `geometry-text-link-${key}`,
    `geometry-text-action-${key}`,
    `geometry-badge-${key}`,
    `geometry-action-${key}`,
    `geometry-details-${key}`,
    `geometry-restore-${key}`,
    `geometry-delete-${key}`,
    `geometry-detail-${key}`,
    `geometry-detail-action-${key}`,
    `geometry-work-${key}`,
  ])
  for (const prefix of ['hilos-table-row-', 'hilos-table-card-']) {
    await expect(
      page
        .getByTestId(`${prefix}${key}`)
        .locator('hilos-table-text, .hilos-table-text'),
    ).toHaveCount(0)
  }
  await expect(page.getByTestId('geometry-state')).toContainText(
    `${key}:departed`,
  )
  await expect(page.getByTestId(`hilos-table-card-${key}`)).toBeHidden()
}

async function watch(page: Page, rowKeys = KEYS) {
  return watchTableGeometry(expect, page, {
    bodyId: 'geometry-body',
    projection: 'wide',
    rowKeys,
    lastKey: 'g',
  })
}

// Every observer starts before ingress and is stopped/attached even on failure.
// Its private browser frames live only for this test, with no DB/RT readers.
async function observed<T extends TableGeometryWatch>(
  page: Page,
  info: TestInfo,
  name: string,
  observation: T,
  run: (observation: T) => Promise<void>,
): Promise<void> {
  try {
    await run(observation)
    await settleTableLayout(page)
    await observation.check()
  } finally {
    await observation.stop()
    await info.attach(`${name}-frames`, {
      body: await observation.evidence(),
      contentType: 'application/json',
    })
  }
}

async function expandedWork(page: Page, key: string): Promise<void> {
  await page.getByTestId('geometry-target').selectOption(key)
  await page.getByTestId('geometry-detail').selectOption('expanded')
  await page.getByTestId('geometry-text').check()
  await press(page, 'geometry-configure')
  await press(page, 'geometry-work')
  await expect(shownByTestId(page, `geometry-detail-${key}`)).toBeVisible()
  await expect(shownByTestId(page, `geometry-work-${key}`)).toBeVisible()
  await expectTableProgressCoverage(expect, page, key, `geometry-text-${key}`)
  await settleTableLayout(page)
}

test.beforeEach(async ({ page }) => {
  await openTableFixture(
    expect,
    page,
    '/__table_geometry/index.html',
    'geometry-fixture',
  )
  await expect(page.getByTestId('geometry-state')).toContainText('g:live')
  await settleTableLayout(page)
})

test.afterEach(async ({ page }, info) => {
  if (info.status !== info.expectedStatus) {
    await info.attach('native-layout', {
      body: await page.screenshot({ fullPage: true }),
      contentType: 'image/png',
    })
  }
})

for (const mode of ['sequential', 'batch'] as const) {
  test(`G01/G04 ${mode}: widest, tallest and last preserve every boundary`, async ({
    page,
  }, info) => {
    await expandedWork(page, 'c')
    await info.attach('wrapping-condition', {
      body: await expectTableWrappingStress(
        expect,
        page,
        'geometry-name-b',
        'geometry-name-a',
        'geometry-text-d',
      ),
      contentType: 'application/json',
    })
    await observed(page, info, mode, await watch(page), async (geometry) => {
      if (mode === 'batch') await press(page, 'geometry-batch')
      else {
        for (const key of ['a', 'b', 'c', 'g']) {
          await page.getByTestId('geometry-target').selectOption(key)
          await press(page, 'geometry-remove')
          await expect(page.getByTestId('geometry-state')).toContainText(
            `${key}:remove`,
          )
          if (key === 'c') {
            await expect(page.getByTestId('geometry-work-c')).toHaveCount(0)
            await expect(shownByTestId(page, 'geometry-detail-c')).toBeVisible()
            await geometry.check()
            await press(page, 'geometry-complete')
            await geometry.check()
          }
          await press(page, 'geometry-apply')
          await retired(page, key)
          await geometry.check()
        }
      }
      for (const key of ['a', 'b', 'c', 'g']) await retired(page, key)
      await page.getByTestId('geometry-target').selectOption('c')
      await press(page, 'geometry-complete')
      await expectTableRowOrder(expect, page, KEYS)
    })
  })
}

for (const [reason, sentence] of REASONS) {
  test(`G02 ${reason}: both mounted branches retain only the reason`, async ({
    page,
  }, info) => {
    await page.getByTestId('geometry-reason').selectOption(reason)
    await shownByTestId(page, 'hilos-table-select-a').check()
    await observed(page, info, reason, await watch(page), async (geometry) => {
      await press(page, 'geometry-remove')
      await expect(page.getByTestId('geometry-state')).toContainText('a:remove')
      await expect(shownByTestId(page, 'geometry-name-a')).toHaveText(
        'Record a',
      )
      await geometry.check()
      await press(page, 'geometry-apply')
      await retired(page, 'a', sentence)
      await expect(page.getByTestId('geometry-state')).toHaveAttribute(
        'data-selected',
        'null',
      )
      await expectInertTableHolders(expect, page)
    })
  })
}

for (const ingress of ['own', 'normalize'] as const) {
  test(`G03/G05 ${ingress}: capture precedes destructive normalization`, async ({
    page,
  }, info) => {
    await expandedWork(page, 'a')
    await observed(page, info, ingress, await watch(page), async () => {
      await press(page, `geometry-${ingress}`)
      await retired(page, 'a')
      if (ingress === 'normalize')
        await expect(page.getByTestId('geometry-state')).toHaveAttribute(
          'data-sync',
          'true',
        )
      await press(page, 'geometry-complete')
    })
  })
}

test('G04 completed work never returns in a departed footprint', async ({
  page,
}, info) => {
  await press(page, 'geometry-work')
  await expect(shownByTestId(page, 'geometry-work-a')).toBeVisible()
  await press(page, 'geometry-complete')
  await expect(page.getByTestId('geometry-work-a')).toHaveCount(0)
  await settleTableLayout(page)
  await observed(page, info, 'completed-work', await watch(page), async () => {
    await press(page, 'geometry-own')
    await retired(page, 'a')
  })
})

for (const detail of ['absent', 'collapsed', 'expanded'] as const) {
  test(`G09 ${detail}: state/header marks keep content tracks and the page badge`, async ({
    page,
  }, info) => {
    await page.getByTestId('geometry-detail').selectOption(detail)
    await press(page, 'geometry-configure')
    await settleTableLayout(page)
    await observed(
      page,
      info,
      `marks-${detail}`,
      await watch(page),
      async (geometry) => {
        await page.getByTestId('geometry-stale').check()
        await press(page, 'geometry-configure')
        await expect(
          shownByTestId(page, 'hilos-table-stale-row-a'),
        ).toBeVisible()
        await expect(
          page.getByTestId('hilos-table-stale-column-name'),
        ).toBeVisible()
        await press(page, 'geometry-badge')
        await expect(shownByTestId(page, 'geometry-badge-a')).toHaveText(
          'Paused',
        )
        await shownByTestId(page, 'hilos-table-select-a').check()
        for (const pending of ['move', 'remove']) {
          await page.getByTestId('geometry-pending').selectOption(pending)
          await press(page, 'geometry-configure')
          const mark = shownByTestId(page, `hilos-table-pending-${pending}-a`)
          await expect(mark).toBeVisible()
          await geometry.check()
          const cell = mark.locator('xpath=ancestor::td[1]')
          await fitsWithoutOverflow(cell)
          await fitsWithoutSidewaysScroll(cell)
        }
        if (detail === 'absent')
          await expect(page.getByTestId('hilos-table-expand-a')).toHaveCount(0)
        else
          await expect(
            shownByTestId(page, 'hilos-table-expand-a'),
          ).toHaveAttribute('aria-expanded', String(detail === 'expanded'))
        await expectInertTableHolders(expect, page)
        await press(page, 'geometry-apply')
        await retired(page, 'a')
      },
    )
  })
}

for (const timing of [
  'before-remove',
  'before-apply',
  'after-apply',
  'positive',
] as const) {
  test(`G06/G07 ${timing}: all-placeholder window retains tracks through append and own create`, async ({
    page,
  }, info) => {
    const state = page.getByTestId('geometry-state')
    await shownByTestId(page, 'hilos-table-select-a').check()
    await press(page, 'geometry-set-work')
    const requests = (await state.getAttribute('data-requests'))!
    if (timing === 'before-remove') await press(page, 'geometry-count-zero')
    if (timing === 'positive') await press(page, 'geometry-count-positive')
    await observed(
      page,
      info,
      `all-${timing}`,
      await watch(page),
      async (geometry) => {
        for (const key of KEYS) {
          await page.getByTestId('geometry-target').selectOption(key)
          await press(page, 'geometry-remove')
        }
        if (timing === 'before-apply') await press(page, 'geometry-count-zero')
        await expect(state).toContainText('g:remove')
        await expect(shownByTestId(page, 'geometry-name-a')).toHaveText(
          'Record a',
        )
        await geometry.check()
        await press(page, 'geometry-apply')
        if (timing === 'after-apply') await press(page, 'geometry-count-zero')
        for (const key of KEYS) await retired(page, key)
        await expect(state).toHaveAttribute(
          'data-count',
          timing === 'positive' ? '30' : '0',
        )
        await expect(state).toHaveAttribute('data-range', '0:0')
        await expect(state).toHaveAttribute('data-body', 'rows')
        await expect(state).toHaveAttribute('data-selected', 'null')
        await expect(state).toHaveAttribute('data-requests', requests)
        await expect(state).toHaveAttribute(
          'data-set-work',
          'set-table:set-bulk:finished',
        )
        await expect(page.getByTestId('hilos-table-count')).toHaveText(
          '0 – 0 of ' + (timing === 'positive' ? '30' : '0'),
        )
        await expect(page.getByTestId('hilos-table-apply')).toHaveCount(0)
        await expect(page.getByTestId('hilos-table-empty')).toHaveCount(0)
      },
    )
    await observed(
      page,
      info,
      `append-${timing}`,
      await watch(page),
      async () => {
        await page.getByTestId('geometry-target').selectOption('h')
        await press(page, 'geometry-append')
        await expect(shownByTestId(page, 'geometry-name-h')).toBeVisible()
        await expectTableRowOrder(expect, page, [...KEYS, 'h'])
        await expect(state).toHaveAttribute('data-range', '1:1')
        await expect(state).toHaveAttribute(
          'data-count',
          timing === 'positive' ? '31' : '1',
        )
      },
    )
    await page.getByTestId('geometry-target').selectOption('i')
    await number(page, 0)
    await press(page, 'geometry-create')
    await expect(shownByTestId(page, 'geometry-name-i')).toBeVisible()
    await expectTableRowOrder(expect, page, [...KEYS, 'i', 'h'])
    for (const key of KEYS) await retired(page, key)
    await expect(state).toHaveAttribute('data-range', '1:2')
  })
}

test('G07 announcement and Apply do not fetch arrivals; Show replaces the window', async ({
  page,
}, info) => {
  await press(page, 'geometry-own')
  await retired(page, 'a')
  const state = page.getByTestId('geometry-state')
  const requests = (await state.getAttribute('data-requests'))!
  const room = await watchHeight(page.getByTestId('hilos-table-live-slot'))
  await observed(page, info, 'announcement', await watch(page), async () => {
    await press(page, 'geometry-announce')
    await expect(page.getByTestId('hilos-table-announce')).toBeVisible()
    await expect(page.getByTestId('geometry-name-j')).toHaveCount(0)
    await page.getByTestId('geometry-target').selectOption('b')
    await press(page, 'geometry-remove')
    await press(page, 'geometry-apply')
    await retired(page, 'b')
    await expect(state).toHaveAttribute('data-requests', requests)
    await room.unchanged()
  })
  await press(page, 'hilos-table-announce-show')
  await expect(state).toHaveAttribute(
    'data-requests',
    String(Number(requests) + 1),
  )
  await press(page, 'geometry-deliver')
  await expect(page.getByTestId('hilos-table-placeholder')).toHaveCount(0)
  await expect(shownByTestId(page, 'geometry-name-a')).toHaveText('Fresh a')
})

for (const direction of ['after', 'before'] as const) {
  test(`G07/G10 own placement evicts the ${direction} edge and reuses a fresh key`, async ({
    page,
  }) => {
    await page.getByTestId('geometry-snapshot').selectOption('capacity')
    await press(page, 'geometry-deliver')
    if (direction === 'before') {
      await page.getByTestId('geometry-navigation').selectOption('backward')
      await press(page, 'geometry-window')
      await press(page, 'geometry-deliver')
    }
    await press(page, 'geometry-own')
    await retired(page, 'a')
    await page.getByTestId('geometry-target').selectOption('d')
    await press(page, 'geometry-append')
    const evicted = direction === 'after' ? 'd' : 'b'
    await page.getByTestId('geometry-target').selectOption(evicted)
    await shownByTestId(page, `hilos-table-select-${evicted}`).check()
    await expandedWork(page, evicted)
    await page.getByTestId('geometry-target').selectOption('h')
    await press(page, 'geometry-create')
    await expect(shownByTestId(page, 'geometry-name-h')).toBeVisible()
    await expectTableRowOrder(
      expect,
      page,
      direction === 'after' ? ['a', 'h', 'b', 'c'] : ['a', 'h', 'c', 'd'],
    )
    for (const prefix of ['name', 'work', 'detail'])
      await expect(
        page.getByTestId(`geometry-${prefix}-${evicted}`),
      ).toHaveCount(0)
    await expect(page.getByTestId('geometry-state')).toHaveAttribute(
      'data-selected',
      'null',
    )
    await retired(page, 'a')
    const identities = (await page
      .getByTestId('geometry-state')
      .getAttribute('data-identities'))!
    await page.getByTestId('geometry-target').selectOption('a')
    await press(page, 'geometry-create')
    await expect(shownByTestId(page, 'geometry-name-a')).toBeVisible()
    await expect(page.getByTestId('geometry-state')).not.toHaveAttribute(
      'data-identities',
      identities,
    )
    await expect(page.getByTestId('geometry-detail-a')).toHaveCount(0)
    await expect(page.getByTestId('geometry-work-a')).toHaveCount(0)
  })
}

test('G05 reused occurrence ignores late work from the departed row', async ({
  page,
}, info) => {
  await expandedWork(page, 'a')
  const identities = (await page
    .getByTestId('geometry-state')
    .getAttribute('data-identities'))!
  await press(page, 'geometry-reuse')
  await expect(shownByTestId(page, 'geometry-name-a')).toHaveText(
    'Replacement a',
  )
  await expect(page.getByTestId('geometry-state')).not.toHaveAttribute(
    'data-identities',
    identities,
  )
  await expect(page.getByTestId('geometry-detail-a')).toHaveCount(0)
  await expect(page.getByTestId('geometry-work-a')).toHaveCount(0)
  await settleTableLayout(page)
  await observed(page, info, 'reuse', await watch(page), async () => {
    await press(page, 'geometry-complete')
    await press(page, 'geometry-own')
    await retired(page, 'a')
  })
})

test('G10 allowed moves and live updates preserve an unrelated departed allocation', async ({
  page,
}, info) => {
  await press(page, 'geometry-own')
  await retired(page, 'a')
  await observed(
    page,
    info,
    'live-survivor',
    await watchTableAllocation(expect, page, 'a', 'wide'),
    async () => {
      await page.getByTestId('geometry-target').selectOption('d')
      await number(page, 1)
      await press(page, 'geometry-move')
      await expect(page.getByTestId('geometry-state')).toContainText('d:move')
      await expectTableRowOrder(expect, page, KEYS)
      await press(page, 'geometry-apply')
      await expect(page.getByTestId('geometry-state')).toHaveText(
        'a:departed,b:live,d:live,c:live,e:live,f:live,g:live',
      )
      await expectTableRowOrder(expect, page, [
        'a',
        'b',
        'd',
        'c',
        'e',
        'f',
        'g',
      ])
      await number(page, 4)
      await press(page, 'geometry-own-move')
      await expect(page.getByTestId('geometry-state')).toHaveText(
        'a:departed,b:live,c:live,e:live,f:live,d:live,g:live',
      )
      await expectTableRowOrder(expect, page, [
        'a',
        'b',
        'c',
        'e',
        'f',
        'd',
        'g',
      ])
      await expect(page.getByTestId('hilos-table-apply')).toHaveCount(0)
      await page.getByTestId('geometry-detail').selectOption('expanded')
      await press(page, 'geometry-configure')
      await expect(shownByTestId(page, 'geometry-detail-d')).toBeVisible()
      await settleTableLayout(page)
      const live = await watchTableAllocation(
        expect,
        page,
        'd',
        'wide',
        false,
        'd',
      )
      try {
        await press(page, 'geometry-live')
        await expect(shownByTestId(page, 'geometry-name-d')).toHaveText(
          'Updated d',
        )
        await expect(shownByTestId(page, 'geometry-detail-d')).toContainText(
          'Updated detail.',
        )
        await settleTableLayout(page)
        await live.changed('liveHeight', 'grew')
        await live.check()
      } finally {
        await live.stop()
        await info.attach('live-growth', {
          body: await live.evidence(),
          contentType: 'application/json',
        })
      }
      await press(page, 'geometry-work')
      await expect(shownByTestId(page, 'geometry-work-d')).toBeVisible()
      await press(page, 'geometry-complete')
      await expect(page.getByTestId('geometry-work-d')).toHaveCount(0)
      await retired(page, 'a')
    },
  )
})

for (const navigation of [
  'search',
  'filter',
  'order',
  'page',
  'show',
  'refresh',
  'reset',
] as const) {
  test(`G08 ${navigation}: delayed replacement releases the old window identity`, async ({
    page,
  }, info) => {
    await press(page, 'geometry-own')
    await retired(page, 'a')
    const state = page.getByTestId('geometry-state')
    const identities = (await state.getAttribute('data-identities'))!
    await press(page, 'geometry-count-positive')
    await page.getByTestId('geometry-navigation').selectOption(navigation)
    const old = await watchTableAllocation(expect, page, 'a', 'wide')
    try {
      await press(page, 'geometry-window')
      await expect(page.getByTestId('geometry-name-a')).toHaveCount(0)
      await expect(state).toHaveAttribute('data-requests', '1')
      const descriptor = JSON.parse(
        (await state.getAttribute('data-descriptor'))!,
      )
      if (navigation === 'search')
        expect(descriptor.filter).toEqual({ search: 'needle' })
      if (navigation === 'filter')
        expect(descriptor.filter).toEqual({ status: 'paused' })
      if (navigation === 'order')
        expect(descriptor.sort).toEqual([{ field: 'name', direction: 'desc' }])
      if (navigation === 'page') expect(descriptor.pageIndex).toBe(1)
      await press(page, 'geometry-deliver')
      await expect(state).not.toHaveAttribute('data-identities', identities)
      await expect(page.getByTestId('hilos-table-placeholder')).toHaveCount(0)
      await expect(shownByTestId(page, 'geometry-name-a')).toHaveText('Fresh a')
      await settleTableLayout(page)
      await old.changed('extent', 'shrank')
    } finally {
      await old.stop()
      await info.attach(`window-${navigation}`, {
        body: await old.evidence(),
        contentType: 'application/json',
      })
    }
    await observed(
      page,
      info,
      `new-${navigation}`,
      await watch(page),
      async () => {
        await press(page, 'geometry-own')
        await retired(page, 'a')
      },
    )
    await page.getByTestId('geometry-snapshot').selectOption('empty')
    await press(page, 'geometry-deliver')
    await expect(state).toHaveAttribute(
      'data-body',
      navigation === 'search' || navigation === 'filter'
        ? 'empty_filtered'
        : 'empty',
    )
    await expect(page.getByTestId('hilos-table-placeholder')).toHaveCount(0)
  })
}

test('G08/B04 reconnect, refusal, replacement and remount clean up native observers', async ({
  page,
}, info) => {
  await watchTableNativeLifecycle(page)
  await openTableFixture(
    expect,
    page,
    '/__table_geometry/index.html',
    'geometry-fixture',
  )
  await settleTableLayout(page)
  const initial = await expectTableNativeLifecycle(expect, page, true)
  try {
    await press(page, 'geometry-own')
    await retired(page, 'a')
    await page.getByTestId('geometry-snapshot').selectOption('short')
    const identities = (await page
      .getByTestId('geometry-state')
      .getAttribute('data-identities'))!
    await press(page, 'geometry-reconnect')
    await expect(page.getByTestId('hilos-table-placeholder')).toHaveCount(0)
    await expect(page.getByTestId('geometry-state')).not.toHaveAttribute(
      'data-identities',
      identities,
    )
    await settleTableLayout(page)
    expect(await expectTableNativeLifecycle(expect, page, true)).toBe(initial)
    await press(page, 'geometry-refuse')
    await expect(page.getByTestId('geometry-state')).toHaveAttribute(
      'data-body',
      'unavailable',
    )
    await expect(page.getByTestId('geometry-name-a')).toHaveCount(0)
    await press(page, 'geometry-deliver')
    await press(page, 'geometry-replace')
    await press(page, 'geometry-old')
    await expect(page.getByTestId('geometry-state')).toHaveAttribute(
      'data-body',
      'rows',
    )
    await expect(shownByTestId(page, 'geometry-name-a')).toHaveText('Record a')
    await settleTableLayout(page)
    expect(await expectTableNativeLifecycle(expect, page, true)).toBe(initial)
    for (let cycle = 0; cycle < 3; cycle++) {
      await press(page, 'geometry-unmount')
      await expect(page.getByTestId('hilos-viewport-table')).toHaveCount(0)
      await settleTableLayout(page)
      await expectTableNativeLifecycle(expect, page, false)
      await press(page, 'geometry-mount')
      await expect(page.getByTestId('hilos-table-row-a')).toBeVisible()
      await settleTableLayout(page)
      expect(await expectTableNativeLifecycle(expect, page, true)).toBe(initial)
    }
  } finally {
    await info.attach('native-lifecycle', {
      body: await page.evaluate(() =>
        JSON.stringify(
          (
            window as unknown as { __tableLifecycle(): unknown }
          ).__tableLifecycle(),
        ),
      ),
      contentType: 'application/json',
    })
  }
})

test('G09 auto to fixed handoff preserves native connected boundaries', async ({
  page,
}, info) => {
  await press(page, 'geometry-unmount')
  await expect(page.getByTestId('hilos-viewport-table')).toHaveCount(0)
  await observed(
    page,
    info,
    'handoff',
    await watchTableHandoff(expect, page, 'geometry-body'),
    async () => {
      await press(page, 'geometry-mount')
      await expect(page.getByTestId('hilos-table-row-a')).toBeVisible()
    },
  )
})

test('G12 a table mounted right to left fixes its columns and takes a row update', async ({
  page,
}, info) => {
  await press(page, 'geometry-unmount')
  await expect(page.getByTestId('hilos-viewport-table')).toHaveCount(0)
  await page.getByTestId('geometry-rtl').check()
  await observed(
    page,
    info,
    'rtl-handoff',
    await watchTableHandoff(expect, page, 'geometry-body'),
    async () => {
      await press(page, 'geometry-mount')
      await expect(page.getByTestId('hilos-table-row-a')).toBeVisible()
    },
  )
  await press(page, 'geometry-badge')
  await expect(shownByTestId(page, 'geometry-badge-a')).toHaveText('Paused')
})

test('G13 a language or direction change under an open table refits its columns', async ({
  page,
}, info) => {
  // Allocation captures the native box read before the handoff watch replaces it.
  await observed(
    page,
    info,
    'column-tracks',
    await watchTableAllocation(expect, page, 'a', 'wide'),
    async (tracks) => {
      await observed(
        page,
        info,
        'language-handoff',
        await watchTableHandoff(expect, page, 'geometry-body'),
        async () => {
          await page.getByTestId('geometry-language').selectOption('de')
          await expect(
            shownByTestId(page, 'hilos-table-sort-name'),
          ).toContainText('Datensatzbezeichnung')
        },
      )
      await tracks.changed('tracks')
      await observed(
        page,
        info,
        'direction-handoff',
        await watchTableHandoff(expect, page, 'geometry-body'),
        async () => {
          await page.getByTestId('geometry-rtl').check()
          await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
        },
      )
    },
  )
})

test('B01/B03 first live archive actions fit their tracks and take native clicks and keyboard', async ({
  page,
}, info) => {
  await press(page, 'geometry-unmount')
  await page.getByTestId('geometry-icon-actions').check()
  await press(page, 'geometry-replace')
  await page.getByTestId('geometry-snapshot').selectOption('empty')
  await press(page, 'geometry-deliver')
  await expect(page.getByTestId('geometry-state')).toHaveAttribute(
    'data-body',
    'empty',
  )
  await press(page, 'geometry-mount')
  await expect(shownByTestId(page, 'hilos-table-empty')).toBeVisible()
  await settleTableLayout(page)
  const first = await watchTableFirstLive(
    expect,
    page,
    'geometry-body',
    ['geometry-details-a', 'geometry-restore-a', 'geometry-delete-a'],
    'data-controller',
  )
  try {
    await press(page, 'geometry-append')
    await expect(page.getByTestId('hilos-table-row-a')).toBeVisible()
    await settleTableLayout(page)
    await info.attach('first-live-bounds', {
      body: await first.evidence(),
      contentType: 'application/json',
    })
    await first.check()
    for (const action of ['details', 'restore', 'delete']) {
      const button = shownByTestId(page, `geometry-${action}-a`)
      await expect(button).toHaveAccessibleName(
        action === 'details'
          ? 'Details'
          : action === 'restore'
            ? 'Restore'
            : 'Delete',
      )
      await press(page, `geometry-${action}-a`)
      await expect(page.getByTestId('geometry-actions')).toContainText(
        `a:${action}`,
      )
    }
    await shownByTestId(page, 'geometry-details-a').focus()
    for (const action of ['details', 'restore', 'delete']) {
      await expect(shownByTestId(page, `geometry-${action}-a`)).toBeFocused()
      await page.keyboard.press('Enter')
      if (action !== 'delete') await page.keyboard.press('Tab')
    }
    await expect(page.getByTestId('geometry-actions')).toHaveText(
      'a:details,a:restore,a:delete,a:details,a:restore,a:delete',
    )
  } finally {
    await info.attach('first-live-history', {
      body: await first.history(),
      contentType: 'application/json',
    })
    await first.stop()
  }
  await observed(
    page,
    info,
    'first-live-retained',
    await watchTableAllocation(expect, page, 'a', 'wide'),
    async () => {
      await press(page, 'geometry-own')
      await retired(page, 'a')
      await page.getByTestId('geometry-target').selectOption('b')
      await press(page, 'geometry-append')
      await expect(page.getByTestId('hilos-table-row-b')).toBeVisible()
    },
  )
})

for (const focus of [
  'action',
  'disclosure',
  'detail',
  'other',
  'root',
] as const) {
  test(`B05 ${focus}: F8 removal restores only the departing active control`, async ({
    page,
  }) => {
    if (focus === 'root') {
      await press(page, 'geometry-no-search')
      await expect(page.getByTestId('hilos-table-search')).toHaveCount(0)
      await settleTableLayout(page)
    }
    if (focus === 'detail') {
      await page.getByTestId('geometry-detail').selectOption('expanded')
      await press(page, 'geometry-configure')
    }
    const id =
      focus === 'disclosure'
        ? 'hilos-table-expand-a'
        : focus === 'detail'
          ? 'geometry-detail-action-a'
          : focus === 'other'
            ? 'geometry-action-d'
            : 'geometry-action-a'
    const control = shownByTestId(page, id)
    await control.focus()
    await expect(control).toBeFocused()
    await expect(control).toHaveAccessibleName(
      focus === 'disclosure'
        ? 'Show details'
        : focus === 'detail'
          ? 'Detail action'
          : 'Inspect',
    )
    if (focus === 'disclosure') {
      await control.press('Enter')
      await expect(control).toHaveAttribute('aria-expanded', 'true')
    }
    if (focus === 'detail' || focus === 'disclosure') {
      const ids = await page
        .getByTestId('hilos-table-expand-a')
        .evaluateAll((nodes) =>
          nodes.map((node) => node.getAttribute('aria-controls')),
        )
      expect(ids).toHaveLength(2)
      expect(ids[0]).not.toBe(ids[1])
    }
    await page.keyboard.press('F8')
    await retired(page, 'a')
    await settleTableLayout(page)
    await expect(
      focus === 'other'
        ? control
        : page.getByTestId(
            focus === 'root' ? 'hilos-viewport-table' : 'hilos-table-search',
          ),
    ).toBeFocused()
    const root = page.getByTestId('hilos-viewport-table')
    await expect(
      root.getByRole('table', { name: 'Geometry records', exact: true }),
    ).toHaveCount(1)
    await expect(root.getByRole('list')).toHaveCount(0)
    await expectInertTableHolders(expect, page)
  })
}

for (const outcome of [
  'connected',
  'removed',
  'snapshot',
  'root',
  'external',
] as const) {
  test(`B05 modal ${outcome}: trap and return follow the live focus-return policy`, async ({
    page,
  }, info) => {
    if (outcome === 'root') {
      await press(page, 'geometry-no-search')
      await expect(page.getByTestId('hilos-table-search')).toHaveCount(0)
      await settleTableLayout(page)
    }
    const trigger = shownByTestId(page, 'geometry-action-a')
    const focus = await watchTableModalFocus(trigger)
    const modal = page.getByTestId('modal')
    try {
      await trigger.focus()
      await trigger.press('Enter')
      await expect(modal).toBeFocused()
      await expect(modal).toHaveAttribute('role', 'dialog')
      await expect(modal).toHaveAttribute('aria-modal', 'true')
      await expect(modal).toHaveAccessibleName('Inspect geometry record')
      expect((await focus.read()).openerConnected).toBe(true)
      if (outcome === 'snapshot') {
        await page
          .getByTestId('geometry-modal-snapshot')
          .evaluate((button: HTMLButtonElement) => button.click())
        await expect(shownByTestId(page, 'geometry-name-a')).toHaveText(
          'Fresh a',
        )
        await expect(modal).toBeFocused()
        const replaced = await focus.read()
        expect(replaced.openerConnected).toBe(false)
        expect(replaced.sameTrigger).toBe(false)
        expect(replaced.visibleTriggers).toBe(1)
        expect(replaced.rootConnected).toBe(true)
        expect(replaced.inDialog).toBe(true)
        await expect(shownByTestId(page, 'geometry-action-a')).toHaveAttribute(
          'data-hilos-focus-return',
          'inspect-geometry',
        )
      } else if (outcome !== 'connected') {
        await page
          .getByTestId('geometry-modal-remove')
          .evaluate((button: HTMLButtonElement) => button.click())
        await retired(page, 'a')
        expect((await focus.read()).openerConnected).toBe(false)
        await expect(modal).toBeFocused()
      }
      // The two fixture controls and SDK close control cycle at both ends.
      await page.getByTestId('geometry-modal-snapshot').focus()
      await page.keyboard.press('Tab')
      await expect(page.getByTestId('modal-close')).toBeFocused()
      await page.keyboard.press('Shift+Tab')
      await expect(page.getByTestId('geometry-modal-snapshot')).toBeFocused()
      if (outcome === 'external') {
        await page.getByTestId('geometry-position').focus()
        // Synthetic close ingress leaves the user's external focus untouched.
        await page
          .getByTestId('modal-close')
          .evaluate((button: HTMLButtonElement) => button.click())
      } else await page.keyboard.press('Escape')
      await expect(modal).toHaveCount(0)
      await expect(
        outcome === 'connected'
          ? trigger
          : outcome === 'snapshot'
            ? shownByTestId(page, 'geometry-action-a')
            : page.getByTestId(
                outcome === 'external'
                  ? 'geometry-position'
                  : outcome === 'root'
                    ? 'hilos-viewport-table'
                    : 'hilos-table-search',
              ),
      ).toBeFocused()
      expect((await focus.read()).inDialog).toBe(false)
    } finally {
      await info.attach(`modal-${outcome}`, {
        body: JSON.stringify(await focus.history(), null, 2),
        contentType: 'application/json',
      })
      await focus.dispose()
    }
  })
}

test.describe('declared Tiles view with synthetic ingress', () => {
  // Rows a, b and c carry a self-contained picture; d has none.
  const NEIGHBORS = KEYS.filter((key) => key !== 'b')

  // The optional fixture capability replaces the controller with one that
  // declares the views; the stored choice, if any, comes back by itself.
  async function declareTiles(page: Page): Promise<void> {
    const body = page.getByTestId('geometry-body')
    const previous = (await body.getAttribute('data-controller'))!
    await page.getByTestId('geometry-tiles').check()
    await expect(body).not.toHaveAttribute('data-controller', previous)
    await expect(page.getByTestId('geometry-state')).toContainText('g:live')
    await settleTableLayout(page)
  }

  async function chooseTiles(page: Page): Promise<void> {
    const tiles = shownByTestId(page, 'hilos-table-view-tiles')
    await tiles.focus()
    await tiles.press('Enter')
    await expect(tiles).toHaveAttribute('aria-pressed', 'true')
    await expect(page.getByTestId('geometry-state')).toHaveAttribute(
      'data-view',
      'tiles',
    )
    await settleTableLayout(page)
  }

  async function tileGone(page: Page, key: string): Promise<void> {
    await expectTableTileDeparture(expect, page, key, 'Removed', [
      `geometry-name-${key}`,
      `geometry-picture-${key}`,
      `geometry-text-${key}`,
      `geometry-badge-${key}`,
      `geometry-action-${key}`,
      `geometry-detail-${key}`,
      `geometry-detail-action-${key}`,
      `geometry-work-${key}`,
    ])
    await expect(page.getByTestId('geometry-state')).toContainText(
      `${key}:departed`,
    )
  }

  async function watchTiles(page: Page, rowKeys = KEYS) {
    return watchTableGeometry(expect, page, {
      bodyId: 'geometry-body',
      projection: 'tiles',
      rowKeys,
      lastKey: 'g',
    })
  }

  test('T01 keyboard view choice keeps the window and its intent through remount and F5 at the same URL', async ({
    page,
  }) => {
    const state = page.getByTestId('geometry-state')
    const root = page.getByTestId('hilos-viewport-table')
    const table = shownByTestId(page, 'hilos-table-view-table')
    const tiles = shownByTestId(page, 'hilos-table-view-tiles')
    const textToggle = shownByTestId(
      page
        .getByTestId('hilos-table-tile-a')
        .or(page.getByTestId('hilos-table-row-a')),
      'hilos-table-text-toggle',
    )
    const url = page.url()
    await declareTiles(page)
    await page.getByTestId('geometry-height-mode').selectOption('lines')
    const previous = (await page
      .getByTestId('geometry-body')
      .getAttribute('data-controller'))!
    await press(page, 'geometry-reading')
    await expect(page.getByTestId('geometry-body')).not.toHaveAttribute(
      'data-controller',
      previous,
    )
    await expect(state).toContainText('g:live')
    await settleTableLayout(page)

    await test.step('Tab and Enter choose Tiles without a request or a new address', async () => {
      await expect(table).toHaveAttribute('aria-pressed', 'true')
      await table.focus()
      await table.press('Tab')
      await expect(tiles).toBeFocused()
      await tiles.press('Enter')
      await expect(tiles).toHaveAttribute('aria-pressed', 'true')
      await expect(table).toHaveAttribute('aria-pressed', 'false')
      await expect(tiles).toBeFocused()
      await expect(state).toHaveAttribute('data-view', 'tiles')
      await expect(state).toHaveAttribute('data-requests', '0')
      expect(page.url()).toBe(url)
      await expect(
        root.getByRole('list', { name: 'Geometry records', exact: true }),
      ).toBeVisible()
      await expect(root.getByRole('table')).toHaveCount(0)
    })

    await test.step('the order menu takes a new order from the keyboard', async () => {
      await page.getByTestId('geometry-snapshot').selectOption('initial')
      const toggle = shownByTestId(page, 'hilos-table-order').getByTestId(
        'hilos-dropdown-toggle',
      )
      await toggle.focus()
      await toggle.press('ArrowDown')
      const opening = shownByTestId(page, 'hilos-table-order-opening')
      await expect(opening).toBeFocused()
      await opening.press('ArrowDown')
      const descending = shownByTestId(page, 'hilos-table-order-name-desc')
      await expect(descending).toBeFocused()
      await descending.press('Enter')
      await expect(toggle).toBeFocused()
      await expect(state).toHaveAttribute('data-body', 'loading')
      expect(
        JSON.parse((await state.getAttribute('data-descriptor'))!).sort,
      ).toEqual([{ field: 'name', direction: 'desc' }])
      await press(page, 'geometry-deliver')
      await expect(state).toHaveAttribute('data-body', 'rows')
      await expect(state).toHaveAttribute('data-requests', '1')
      await expect(toggle).toContainText('Name ↓')
      await expect(state).toHaveAttribute('data-view', 'tiles')
    })

    await test.step('selection, pending move, open detail, work and opened text stand on the tile', async () => {
      await shownByTestId(page, 'hilos-table-select-a').check()
      await page.getByTestId('geometry-pending').selectOption('move')
      await page.getByTestId('geometry-detail').selectOption('expanded')
      await number(page, 1)
      await press(page, 'geometry-configure')
      await press(page, 'geometry-work')
      await expect(state).toContainText('a:move')
      await expect(textToggle).toBeVisible()
      await textToggle.press('Enter')
      await expect(textToggle).toHaveAttribute('aria-expanded', 'true')
    })

    const attributes = [
      'data-identities',
      'data-selected',
      'data-descriptor',
      'data-requests',
      'data-range',
      'data-count',
      'data-body',
    ]
    const before = await Promise.all(
      attributes.map((name) => state.getAttribute(name)),
    )
    expect(before[1]).not.toBe('null')
    async function keeps(view: 'table' | 'tiles'): Promise<void> {
      await expect(state).toHaveAttribute('data-view', view)
      for (const [index, name] of attributes.entries())
        await expect(state).toHaveAttribute(name, before[index]!)
      await expect(state).toContainText('a:move')
      await expect(shownByTestId(page, 'hilos-table-select-a')).toBeChecked()
      await expect(shownByTestId(page, 'geometry-detail-a')).toBeVisible()
      await expect(shownByTestId(page, 'geometry-work-a')).toBeVisible()
      await expect(textToggle).toHaveAttribute('aria-expanded', 'true')
      expect(page.url()).toBe(url)
    }

    await test.step('Shift+Tab and Space return to the table, Tab and Enter to Tiles, focus staying on the pressed choice', async () => {
      await tiles.focus()
      await tiles.press('Shift+Tab')
      await expect(table).toBeFocused()
      await table.press('Space')
      await expect(table).toHaveAttribute('aria-pressed', 'true')
      await expect(table).toBeFocused()
      await keeps('table')
      await table.press('Tab')
      await expect(tiles).toBeFocused()
      await tiles.press('Enter')
      await expect(tiles).toHaveAttribute('aria-pressed', 'true')
      await expect(tiles).toBeFocused()
      await keeps('tiles')
    })

    await test.step('a remount draws the same tiles and intent with a reachable tile control', async () => {
      await press(page, 'geometry-unmount')
      await expect(root).toHaveCount(0)
      await press(page, 'geometry-mount')
      await expect(tiles).toHaveAttribute('aria-pressed', 'true')
      await keeps('tiles')
      const action = shownByTestId(
        page.getByTestId('hilos-table-tile-a'),
        'geometry-action-a',
      )
      await action.focus()
      await expect(action).toBeFocused()
    })

    await test.step('F5 at the same URL restores Tiles on the declared table', async () => {
      await page.reload()
      await expect(page.getByTestId('geometry-fixture')).toBeVisible()
      expect(page.url()).toBe(url)
      // Re-declare the optional fixture capability; the SDK binding restores the choice.
      await page.getByTestId('geometry-tiles').check()
      await expect(tiles).toHaveAttribute('aria-pressed', 'true')
      await expect(table).toHaveAttribute('aria-pressed', 'false')
      await expect(state).toHaveAttribute('data-view', 'tiles')
      await expect(state).toHaveAttribute('data-requests', '0')
      await expect(
        root.getByRole('list', { name: 'Geometry records', exact: true }),
      ).toBeVisible()
      const action = shownByTestId(
        page.getByTestId('hilos-table-tile-a'),
        'geometry-action-a',
      )
      await action.focus()
      await expect(action).toBeFocused()
    })

    // Sortable columns put the order menu of Table on the narrow screen alone, so
    // here the declared views are all that keeps the bar on a desktop.
    await test.step('with the view choice alone in its bar, Table keeps it on the desktop and it switches to Tiles and back without a request', async () => {
      const body = page.getByTestId('geometry-body')
      const previous = (await body.getAttribute('data-controller'))!
      await press(page, 'geometry-views-alone')
      await expect(body).not.toHaveAttribute('data-controller', previous)
      await expect(state).toContainText('g:live')
      for (const absent of [
        'hilos-table-search',
        'hilos-table-filters-open',
        'hilos-table-select-a',
      ])
        await expect(page.getByTestId(absent)).toHaveCount(0)
      await expect(tiles).toHaveAttribute('aria-pressed', 'true')
      await press(page, 'hilos-table-view-table')
      await expect(table).toHaveAttribute('aria-pressed', 'true')
      await expect(state).toHaveAttribute('data-view', 'table')
      await press(page, 'hilos-table-view-tiles')
      await expect(tiles).toHaveAttribute('aria-pressed', 'true')
      await expect(state).toHaveAttribute('data-view', 'tiles')
      await press(page, 'hilos-table-view-table')
      await expect(table).toHaveAttribute('aria-pressed', 'true')
      await expect(state).toHaveAttribute('data-view', 'table')
      await expect(state).toHaveAttribute('data-requests', '0')
      expect(page.url()).toBe(url)
    })
  })

  test('T02 a pictured tile keeps its used place and neighbors; completion, a fresh window and reuse release only their own', async ({
    page,
  }, info) => {
    const state = page.getByTestId('geometry-state')
    // Real ResizeObserver deliveries are recorded from the first document script.
    const callbacks = await watchTableGeometryCallbacks(page)
    await openTableFixture(
      expect,
      page,
      '/__table_geometry/index.html',
      'geometry-fixture',
    )
    await declareTiles(page)
    await chooseTiles(page)

    await test.step('tile a with a decoded picture opens its detail and live work', async () => {
      await page.getByTestId('geometry-detail').selectOption('expanded')
      await page.getByTestId('geometry-text').check()
      await press(page, 'geometry-configure')
      await press(page, 'geometry-work')
      await expect(shownByTestId(page, 'geometry-detail-a')).toBeVisible()
      await expect(shownByTestId(page, 'geometry-work-a')).toBeVisible()
      await info.attach('tile-picture-frames', {
        body: await expectTableTilePictures(
          expect,
          page,
          ['a', 'b', 'c'],
          ['d'],
        ),
        contentType: 'application/json',
      })
      await settleTableLayout(page)
    })

    await test.step('the live tile takes less space after work completes', async () => {
      await observed(
        page,
        info,
        'tiles-live-work-release',
        await watchTableAllocation(expect, page, 'a', 'tiles'),
        async (working) => {
          await press(page, 'geometry-complete')
          await expect(page.getByTestId('geometry-work-a')).toHaveCount(0)
          await settleTableLayout(page)
          await working.changed('extent', 'shrank')
        },
      )
    })

    await test.step('foreign removal and Apply keep its used place and every neighbor on each frame', async () => {
      await press(page, 'geometry-work')
      await expect(shownByTestId(page, 'geometry-work-a')).toBeVisible()
      await settleTableLayout(page)
      const identities = (await state.getAttribute('data-identities'))!
      await observed(
        page,
        info,
        'tiles-grid',
        await watchTiles(page),
        async (grid) =>
          observed(
            page,
            info,
            'tiles-used-allocation',
            await watchTableAllocation(expect, page, 'a', 'tiles'),
            async (allocation) => {
              await press(page, 'geometry-remove')
              await expect(state).toContainText('a:remove')
              // Pending removal retires the work payload, keeping its numeric room.
              await expect(page.getByTestId('geometry-work-a')).toHaveCount(0)
              await grid.check()
              await allocation.check()
              await press(page, 'hilos-table-apply')
              await tileGone(page, 'a')
              await expect(state).toHaveAttribute('data-identities', identities)
              // The departed work completes late and cannot shrink its room.
              await press(page, 'geometry-complete')
              await tileGone(page, 'a')
            },
          ),
      )
    })

    await test.step('a second tile can finish work and leave while its neighbor keeps its place', async () => {
      await page.getByTestId('geometry-target').selectOption('b')
      await press(page, 'geometry-work')
      await expect(shownByTestId(page, 'geometry-work-b')).toBeVisible()
      await settleTableLayout(page)
      await observed(
        page,
        info,
        'tiles-neighbors',
        await watchTiles(page, NEIGHBORS),
        async () =>
          observed(
            page,
            info,
            'tiles-finished-work',
            await watchTableAllocation(expect, page, 'b', 'tiles'),
            async () => {
              await press(page, 'geometry-complete')
              await expect(page.getByTestId('geometry-work-b')).toHaveCount(0)
              await settleTableLayout(page)
              await press(page, 'geometry-own')
              await tileGone(page, 'b')
            },
          ),
      )
    })

    await test.step('a fresh window releases the departed room; late callbacks of the old window leave it alone', async () => {
      const identities = (await state.getAttribute('data-identities'))!
      const old = await callbacks.capture()
      try {
        await observed(
          page,
          info,
          'tiles-fresh-window-release',
          await watchTableAllocation(expect, page, 'a', 'tiles'),
          async (released) => {
            await press(page, 'geometry-deliver')
            await expect(shownByTestId(page, 'geometry-name-a')).toHaveText(
              'Fresh a',
            )
            await expect(state).not.toHaveAttribute(
              'data-identities',
              identities,
            )
            await settleTableLayout(page)
            await released.changed('extent', 'shrank')
          },
        )
        await observed(
          page,
          info,
          'tiles-old-window-callbacks',
          await watchTiles(page),
          () => old.replay(expect),
        )
      } finally {
        await old.dispose()
      }
    })

    await test.step('own key reuse leaves the new occurrence to its own geometry and departure', async () => {
      await page.getByTestId('geometry-target').selectOption('a')
      const identities = (await state.getAttribute('data-identities'))!
      const previous = await callbacks.capture()
      try {
        await press(page, 'geometry-reuse')
        await expect(shownByTestId(page, 'geometry-name-a')).toHaveText(
          'Replacement a',
        )
        await expect(state).not.toHaveAttribute('data-identities', identities)
        await settleTableLayout(page)
        await observed(
          page,
          info,
          'tiles-old-occurrence-callbacks',
          await watchTiles(page),
          () => previous.replay(expect),
        )
      } finally {
        await previous.dispose()
      }
      await observed(
        page,
        info,
        'tiles-reused-departure',
        await watchTableAllocation(expect, page, 'a', 'tiles'),
        async () => {
          await press(page, 'geometry-own')
          await tileGone(page, 'a')
        },
      )
    })
  })

  test('T03 a modal opened from a tile returns focus to the tile, its replacement, search or the table', async ({
    page,
  }, info) => {
    const modal = page.getByTestId('modal')
    const action = () =>
      shownByTestId(page.getByTestId('hilos-table-tile-a'), 'geometry-action-a')
    await declareTiles(page)
    await chooseTiles(page)

    // Natively opened from the tile's marked action; the watch only reads focus.
    async function inspect(
      name: string,
      run: (
        focus: Awaited<ReturnType<typeof watchTableModalFocus>>,
      ) => Promise<void>,
    ): Promise<void> {
      const trigger = action()
      const focus = await watchTableModalFocus(trigger)
      try {
        await trigger.focus()
        await trigger.press('Enter')
        await expect(modal).toBeFocused()
        await expect(modal).toHaveAccessibleName('Inspect geometry record')
        expect((await focus.read()).openerConnected).toBe(true)
        await run(focus)
        expect((await focus.read()).inDialog).toBe(false)
      } finally {
        await info.attach(`tiles-modal-${name}`, {
          body: JSON.stringify(await focus.history(), null, 2),
          contentType: 'application/json',
        })
        await focus.dispose()
      }
    }

    // The fixture's own controls inside the dialog and the SDK close control.
    async function trapped(): Promise<void> {
      await page.getByTestId('geometry-modal-snapshot').focus()
      await page.keyboard.press('Tab')
      await expect(page.getByTestId('modal-close')).toBeFocused()
      await page.keyboard.press('Shift+Tab')
      await expect(page.getByTestId('geometry-modal-snapshot')).toBeFocused()
    }

    async function closed(target: Locator): Promise<void> {
      await page.keyboard.press('Escape')
      await expect(modal).toHaveCount(0)
      await expect(target).toBeVisible()
      await expect(target).toBeFocused()
    }

    await test.step('closing over an unchanged tile returns to its opener', async () => {
      await inspect('connected', async () => {
        await trapped()
        await closed(action())
      })
    })

    await test.step('a snapshot replacing the tile returns to its marked replacement in Tiles', async () => {
      await inspect('replacement', async (focus) => {
        await press(page, 'geometry-modal-snapshot')
        await expect(shownByTestId(page, 'geometry-name-a')).toHaveText(
          'Fresh a',
        )
        const replaced = await focus.read()
        expect(replaced.openerConnected).toBe(false)
        expect(replaced.visibleTriggers).toBe(1)
        expect(replaced.inDialog).toBe(true)
        await trapped()
        await closed(action())
      })
    })

    await test.step('a removal from the dialog returns to search', async () => {
      await inspect('removed', async (focus) => {
        await press(page, 'geometry-modal-remove')
        await tileGone(page, 'a')
        await expect(page.getByTestId('geometry-modal-remove')).toBeFocused()
        expect((await focus.read()).openerConnected).toBe(false)
        await trapped()
        await closed(page.getByTestId('hilos-table-search'))
      })
    })

    await test.step('without search a removal returns to the table root', async () => {
      await press(page, 'geometry-no-search')
      await expect(page.getByTestId('hilos-table-search')).toHaveCount(0)
      await expect(page.getByTestId('geometry-state')).toHaveAttribute(
        'data-view',
        'tiles',
      )
      await expect(page.getByTestId('geometry-state')).toContainText('a:live')
      await settleTableLayout(page)
      await inspect('root', async () => {
        await press(page, 'geometry-modal-remove')
        await tileGone(page, 'a')
        await trapped()
        await closed(page.getByTestId('hilos-viewport-table'))
      })
    })
  })

  test('T07 wide tracks survive hidden picture load and tile-only view changes', async ({
    page,
  }, info) => {
    await declareTiles(page)
    await info.attach('wide-wrapping-condition', {
      body: await expectTableWrappingStress(
        expect,
        page,
        'geometry-name-b',
        'geometry-name-a',
        'geometry-text-d',
      ),
      contentType: 'application/json',
    })

    const state = page.getByTestId('geometry-state')
    const allocation = await watchTableAllocation(
      expect,
      page,
      'b',
      'wide',
      false,
      'd',
    )
    let identities = ''
    let requests = ''
    try {
      await observed(
        page,
        info,
        'wide-tracks-across-tiles',
        await watchTableColumnTracks(expect, page, {
          bodyId: 'geometry-body',
          rowKeys: ['a', 'c', ...SURVIVORS, 'g'],
        }),
        async (wide) => {
          await page.getByTestId('geometry-target').selectOption('b')
          await press(page, 'geometry-remove')
          await expect(state).toContainText('b:remove')
          await wide.check()
          await press(page, 'hilos-table-apply')
          await retired(page, 'b')

          // Keep another foreign removal pending beside the applied placeholder.
          await page.getByTestId('geometry-target').selectOption('a')
          await press(page, 'geometry-remove')
          await expect(state).toContainText('a:remove')
          identities = (await state.getAttribute('data-identities'))!
          requests = (await state.getAttribute('data-requests'))!
          await expect(page.getByTestId('hilos-table-tiles')).toBeHidden()
          await info.attach('hidden-native-picture-load', {
            body: await reloadTableTilePicture(page, 'c'),
            contentType: 'application/json',
          })
          await settleTableLayout(page)
          await wide.check()

          await chooseTiles(page)
          await tileGone(page, 'b')
          await expect(state).toContainText('a:remove')
          await info.attach('isolated-tile-grid-change', {
            body: await setTableTileColumns(expect, page, 2),
            contentType: 'application/json',
          })
          await press(page, 'hilos-table-view-table')
          await expect(state).toHaveAttribute('data-view', 'table')
          await settleTableLayout(page)
          await retired(page, 'b')
          await expect(state).toContainText('a:remove')
          await expect(state).toHaveAttribute('data-identities', identities)
          await expect(state).toHaveAttribute('data-requests', requests)
          await expect(shownByTestId(page, 'hilos-table-apply')).toBeEnabled()
        },
      )

      // The normal replacement window is where the old geometry may be released.
      await press(page, 'geometry-window')
      await expect(state).toHaveAttribute('data-body', 'loading')
      await press(page, 'geometry-deliver')
      await expect(state).toContainText('b:live')
      await expect(state).toContainText('a:live')
      await expect(shownByTestId(page, 'geometry-name-b')).toHaveText('Fresh b')
      await expect(page.getByTestId('hilos-table-placeholder')).toHaveCount(0)
      await expect(state).not.toHaveAttribute('data-identities', identities)
      await settleTableLayout(page)
      await allocation.changed('tracks')
      await allocation.changed('liveHeight', 'shrank')
    } finally {
      await allocation.stop()
      await info.attach('wide-fresh-window-release', {
        body: await allocation.evidence(),
        contentType: 'application/json',
      })
    }
  })
})

test.describe('public SDK declared text reading with synthetic ingress', () => {
  async function reading(
    page: Page,
    policy: TableTextPolicy | { readonly mode: 'default' },
    content: 'text' | 'parts' = 'text',
  ): Promise<void> {
    await page.getByTestId('geometry-height-mode').selectOption(policy.mode)
    if (policy.mode === 'lines')
      await page
        .getByTestId('geometry-lines')
        .selectOption(String(policy.count))
    if (policy.mode === 'height')
      await page.getByTestId('geometry-rem').selectOption(String(policy.rem))
    await page.getByTestId('geometry-height-content').selectOption(content)
    const previous = await page
      .getByTestId('geometry-body')
      .getAttribute('data-controller')
    await press(page, 'geometry-reading')
    await expect(page.getByTestId('geometry-body')).not.toHaveAttribute(
      'data-controller',
      previous!,
    )
    await expect(page.getByTestId('geometry-state')).toContainText('g:live')
    await settleTableLayout(page)
  }

  async function textEvidence(
    page: Page,
    info: TestInfo,
    key: string,
    policy: TableTextPolicy,
    expanded = false,
    overflow = false,
  ): Promise<void> {
    await info.attach(`${key}-${policy.mode}-${expanded ? 'open' : 'closed'}`, {
      body: await expectTableTextGeometry(
        expect,
        page,
        key,
        policy,
        expanded,
        overflow,
      ),
      contentType: 'application/json',
    })
  }

  for (const content of ['text', 'parts'] as const) {
    for (const mode of ['default', 'content'] as const) {
      test(`H01 ${mode}/${content}: intrinsic values wrap fully without a reading holder or control`, async ({
        page,
      }, info) => {
        await reading(page, { mode }, content)
        for (const key of ['a', 'b', 'c', 'd', 'e'])
          await textEvidence(page, info, key, { mode: 'content' })
        await expectTableIntrinsicRows(expect, page, 'a', 'b')
        await expect(tableTextRegion(page, 'a')).toContainText(
          'LAST READABLE LINE',
        )
        await expect(page.getByTestId('hilos-table-text-toggle')).toHaveCount(0)
      })
    }
  }

  const PRESETS: readonly TableTextPolicy[] = [
    ...[1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12].map((count) => ({
      mode: 'lines' as const,
      count,
    })),
    ...[2, 3, 4.5, 6, 9, 12].map((rem) => ({ mode: 'height' as const, rem })),
  ]
  for (const content of ['text', 'parts'] as const) {
    for (const policy of PRESETS) {
      test(`H02 ${content}/${JSON.stringify(policy)}: shipped reserve holds equally for long, short and empty values`, async ({
        page,
      }, info) => {
        await reading(page, policy, content)
        await textEvidence(page, info, 'a', policy, false, true)
        for (const key of ['b', 'c']) {
          await textEvidence(page, info, key, policy)
          await expect(tableTextToggle(page, key)).toHaveCount(0)
        }
        await expectTableTextControl(expect, page, 'a', false)
      })
    }
  }

  test('H02 live declaration changes replace the controller and settle the new reading policy', async ({
    page,
  }, info) => {
    await reading(page, { mode: 'lines', count: 3 })
    await tableTextToggle(page, 'a').click()
    await expectTableTextControl(expect, page, 'a', true)
    const declarations = [
      ['geometry-lines', '12', { mode: 'lines', count: 12 }],
      ['geometry-height-mode', 'height', { mode: 'height', rem: 4.5 }],
      ['geometry-rem', '6', { mode: 'height', rem: 6 }],
      ['geometry-height-content', 'parts', { mode: 'height', rem: 6 }],
      ['geometry-height-mode', 'content', { mode: 'content' }],
      ['geometry-height-mode', 'default', { mode: 'content' }],
    ] as const
    for (const [id, value, policy] of declarations) {
      await test.step(`${id} becomes ${value}`, async () => {
        const body = page.getByTestId('geometry-body')
        const previous = await body.getAttribute('data-controller')
        await page.getByTestId(id).selectOption(value)
        await expect(body).not.toHaveAttribute('data-controller', previous!)
        await expect(page.getByTestId('geometry-state')).toContainText('g:live')
        await settleTableLayout(page)
        await textEvidence(
          page,
          info,
          'a',
          policy,
          false,
          policy.mode !== 'content',
        )
        await textEvidence(page, info, 'b', policy)
        await textEvidence(page, info, 'c', policy)
        if (policy.mode === 'content')
          await expect(page.getByTestId('hilos-table-text-toggle')).toHaveCount(
            0,
          )
        else await expectTableTextControl(expect, page, 'a', false)
      })
    }
  })

  const BOUNDARIES: readonly TableTextPolicy[] = [
    { mode: 'lines', count: 1 },
    { mode: 'lines', count: 3 },
    { mode: 'lines', count: 12 },
    { mode: 'height', rem: 4.5 },
  ]
  for (const content of ['text', 'parts'] as const) {
    for (const policy of BOUNDARIES) {
      test(`H03 ${content}/${JSON.stringify(policy)}: newline/token reading preserves tracks, chrome and independent detail`, async ({
        page,
      }, info) => {
        await reading(page, policy, content)
        const room = await watchTableTextRoom(page, 'b')
        const inline = await watchTableTextInline(expect, page, 'b')
        await page.getByTestId('geometry-target').selectOption('b')
        await page.getByTestId('geometry-payload').selectOption('long')
        await observed(
          page,
          info,
          'overflow-arrival',
          await watch(page),
          async () => {
            await press(page, 'geometry-value')
            await expectTableTextControl(expect, page, 'b', false)
            await settleTableLayout(page)
            await room.unchanged()
            await inline.unchanged()
          },
        )
        for (const key of ['a', 'd', 'e']) {
          await textEvidence(page, info, key, policy, false, true)
          const region = tableTextRegion(page, key)
          const plain = (await region.textContent())!
          const track = await watchTableTextInline(expect, page, key)
          const toggle = tableTextToggle(page, key)
          await toggle.click()
          await expectTableTextControl(expect, page, key, true)
          await settleTableLayout(page)
          await textEvidence(page, info, key, policy, true)
          await track.unchanged()
          expect(
            (await page
              .getByTestId(`hilos-table-row-${key}`)
              .textContent())!.split(plain).length - 1,
            'one live plain value in the visible record',
          ).toBe(1)
          expect(await region.ariaSnapshot()).toContain(
            key === 'e' ? 'ENDTOKEN' : 'LAST READABLE LINE',
          )
          if (key === 'd')
            expect(plain).toBe(
              `${Array.from({ length: 16 }, (_, index) => `Explicit line ${index + 1}`).join('\n')}\nLAST READABLE LINE`,
            )
          if (content === 'parts')
            await expectTableTextParts(expect, page, key, [
              `geometry-text-badge-${key}`,
              `geometry-text-link-${key}`,
              `geometry-text-action-${key}`,
            ])
          await toggle.click()
          await expectTableTextControl(expect, page, key, false)
          await settleTableLayout(page)
          await textEvidence(page, info, key, policy, false, true)
          await track.unchanged()
          if (content === 'parts')
            await expectTableTextParts(expect, page, key, [
              `geometry-text-badge-${key}`,
              `geometry-text-link-${key}`,
              `geometry-text-action-${key}`,
            ])
          await info.attach(`${key}-reading-tracks`, {
            body: await track.evidence(),
            contentType: 'application/json',
          })
        }
        await expect(page.getByTestId('geometry-actions')).toHaveText(
          'No actions',
        )
        await expect(page.getByTestId('geometry-state')).toHaveAttribute(
          'data-selected',
          'null',
        )
        await expect(page.getByTestId('geometry-state')).toHaveAttribute(
          'data-requests',
          '0',
        )
        await expect(page.getByTestId('modal')).toHaveCount(0)
        await expect(page.getByTestId('geometry-detail-a')).toHaveCount(0)
        await page.getByTestId('geometry-target').selectOption('a')
        await page.getByTestId('geometry-detail').selectOption('expanded')
        await press(page, 'geometry-configure')
        await expect(shownByTestId(page, 'geometry-detail-a')).toBeVisible()
        await expectTableTextControl(expect, page, 'a', false)
        await tableTextToggle(page, 'a').click()
        await expectTableTextControl(expect, page, 'a', true)
        await expect(shownByTestId(page, 'geometry-detail-a')).toBeVisible()
        await page.getByTestId('geometry-detail').selectOption('collapsed')
        await press(page, 'geometry-configure')
        await expect(page.getByTestId('geometry-detail-a')).toHaveCount(0)
        await expectTableTextControl(expect, page, 'a', true)
        if (content === 'parts') {
          const hidden = page.getByTestId('hilos-table-row-f')
          await expect(hidden.getByTestId('hilos-hidden')).toBeVisible()
          await expect(hidden).not.toContainText('[object Object]')
          await expect(
            hidden.getByTestId('hilos-table-text-toggle'),
          ).toHaveCount(0)
          await expectTableTextParts(expect, page, 'f', [
            'hilos-hidden',
            'geometry-text-badge-f',
            'geometry-text-link-f',
            'geometry-text-action-f',
          ])
          await markDocument(page)
          await shownByTestId(page, 'geometry-text-link-a').click()
          await expect(page).toHaveURL(/\/index.html#geometry-reading-note$/)
          await expectDocumentUnchanged(expect, page)
          await shownByTestId(page, 'geometry-text-action-a').click()
          await expect(page.getByTestId('geometry-actions')).toHaveText(
            'a:text',
          )
          await expectTableTextControl(expect, page, 'a', true)
        }
        await info.attach('overflow-arrival-tracks', {
          body: await inline.evidence(),
          contentType: 'application/json',
        })
      })
    }
  }

  for (const content of ['text', 'parts'] as const) {
    test(`H04 ${content}: native Enter/Space and live shortening keep the same focused reading button until blur`, async ({
      page,
    }, info) => {
      const policy = { mode: 'lines', count: 3 } as const
      await reading(page, policy, content)
      // Prepare the live update before focus enters the actual SDK button.
      await page.getByTestId('geometry-target').selectOption('a')
      await page.getByTestId('geometry-payload').selectOption('short')
      const toggle = tableTextToggle(page, 'a')
      const room = await watchTableTextRoom(page, 'a')
      await toggle.focus()
      const button = await toggle.elementHandle()
      try {
        await toggle.press('Enter')
        await expectTableTextControl(expect, page, 'a', true)
        await expect(toggle).toBeFocused()
        await settleTableLayout(page)
        await textEvidence(page, info, 'a', policy, true)
        await toggle.press('Space')
        await expectTableTextControl(expect, page, 'a', false)
        await expect(toggle).toBeFocused()
        await toggle.press('Space')
        await expectTableTextControl(expect, page, 'a', true)
        await toggle.press('F9')
        await expect(tableTextRegion(page, 'a')).toHaveText('Short value')
        await expectTableTextControl(expect, page, 'a', true)
        await expect(toggle).toBeFocused()
        await settleTableLayout(page)
        await textEvidence(page, info, 'a', policy, true)
        await toggle.press('Enter')
        await expectTableTextControl(expect, page, 'a', false)
        await settleTableLayout(page)
        await expect(toggle).toBeFocused()
        expect(
          await toggle.evaluate((node, before) => node === before, button),
        ).toBe(true)
        await room.unchanged()
        await textEvidence(page, info, 'a', policy)
        await page.getByTestId('geometry-payload').focus()
        await expect(toggle).toHaveCount(0)
        await expect(page.getByTestId('geometry-payload')).toBeFocused()
        await room.unchanged()
        await expect(page.getByTestId('geometry-actions')).toHaveText(
          'No actions',
        )
        await expect(page.getByTestId('geometry-state')).toHaveAttribute(
          'data-selected',
          'null',
        )
        await expect(page.getByTestId('geometry-state')).toHaveAttribute(
          'data-requests',
          '0',
        )
        await expect(page.getByTestId('modal')).toHaveCount(0)
      } finally {
        await button!.dispose()
      }
    })

    test(`H06 height/${content}: stylesheet-only natural font changes invalidate overflow while the rem cap stays fixed`, async ({
      page,
    }, info) => {
      const policy = { mode: 'height', rem: 4.5 } as const
      await reading(page, policy, content)
      const region = tableTextRegion(page, 'b')
      const toggle = tableTextToggle(page, 'b')
      const cap = await watchHeight(region)
      const tracks = await watchTableTextInline(expect, page, 'b')
      await expect(toggle).toHaveCount(0)
      await textEvidence(page, info, 'b', policy)
      // A head stylesheet alone changes natural glyph metrics: no DOM nudge,
      // synthetic resize, or explicit measurement request on the clipped cap.
      await setTableEnvironment(page, {
        kind: 'text-font',
        size: 48,
        lineHeight: 2,
      })
      await expectTableTextControl(expect, page, 'b', false)
      await settleTableLayout(page)
      await cap.unchanged()
      await tracks.unchanged()
      await textEvidence(page, info, 'b', policy, false, true)
      await setTableEnvironment(page, {
        kind: 'text-font',
        size: 16,
        lineHeight: 1.5,
      })
      await expect(toggle).toHaveCount(0)
      await settleTableLayout(page)
      await cap.unchanged()
      await textEvidence(page, info, 'b', policy)
      await setTableEnvironment(page, {
        kind: 'text-font',
        size: 96,
        lineHeight: 2,
      })
      await expectTableTextControl(expect, page, 'b', false)
      await toggle.focus()
      const button = await toggle.elementHandle()
      try {
        await toggle.press('Enter')
        await expectTableTextControl(expect, page, 'b', true)
        await settleTableLayout(page)
        await textEvidence(page, info, 'b', policy, true)
        await setTableEnvironment(page, {
          kind: 'text-font',
          size: 16,
          lineHeight: 1.5,
        })
        await settleTableLayout(page)
        await expectTableTextControl(expect, page, 'b', true)
        await expect(toggle).toBeFocused()
        await textEvidence(page, info, 'b', policy, true)
        await toggle.press('Space')
        await expectTableTextControl(expect, page, 'b', false)
        await settleTableLayout(page)
        await expect(toggle).toBeFocused()
        expect(
          await toggle.evaluate((node, before) => node === before, button),
        ).toBe(true)
        await cap.unchanged()
        await tracks.unchanged()
        await page.getByTestId('geometry-height-content').focus()
        await expect(toggle).toHaveCount(0)
        await textEvidence(page, info, 'b', policy)
      } finally {
        await button!.dispose()
      }
      await info.attach('stylesheet-invalidation-tracks', {
        body: await tracks.evidence(),
        contentType: 'application/json',
      })
    })

    test(`H06 ${content}: root font, desktop container, spacing and late font update the live reading window`, async ({
      page,
    }, info) => {
      const policy = { mode: 'height', rem: 4.5 } as const
      await reading(page, policy, content)
      await textEvidence(page, info, 'b', policy)
      await setTableEnvironment(page, { kind: 'font', size: 20 })
      await settleTableLayout(page)
      await textEvidence(page, info, 'b', policy)
      await setTableEnvironment(page, { kind: 'container', narrow: true })
      await setTableEnvironment(page, { kind: 'spacing', enabled: true })
      await info.attach('late-font-condition', {
        body: await loadLateTableFont(
          expect,
          page,
          'geometry-body',
          'geometry-name-b',
        ),
        contentType: 'application/json',
      })
      await settleTableLayout(page)
      await textEvidence(page, info, 'a', policy, false, true)
      await tableTextToggle(page, 'a').click()
      await expectTableTextControl(expect, page, 'a', true)
      await settleTableLayout(page)
      await textEvidence(page, info, 'a', policy, true)
    })
  }

  for (const content of ['text', 'parts'] as const) {
    for (const ingress of ['own', 'foreign Apply'] as const) {
      test(`H06/G03 ${content}/${ingress}: departure captures expanded reading, detail and work before retiring their DOM`, async ({
        page,
      }, info) => {
        const policy = { mode: 'lines', count: 3 } as const
        await reading(page, policy, content)
        await page.getByTestId('geometry-target').selectOption('a')
        await page.getByTestId('geometry-detail').selectOption('expanded')
        await press(page, 'geometry-configure')
        await press(page, 'geometry-work')
        await expect(shownByTestId(page, 'geometry-detail-a')).toBeVisible()
        await expect(shownByTestId(page, 'geometry-work-a')).toBeVisible()
        await expectTableProgressCoverage(expect, page, 'a', 'geometry-text-a')
        await settleTableLayout(page)
        await textEvidence(page, info, 'a', policy, false, true)
        const plain = (await tableTextRegion(page, 'a').textContent())!

        for (const [step, expanded] of [true, false, true].entries()) {
          await test.step(`${step + 1}: ${expanded ? 'expand grows' : 'collapse shrinks'} the complete live allocation`, async () => {
            const allocation = await watchTableAllocation(
              expect,
              page,
              'a',
              'wide',
            )
            try {
              await tableTextToggle(page, 'a').click()
              await expectTableTextControl(expect, page, 'a', expanded)
              await settleTableLayout(page)
              await allocation.changed('extent', expanded ? 'grew' : 'shrank')
              await textEvidence(page, info, 'a', policy, expanded, !expanded)
              await expect(tableTextRegion(page, 'a')).toHaveText(plain)
              await expect(
                shownByTestId(page, 'geometry-detail-a'),
              ).toBeVisible()
              await expect(shownByTestId(page, 'geometry-work-a')).toBeVisible()
            } finally {
              await allocation.stop()
              await info.attach(`reading-allocation-${step + 1}`, {
                body: await allocation.evidence(),
                contentType: 'application/json',
              })
            }
          })
        }
        expect(await tableTextRegion(page, 'a').ariaSnapshot()).toContain(
          'LAST READABLE LINE',
        )
        if (content === 'parts')
          await expectTableTextParts(expect, page, 'a', [
            'geometry-text-badge-a',
            'geometry-text-link-a',
            'geometry-text-action-a',
          ])

        const allocation = await watchTableAllocation(expect, page, 'a', 'wide')
        const stable = await watch(page)
        try {
          await test.step('the first placeholder preserves every boundary and only numerical space', async () => {
            if (ingress === 'foreign Apply') {
              await press(page, 'geometry-remove')
              await expect(page.getByTestId('geometry-state')).toContainText(
                'a:remove',
              )
              await expect(tableTextRegion(page, 'a')).toHaveText(plain)
              await expectTableTextControl(expect, page, 'a', true)
              await textEvidence(page, info, 'a', policy, true)
              await expect(
                shownByTestId(page, 'geometry-detail-a'),
              ).toBeVisible()
              // Pending removal retires the work payload, keeping its numeric room.
              await expect(page.getByTestId('geometry-work-a')).toHaveCount(0)
              if (content === 'parts')
                await expectTableTextParts(expect, page, 'a', [
                  'geometry-text-badge-a',
                  'geometry-text-link-a',
                  'geometry-text-action-a',
                ])
              await stable.check()
              await allocation.check()
              await press(page, 'geometry-apply')
            } else await press(page, 'geometry-own')
            await retired(page, 'a')
            await settleTableLayout(page)
            await stable.check()
            await allocation.check()
            await stable.stop()
          })

          await test.step('font, spacing, container and late work completion cannot shrink the retained footprint', async () => {
            for (const change of [
              { kind: 'font', size: 24 },
              { kind: 'spacing', enabled: true },
              { kind: 'container', narrow: true },
            ] as const) {
              await setTableEnvironment(page, change, 'geometry-body')
              await settleTableLayout(page)
              await allocation.check()
            }
            await press(page, 'geometry-complete')
            await settleTableLayout(page)
            await allocation.check()
            await retired(page, 'a')
          })
        } finally {
          await stable.stop()
          await allocation.stop()
          await info.attach('expanded-departure-boundaries', {
            body: await stable.evidence(),
            contentType: 'application/json',
          })
          await info.attach('expanded-departure-retention', {
            body: await allocation.evidence(),
            contentType: 'application/json',
          })
        }
      })
    }
  }
})
