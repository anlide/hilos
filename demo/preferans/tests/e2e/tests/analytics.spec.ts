import { expect, test } from '../test.js'

import {
  ANALYTICS_SESSION_LIST_PATH,
  analyticsBrowserSessionPath,
  analyticsPeopleViewports,
  analyticsPeriodHolds,
  analyticsPersonSeenTs,
  analyticsPersonLink,
  analyticsSessionLink,
  analyticsSessionListCell,
  analyticsSessionListViewports,
  deliveryObject,
  expectAnalyticsBrowserSessionHead,
  expectAnalyticsDashboardCard,
  expectAnalyticsOverview,
  expectAnalyticsOverviewTiles,
  expectAnalyticsPeopleFacets,
  expectAnalyticsPeoplePerson,
  expectAnalyticsPeopleWindow,
  expectAnalyticsPersonNavigation,
  expectAnalyticsPersonSession,
  expectAnalyticsSectionHead,
  expectAnalyticsSessionListFacets,
  expectAnalyticsSessionListRow,
  expectAnalyticsSessionListWindow,
  login,
  openSignIn,
  PASSWORD,
  readAnalyticsOverviewSnapshot,
  uniqueEmail,
  waitAnalyticsBrowserSession,
  watchDeliveryFrames,
  watchSocketFrames,
  type SocketFrame,
  expectPageReady,
  gotoPage,
  grantAdminToSelf,
  timeZoneContextOptions,
  zoneClearOfMidnight,
} from '../../../../../framework/frontend/e2e/index.js'
import { createStandCommandChannel } from '../../../../../framework/frontend/scripts/standCommand.mjs'
import { seedTestUser } from '../../../../../framework/frontend/scripts/testUser.mjs'
import { AUTH_ACTION_LOGIN } from '../../../../../framework/frontend/core/src/auth/authProtocol.js'

const sendCommand = createStandCommandChannel({ timeoutMs: 5_000 })

test.use({ timezoneId: 'Asia/Kathmandu' })

test('opens the Analytics overview tiles from the admin dashboard and keeps their Period in the Browser sessions address', async ({
  page,
}) => {
  const frames: SocketFrame[] = []
  const observer = watchSocketFrames(page, (frame) => frames.push(frame))
  const delivery = watchDeliveryFrames(page)
  try {
    await grantAdminToSelf(expect, page)
    await gotoPage(expect, page, '/hilos')

    await expectAnalyticsDashboardCard(expect, page)
    const browserTimeZone = await page.evaluate(
      () => Intl.DateTimeFormat().resolvedOptions().timeZone,
    )
    const overviewOpening = frames.length
    await page.getByTestId('dashboard-card-hilos_analytics').click()
    await expectPageReady(expect, page)
    await expectAnalyticsOverview(expect, page, 'angular')

    await test.info().attach('analytics-overview-frames', {
      body: JSON.stringify(frames.slice(overviewOpening), null, 2),
      contentType: 'application/json',
    })
    const snapshot = readAnalyticsOverviewSnapshot(
      frames.slice(overviewOpening),
    )

    await expectAnalyticsOverviewTiles(expect, page, snapshot, browserTimeZone)

    const period = page.getByTestId('hilos-table-filter-period')
    const subscriptions = () =>
      delivery.sent
        .map(({ wire }) => deliveryObject(wire))
        .filter(
          (wire) =>
            wire.type === 'page_subscribe' &&
            wire.page === 'hilos_analytics_browser_sessions',
        )
    let opening = 0
    await test.step('each count opens Browser sessions on its own Period', async () => {
      // Each real tile owns a calendar address; its snapshot is not sent as list context.
      for (const [tile, value] of [
        ['week', 'this-week'],
        ['day', 'today'],
        ['hour', 'this-hour'],
      ] as const) {
        opening = delivery.sent.length
        await page.getByTestId(`hilos-analytics-visitors-${tile}-link`).click()
        await expect(page).toHaveURL(`${ANALYTICS_SESSION_LIST_PATH}/${value}`)
        await expectPageReady(expect, page)
        await expectAnalyticsSessionListWindow(
          expect,
          page,
          delivery,
          value,
          opening,
        )
        expect(
          analyticsSessionListViewports(delivery).filter(
            (request) => delivery.sent.indexOf(request) >= opening,
          ),
        ).toHaveLength(1)
        await page.getByTestId('hilos-page-tab-hilos_analytics').click()
        await expect(page).toHaveURL('/hilos/analytics')
        await expectPageReady(expect, page)
      }
    })

    await test.step('Period and Reset rewrite the address on the same subscription', async () => {
      opening = delivery.sent.length
      await page
        .getByTestId('hilos-page-tab-hilos_analytics_browser_sessions')
        .click()
      await expect(page).toHaveURL(ANALYTICS_SESSION_LIST_PATH)
      await expectPageReady(expect, page)
      const today = await expectAnalyticsSessionListWindow(
        expect,
        page,
        delivery,
        'today',
        opening,
      )
      const before = subscriptions().length
      for (const [option, selection, caption] of [
        ['2', 'this-week', 'This week'],
        ['-1', undefined, 'Any time'],
        ['0', 'this-hour', 'This hour'],
      ] as const) {
        opening = delivery.sent.length
        await period.getByTestId('hilos-dropdown-toggle').click()
        await period.getByTestId(`hilos-dropdown-option-${option}`).click()
        await expect(period.getByTestId('hilos-dropdown-menu')).toBeHidden()
        const window = await expectAnalyticsSessionListWindow(
          expect,
          page,
          delivery,
          selection,
          opening,
        )
        expect(window.request.filter).toEqual({
          ...today.context,
          ...(selection ? { period: selection } : {}),
        })
        await expect(page).toHaveURL(
          `${ANALYTICS_SESSION_LIST_PATH}/${selection ?? 'any-time'}`,
        )
        await expect(period.getByTestId('hilos-dropdown-toggle')).toHaveText(
          `Period: ${caption}`,
        )
        expect(subscriptions()).toHaveLength(before)
      }
      opening = delivery.sent.length
      await page.getByTestId('hilos-table-filter-reset').click()
      const reset = await expectAnalyticsSessionListWindow(
        expect,
        page,
        delivery,
        undefined,
        opening,
      )
      expect(reset.request.filter).toEqual(today.context)
      await expect(page).toHaveURL(`${ANALYTICS_SESSION_LIST_PATH}/any-time`)
      await expect(period.getByTestId('hilos-dropdown-toggle')).toHaveText(
        'Period: Any time',
      )
      await expect(page.getByTestId('hilos-table-filter-badge')).toHaveCount(0)
      expect(subscriptions()).toHaveLength(before)
    })

    await test.step('F5, Back, Forward and an unknown tail keep the addressed Period', async () => {
      const before = subscriptions().length
      opening = delivery.sent.length
      await page.reload()
      await expectPageReady(expect, page)
      await expectAnalyticsSessionListWindow(
        expect,
        page,
        delivery,
        undefined,
        opening,
      )
      expect(subscriptions()).toHaveLength(before + 1)
      // Same-page history returns to the actual replaced address, not default Today.
      await page.getByTestId('hilos-page-tab-hilos_analytics').click()
      await expect(page).toHaveURL('/hilos/analytics')
      await expectPageReady(expect, page)
      opening = delivery.sent.length
      await page.goBack()
      await expect(page).toHaveURL(`${ANALYTICS_SESSION_LIST_PATH}/any-time`)
      await expectPageReady(expect, page)
      await expectAnalyticsSessionListWindow(
        expect,
        page,
        delivery,
        undefined,
        opening,
      )
      // One step deeper is the Overview the counts left; Forward reopens the
      // list on its addressed Period.
      await page.goBack()
      await expect(page).toHaveURL('/hilos/analytics')
      await expectPageReady(expect, page)
      await expect(
        page.getByTestId('hilos-analytics-overview-tiles'),
      ).toBeVisible()
      opening = delivery.sent.length
      await page.goForward()
      await expect(page).toHaveURL(`${ANALYTICS_SESSION_LIST_PATH}/any-time`)
      await expectPageReady(expect, page)
      await expectAnalyticsSessionListWindow(
        expect,
        page,
        delivery,
        undefined,
        opening,
      )
      for (const [tail, expected] of [
        ['unknown-period', 'today'],
        ['this-hour', 'this-hour'],
      ] as const) {
        opening = delivery.sent.length
        await gotoPage(expect, page, `${ANALYTICS_SESSION_LIST_PATH}/${tail}`)
        await expectAnalyticsSessionListWindow(
          expect,
          page,
          delivery,
          expected,
          opening,
        )
      }
    })
  } finally {
    await test.info().attach('analytics-session-list-period', {
      body: JSON.stringify(
        { sent: delivery.sent, packets: delivery.packets },
        null,
        2,
      ),
      contentType: 'application/json',
    })
    observer.stop()
    delivery.stop()
  }
})

test('People filters real sessions and opens the scoped Person through navigation and cold entries', async ({
  page,
  browser,
  baseURL,
  ignoreHTTPSErrors,
}) => {
  const adminTimeZone = zoneClearOfMidnight(['Asia/Kathmandu', 'Asia/Tehran'])
  const user = await seedTestUser({ email: `person-${uniqueEmail()}` })
  await gotoPage(expect, page, '/')
  await openSignIn(expect, page)
  await login(expect, page, user.email, PASSWORD)
  const browserMajor = await page.evaluate(
    () => navigator.userAgent.match(/Chrome\/(\d+)/)?.[1],
  )
  expect(browserMajor).toBeDefined()
  const adminContext = await browser.newContext(
    timeZoneContextOptions({ baseURL, ignoreHTTPSErrors }, adminTimeZone),
  )
  const admin = await adminContext.newPage()
  const frames = watchDeliveryFrames(admin)
  try {
    const adminId = await grantAdminToSelf(expect, admin)
    expect(adminId).not.toBe(user.userId)
    const session = await waitAnalyticsBrowserSession(
      expect,
      sendCommand,
      user.userId,
      AUTH_ACTION_LOGIN,
    )
    const personPath = `/hilos/analytics/person/${user.userId}`
    const label = `${user.name} (#${user.userId})`
    const bookmark = () => ({
      sent: frames.sent.length,
      packets: frames.packets.length,
      sockets: frames.sockets(),
    })
    const expectPerson = async (opening: ReturnType<typeof bookmark>) => {
      await expect(admin).toHaveURL(personPath)
      await expectPageReady(expect, admin)
      await expectAnalyticsPersonSession(
        expect,
        admin,
        user,
        session,
        browserMajor!,
      )
      await expectAnalyticsPersonNavigation(expect, admin, frames, user)
      await expect(admin).toHaveTitle(`${label} · Hilos Preferans`)
      const replies = frames.packets
        .slice(opening.packets)
        .flatMap((packet) => packet.frames)
        .filter(({ wire }) => {
          const response = deliveryObject(wire)
          return (
            response.type === 'page_response' &&
            deliveryObject(response.data).page === 'hilos_analytics_person'
          )
        })
      expect(replies).toHaveLength(1)
      expect(replies[0].failure).toBeUndefined()
      expect(replies[0].socket).toBe(frames.sockets())
      const data = deliveryObject(
        deliveryObject(deliveryObject(replies[0].wire).data).payload,
      ).data
      expect(data).toMatchObject({
        pageLabel: label,
        name: user.name,
        photo: null,
        pageHeadOwner: { page: 'hilos_analytics_person', label: 'Person' },
        pageBreadcrumb: expect.arrayContaining([
          { page: 'hilos_analytics_people', label: 'People' },
          { page: 'hilos_analytics_person', label: 'Person' },
        ]),
      })
      const requests = frames.sent
        .slice(opening.sent)
        .map(({ wire }) => deliveryObject(wire))
      expect(requests.filter((wire) => wire.type === 'page_subscribe')).toEqual(
        [
          expect.objectContaining({
            page: 'hilos_analytics_person',
            params: { userId: String(user.userId) },
          }),
        ],
      )
      // The first page reply supplies identity; no User or name/photo action follows.
      expect(requests.filter((wire) => wire.type === 'action')).toEqual([])
      const viewports = requests.filter(
        (wire) => wire.type === 'table_viewport',
      )
      expect(viewports.length).toBeGreaterThan(0)
      for (const viewport of viewports) {
        expect(viewport).toMatchObject({
          page: 'hilos_analytics_person',
          tableKey: 'hilosAnalyticsBrowserSessions',
          filter: { user: user.userId },
        })
        expect(viewport.filter).toEqual({ user: user.userId })
      }
    }

    await test.step('Overview opens People with one Today window for the real person', async () => {
      await gotoPage(expect, admin, '/hilos/analytics')
      await expectAnalyticsOverview(expect, admin, 'angular')
      await admin.getByTestId('hilos-page-tab-hilos_analytics_people').click()
      await expect(admin).toHaveURL('/hilos/analytics/people')
      await expectPageReady(expect, admin)
      await expectAnalyticsSectionHead(expect, admin, 'people', 'angular')
      const today = await expectAnalyticsPeopleWindow(
        expect,
        admin,
        frames,
        'today',
      )
      expect(analyticsPeopleViewports(frames)).toHaveLength(1)
      expect(today.request).toMatchObject({
        limit: 25,
        sort: [{ field: 'lastSeenTs', direction: 'desc' }],
      })
      await expectAnalyticsPeoplePerson(expect, admin, today, user)
    })

    await test.step('Period and Reset reuse the captured context for rows, totals and facets', async () => {
      const opening = frames.sent.length
      await gotoPage(expect, admin, '/hilos/analytics/people')
      await expectPageReady(expect, admin)
      const today = await expectAnalyticsPeopleWindow(
        expect,
        admin,
        frames,
        'today',
        opening,
      )
      expect(
        analyticsPeopleViewports(frames).filter(
          (frame) => frames.sent.indexOf(frame) >= opening,
        ),
      ).toHaveLength(1)
      const browserTimeZone = await admin.evaluate(
        () => Intl.DateTimeFormat().resolvedOptions().timeZone,
      )
      expect(browserTimeZone).toBe(
        new Intl.DateTimeFormat('en', {
          timeZone: adminTimeZone,
        }).resolvedOptions().timeZone,
      )
      expect(
        new Intl.DateTimeFormat('en-GB', {
          timeZone: String(today.context.timeZone),
        }).resolvedOptions().timeZone,
      ).toBe(browserTimeZone)
      const period = admin.getByTestId('hilos-table-filter-period')
      await expect(period.getByTestId('hilos-dropdown-toggle')).toHaveText(
        'Period: Today',
      )
      await expect(admin.getByTestId('hilos-table-filter-badge')).toContainText(
        '1 filter',
      )
      const seenTs = analyticsPersonSeenTs(today, user.userId)
      for (const [option, selection, caption] of [
        ['2', 'this-week', 'This week'],
        ['-1', undefined, 'Any time'],
        ['0', 'this-hour', 'This hour'],
      ] as const) {
        await period.getByTestId('hilos-dropdown-toggle').click()
        await expectAnalyticsPeopleFacets(
          expect,
          admin,
          frames,
          today,
          user.userId,
        )
        const changing = frames.sent.length
        await period.getByTestId(`hilos-dropdown-option-${option}`).click()
        await expect(period.getByTestId('hilos-dropdown-menu')).toBeHidden()
        const window = await expectAnalyticsPeopleWindow(
          expect,
          admin,
          frames,
          selection,
          changing,
        )
        expect(window.request.filter).toEqual({
          ...today.context,
          ...(selection ? { period: selection } : {}),
        })
        await expect(period.getByTestId('hilos-dropdown-toggle')).toHaveText(
          `Period: ${caption}`,
        )
        if (analyticsPeriodHolds(selection ?? 'any', seenTs, today.context)) {
          await expectAnalyticsPeoplePerson(expect, admin, window, user)
        }
      }
      const changing = frames.sent.length
      await admin.getByTestId('hilos-table-filter-reset').click()
      const reset = await expectAnalyticsPeopleWindow(
        expect,
        admin,
        frames,
        undefined,
        changing,
      )
      expect(reset.request.filter).toEqual(today.context)
      await expect(period.getByTestId('hilos-dropdown-toggle')).toHaveText(
        'Period: Any time',
      )
      await expect(admin.getByTestId('hilos-table-filter-badge')).toHaveCount(0)
      await expectAnalyticsPeoplePerson(expect, admin, reset, user)
      expect(
        analyticsPeopleViewports(frames)
          .filter((frame) => frames.sent.indexOf(frame) >= opening)
          .map(
            ({ wire }) => deliveryObject(deliveryObject(wire).filter).period,
          ),
      ).toEqual(['today', 'this-week', undefined, 'this-hour', undefined])
      const facets = frames.sent.slice(opening).filter(({ wire }) => {
        const request = deliveryObject(wire)
        return (
          request.page === 'hilos_analytics_people' &&
          request.facets !== undefined
        )
      })
      expect(facets.length).toBeGreaterThan(0)
      for (const frame of facets) {
        const request = deliveryObject(frame.wire)
        expect(request.tableKey).toBe('hilosAnalyticsPeople')
        // Facet options use the window already registered on this socket.
        const viewport = analyticsPeopleViewports(frames)
          .filter(({ socket, at }) => socket === frame.socket && at <= frame.at)
          .at(-1)
        expect(viewport).toBeDefined()
        const context = {
          ...deliveryObject(deliveryObject(viewport!.wire).filter),
        }
        delete context.period
        expect(context).toEqual(today.context)
        expect(request.facets).toEqual({
          period: ['this-hour', 'today', 'this-week'],
        })
      }
    })

    await test.step('People opens Person with name and photo in the first scoped reply', async () => {
      const opening = bookmark()
      await analyticsPersonLink(admin, user.userId).click()
      await expectPerson(opening)
    })
    await test.step('Direct entry and F5 keep the person and their real session', async () => {
      let opening = bookmark()
      await gotoPage(expect, admin, personPath)
      await expect.poll(() => frames.sockets()).toBeGreaterThan(opening.sockets)
      await expectPerson(opening)
      opening = bookmark()
      await admin.reload()
      await expect.poll(() => frames.sockets()).toBeGreaterThan(opening.sockets)
      await expectPerson(opening)
    })
    await test.step('People return, Back and reopening retain the correct target', async () => {
      const returning = frames.sent.length
      await admin.getByTestId('hilos-breadcrumb-hilos_analytics_people').click()
      await expect(admin).toHaveURL('/hilos/analytics/people')
      await expectPageReady(expect, admin)
      await expectAnalyticsSectionHead(expect, admin, 'people', 'angular')
      const today = await expectAnalyticsPeopleWindow(
        expect,
        admin,
        frames,
        'today',
        returning,
      )
      await expectAnalyticsPeoplePerson(expect, admin, today, user)
      let opening = bookmark()
      await admin.goBack()
      await expectPerson(opening)
      const forward = frames.sent.length
      await admin.goForward()
      await expectPageReady(expect, admin)
      const restored = await expectAnalyticsPeopleWindow(
        expect,
        admin,
        frames,
        'today',
        forward,
      )
      await expectAnalyticsPeoplePerson(expect, admin, restored, user)
      opening = bookmark()
      await analyticsPersonLink(admin, user.userId).click()
      await expectPerson(opening)
    })

    const id = session.browserSessionId!
    const sessionPath = analyticsBrowserSessionPath(id)
    const sessionLabel = `Browser session #${id}`
    const expectListReturn = async () => {
      const returning = frames.sent.length
      await admin
        .getByTestId('hilos-breadcrumb-hilos_analytics_browser_sessions')
        .click()
      await expect(admin).toHaveURL(ANALYTICS_SESSION_LIST_PATH)
      await expectPageReady(expect, admin)
      await expectAnalyticsSessionListWindow(
        expect,
        admin,
        frames,
        'today',
        returning,
      )
    }
    await test.step('Browser sessions shows the real session and opens it', async () => {
      await admin.getByTestId('hilos-breadcrumb-hilos_analytics_people').click()
      await expect(admin).toHaveURL('/hilos/analytics/people')
      await expectPageReady(expect, admin)
      await admin
        .getByTestId('hilos-page-tab-hilos_analytics_browser_sessions')
        .click()
      await expect(admin).toHaveURL(ANALYTICS_SESSION_LIST_PATH)
      await expectPageReady(expect, admin)
      await expectAnalyticsSectionHead(expect, admin, 'sessions', 'angular')
      const listed = await expectAnalyticsSessionListWindow(
        expect,
        admin,
        frames,
        'today',
      )
      expect(analyticsSessionListViewports(frames)).toHaveLength(1)
      expect(listed.request).toMatchObject({
        limit: 25,
        sort: [{ field: 'lastSeenTs', direction: 'desc' }],
      })
      await expectAnalyticsSessionListRow(
        expect,
        admin,
        listed,
        id,
        user,
        browserMajor!,
      )
      const period = admin.getByTestId('hilos-table-filter-period')
      await period.getByTestId('hilos-dropdown-toggle').click()
      await expectAnalyticsSessionListFacets(expect, admin, frames, listed, id)
      await period.getByTestId('hilos-dropdown-toggle').press('Escape')
      await expect(period.getByTestId('hilos-dropdown-menu')).toBeHidden()

      await analyticsSessionListCell(admin, 'session', id).click()
      await expect(admin).toHaveURL(sessionPath)
      await expectPageReady(expect, admin)
      await expectAnalyticsBrowserSessionHead(expect, admin, sessionLabel)
      await expectListReturn()
    })

    await test.step('Signed in opens Person, whose session link has the same return', async () => {
      const opening = bookmark()
      await analyticsSessionListCell(admin, 'person', id).click()
      await expectPerson(opening)
      await analyticsSessionLink(admin, id).click()
      await expect(admin).toHaveURL(sessionPath)
      await expectPageReady(expect, admin)
      await expectAnalyticsBrowserSessionHead(expect, admin, sessionLabel)
      await expectListReturn()
    })
  } finally {
    await test.info().attach('analytics-people-journey', {
      body: JSON.stringify(
        {
          connections: frames.connections,
          sent: frames.sent,
          packets: frames.packets,
        },
        null,
        2,
      ),
      contentType: 'application/json',
    })
    frames.stop()
    await adminContext.close()
  }
})
