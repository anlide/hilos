import type { Page } from '@playwright/test'

import { expect, test } from '../test.js'

import {
  PASSWORD,
  uniqueEmail,
  login,
  logout,
  openSignIn,
  chooseHeaderTheme,
  chooseProfileTimeZone,
  cleanupFixtures,
  clickSubmit,
  createIsolatedVisitSession,
  deliveryObject,
  emulateSystemTheme,
  expectProfileTimeZone,
  expectSessionRotation,
  expectThemeHeader,
  expectThemeMode,
  profileSessionSnapshot,
  sessionToken,
  waitAnalyticsBrowserEntry,
  waitAnalyticsBrowserSession,
  analyticsBrowserSessionPath,
  analyticsSessionLink,
  expectAnalyticsActionRows,
  expectAnalyticsActionsInOrder,
  expectAnalyticsActionsOnPage,
  expectAnalyticsBrowserEntrySent,
  expectAnalyticsBrowserSessionHead,
  expectAnalyticsPersonSession,
  expectAnalyticsSessionFrames,
  expectAnalyticsSessionHeader,
  expectNoAnalyticsBodies,
  expectNoAnalyticsPersonSession,
  expectOtherAnalyticsSession,
  watchAnalyticsBrowserEntries,
  watchAnalyticsFrames,
  watchSocketFrames,
  expectPageReady,
  gotoPage,
  type AnalyticsVisitExpectedAction,
  type SocketFrame,
  type TestCleanupScope,
} from '../../../../../framework/frontend/e2e/index.js'
import { createCommandChannel } from '../../../../../framework/frontend/scripts/commandChannel.mjs'
import { seedTestUser } from '../../../../../framework/frontend/scripts/testUser.mjs'
import { setAdmin } from '../../../../../framework/frontend/scripts/adminGrant.mjs'
import { AUTH_ACTION_LOGIN } from '../../../../../framework/frontend/core/src/auth/authProtocol.js'
import { IMPERSONATION_ACTION_STOP } from '../../../../../framework/frontend/core/src/session/impersonation.js'
import { SIGN_OUT_ACTION } from '../../../../../framework/frontend/core/src/session/signOut.js'

// What the Analytics section proves, the same on every kit: a person's card leads
// to their browser sessions, a session lists its actions in source order, and no
// action body — a sign-in address or password — reaches the screen or frames.
// Both actors sign in through the real surface on the main page.
//
// The first person comes by a link from a letter, so the same opening proves that
// where they came from travels from the page load to the journal: read off the
// load itself though the address has lost its labels, sent again under the same
// key when the sign-in changes the socket, and stored once.

const sendCommand = createCommandChannel({
  host: process.env.COMMAND_HOST ?? 'pmd-daemon-test',
  port: Number(process.env.COMMAND_PORT ?? 8094),
  timeoutMs: 5_000,
})

/** The link as a mail service writes it; `issue` is none of the five labels. */
const LETTER_LINK =
  '/?utm_source=Newsletter&utm_medium=email&utm_campaign=Spring+Preview' +
  '&utm_term=%C3%89t%C3%A9&utm_content=Feature&issue=42'

/** Where the letter's link says the person came from; a letter has no referrer. */
const LETTER_SOURCE = {
  referrerDomain: null,
  utmSource: 'Newsletter',
  utmMedium: 'email',
  utmCampaign: 'Spring Preview',
  utmTerm: 'Été',
  utmContent: 'Feature',
}

test('shows real session actions in source order without bodies or another session', async ({
  page,
  browser,
  baseURL,
  ignoreHTTPSErrors,
}) => {
  const user = await seedTestUser({ email: uniqueEmail() })
  // The labels leave the address before any script of the application runs. Only
  // the letter's link is rewritten: the script runs on every load of this tab.
  await page.addInitScript((link) => {
    if (location.pathname + location.search === link) {
      history.replaceState(null, '', location.pathname)
    }
  }, LETTER_LINK)
  const entries = watchAnalyticsBrowserEntries(page)
  try {
    await gotoPage(expect, page, LETTER_LINK)
    await expect(page).toHaveURL('/')
    await expectAnalyticsBrowserEntrySent(expect, entries, LETTER_SOURCE, 1)
    await openSignIn(expect, page)
    await login(expect, page, user.email, PASSWORD)
    await waitAnalyticsBrowserEntry(
      expect,
      sendCommand,
      entries,
      LETTER_SOURCE,
      2,
    )
  } finally {
    entries.stop()
  }
  const browserMajor = await page.evaluate(
    () => navigator.userAgent.match(/Chrome\/(\d+)/)?.[1],
  )
  expect(browserMajor).toBeDefined()
  const bodies = [user.email, PASSWORD]

  const adminContext = await browser.newContext({
    baseURL,
    ignoreHTTPSErrors,
  })
  try {
    const admin = await adminContext.newPage()
    const frames = watchAnalyticsFrames(admin)
    const { userId: adminId, email: adminEmail } = await seedTestUser({
      email: uniqueEmail(),
    })
    await gotoPage(expect, admin, '/')
    await openSignIn(expect, admin)
    await login(expect, admin, adminEmail, PASSWORD)
    await setAdmin(adminId, true)
    await expect(admin.getByTestId('nav-admin')).toHaveAttribute(
      'data-access',
      'full',
    )
    bodies.push(adminEmail)

    const userSession = await waitAnalyticsBrowserSession(
      expect,
      sendCommand,
      user.userId,
      AUTH_ACTION_LOGIN,
    )
    const adminSession = await waitAnalyticsBrowserSession(
      expect,
      sendCommand,
      adminId,
      AUTH_ACTION_LOGIN,
    )
    expect(userSession.browserSessionId).not.toBeNull()
    expect(adminSession.browserSessionId).not.toBeNull()
    expect(userSession.browserSessionId).not.toBe(adminSession.browserSessionId)

    // The way in: the person's admin card, then their sessions in Analytics.
    await gotoPage(expect, admin, `/hilos/user/${user.userId}`)
    await admin.getByTestId('hilos-page-head-action').click()
    await expect(admin).toHaveURL(
      new RegExp(`/hilos/analytics/person/${user.userId}$`),
    )
    await expectPageReady(expect, admin)
    await expectAnalyticsPersonSession(
      expect,
      admin,
      user,
      userSession,
      browserMajor!,
    )
    await expectNoAnalyticsPersonSession(
      expect,
      admin,
      adminSession.browserSessionId!,
    )

    await analyticsSessionLink(admin, userSession.browserSessionId!).click()
    await expect(admin).toHaveURL(
      new RegExp(
        `${analyticsBrowserSessionPath(userSession.browserSessionId!)}$`,
      ),
    )
    await expectPageReady(expect, admin)
    await expectAnalyticsBrowserSessionHead(
      expect,
      admin,
      `Browser session #${userSession.browserSessionId}`,
    )
    await expectAnalyticsSessionHeader(
      expect,
      admin,
      userSession.browserSessionId!,
      user,
      browserMajor!,
    )
    const ascending = await expectAnalyticsActionsInOrder(
      expect,
      admin,
      userSession.actionNames,
    )
    // The whole sign-in ran on the main page: every action stands on it.
    await expectAnalyticsActionsOnPage(expect, admin, 'main')

    await expectAnalyticsSessionFrames(
      expect,
      admin,
      frames,
      userSession.browserSessionId!,
      user,
      ascending,
    )

    await admin.getByTestId('hilos-table-sort-createdTs').click()
    await expectAnalyticsActionRows(expect, admin, [...ascending].reverse())

    // The observer reads incoming frames on the admin's analytics page; the
    // sign-in bodies were sent earlier through the real auth surface.
    await expectNoAnalyticsBodies(expect, admin, frames, bodies)

    await gotoPage(
      expect,
      admin,
      analyticsBrowserSessionPath(adminSession.browserSessionId!),
    )
    const adminSessionLabel = `Browser session #${adminSession.browserSessionId}`
    await expectAnalyticsBrowserSessionHead(expect, admin, adminSessionLabel)
    await expectOtherAnalyticsSession(
      expect,
      admin,
      adminSession,
      adminId,
      ascending,
    )
    const adminSessionUrl = admin.url()
    await admin.reload()
    await expect(admin).toHaveURL(adminSessionUrl)
    await expectPageReady(expect, admin)
    await expectAnalyticsBrowserSessionHead(expect, admin, adminSessionLabel)
  } finally {
    await adminContext.close()
  }
})

const visitTest = test.extend<{ cleanup: TestCleanupScope }>({
  cleanup: cleanupFixtures,
})

visitTest(
  'keeps one visit across overlapping tabs and reconnect and separates guest, user and impersonation visits',
  async ({ page, browser, baseURL, ignoreHTTPSErrors, cleanup }) => {
    const session = await createIsolatedVisitSession(expect, browser, cleanup, {
      baseURL,
      ignoreHTTPSErrors,
      sendCommand,
      userA: { themePick: 'system' },
    })
    const { userA, adminB } = session

    let guestLoginAAction!: AnalyticsVisitExpectedAction
    let userACookie = ''
    await visitTest.step(
      'Guest signs in as user A with rotated cookie and confirmed identity',
      async () => {
        const guestLoginATab = await session.openStandalonePage('/')
        await session.expectIdentity(
          { userId: null, impersonatorUserId: null },
          guestLoginATab,
        )
        const guestCookieBeforeA = await sessionToken(guestLoginATab.page)
        guestLoginAAction = await guestLoginATab.recordAction(
          AUTH_ACTION_LOGIN,
          async (tabPage) => {
            await openSignIn(expect, tabPage)
            await login(expect, tabPage, userA.email, PASSWORD)
          },
          { allowsSessionRotation: true },
        )
        await session.expectIdentity(
          { userId: userA.userId, impersonatorUserId: null },
          guestLoginATab,
        )
        await expect
          .poll(() => sessionToken(guestLoginATab.page))
          .not.toBe(guestCookieBeforeA)
        userACookie = await sessionToken(guestLoginATab.page)
      },
    )

    let userATimeZoneAction!: AnalyticsVisitExpectedAction
    let userAThemeAction!: AnalyticsVisitExpectedAction
    let userALogoutAction!: AnalyticsVisitExpectedAction
    let userAInitialGeneration = 0
    let userAPublishedVisitNo = 0
    let userAPublishedSessionId = 0

    await visitTest.step(
      'User A keeps one visit across two overlapping tabs, tab close, socket drop and logout',
      async () => {
        const sessionFrames: SocketFrame[] = []
        let stopSessionFrames: (() => void) | undefined
        const attachSessionFrames = (createdPage: Page) => {
          session.context.off('page', attachSessionFrames)
          const watcher = watchSocketFrames(createdPage, (frame) => {
            sessionFrames.push(frame)
          })
          stopSessionFrames = () => watcher.stop()
          cleanup.defer(() => watcher.stop())
        }
        session.context.on('page', attachSessionFrames)
        cleanup.defer(() => session.context.off('page', attachSessionFrames))

        const sessionsTab =
          await session.openStandalonePage('/profile/sessions')
        await expect
          .poll(() => profileSessionSnapshot(sessionFrames)?.connections.length)
          .toBe(1)
        await expect(
          sessionsTab.page.getByTestId('profile-session-tabs'),
        ).toHaveText('tabs: 1')
        const singleTabSnapshot = profileSessionSnapshot(sessionFrames)!
        expect(singleTabSnapshot.sessions).toHaveLength(1)
        const userASessionId = singleTabSnapshot.sessions[0]?.id
        expect(userASessionId).toEqual(expect.any(Number))

        const beforeSecondTabFrame = sessionFrames.length
        const profileTab = await session.openStandalonePage('/profile', {
          keepPreviousOpen: true,
        })
        expect(session.openTabCount()).toBe(2)
        await expect
          .poll(
            () =>
              profileSessionSnapshot(sessionFrames.slice(beforeSecondTabFrame))
                ?.connections.length,
          )
          .toBe(2)
        await expect(
          sessionsTab.page.getByTestId('profile-session-tabs'),
        ).toHaveText('tabs: 2')

        await emulateSystemTheme(sessionsTab.page, 'light')
        await expectThemeMode(expect, sessionsTab.page, 'light')
        await expectThemeHeader(expect, sessionsTab.page, 'system')

        userATimeZoneAction = await profileTab.recordAction(
          'hilos_time_zone_pick',
          async (tabPage) => {
            await chooseProfileTimeZone(expect, tabPage, 'America/New_York')
            await expectProfileTimeZone(
              expect,
              tabPage,
              'America/New_York',
              'Atlantic/Cape_Verde',
            )
          },
        )
        userAThemeAction = await sessionsTab.recordAction(
          'hilos_theme_pick',
          async (tabPage) => {
            await chooseHeaderTheme(expect, tabPage, 'light')
            await expectThemeMode(expect, tabPage, 'light')
            await expectThemeHeader(expect, tabPage, 'light')
          },
        )

        const initialUserAVisit = await session.waitVisit([
          userATimeZoneAction,
          userAThemeAction,
        ])
        userAInitialGeneration = initialUserAVisit.publishedGeneration
        userAPublishedVisitNo = initialUserAVisit.visitNo
        userAPublishedSessionId = initialUserAVisit.browserSessionId

        const beforeProfileCloseFrame = sessionFrames.length
        await profileTab.close()
        expect(session.openTabCount()).toBe(1)
        await expect
          .poll(
            () =>
              profileSessionSnapshot(
                sessionFrames.slice(beforeProfileCloseFrame),
              )?.connections.length,
          )
          .toBe(1)
        await expect(
          sessionsTab.page.getByTestId('profile-session-tabs'),
        ).toHaveText('tabs: 1')
        const beforeDropSnapshot = profileSessionSnapshot(
          sessionFrames.slice(beforeProfileCloseFrame),
        )!
        expect(beforeDropSnapshot.sessions).toHaveLength(1)
        expect(beforeDropSnapshot.sessions[0]?.id).toBe(userASessionId)
        const beforeDropSelf = deliveryObject(
          deliveryObject(beforeDropSnapshot.payload.data).selfConnection,
        )
        expect(beforeDropSelf.acceptKey).toEqual(expect.any(String))
        const acceptKeyBeforeDrop = beforeDropSelf.acceptKey as string
        expect(beforeDropSnapshot.connections[0]?.acceptKey).toBe(
          acceptKeyBeforeDrop,
        )

        const beforeDropFrame = sessionFrames.length
        await session.dropConnection({
          tab: sessionsTab,
          acceptKey: acceptKeyBeforeDrop,
          expectedIdentity: {
            userId: userA.userId,
            impersonatorUserId: null,
          },
        })
        expect(sessionsTab.socketsOpened()).toBe(2)

        await expect
          .poll(() => {
            const snapshot = profileSessionSnapshot(
              sessionFrames.slice(beforeDropFrame),
            )
            if (
              snapshot === undefined ||
              snapshot.frame.socket <= beforeDropSnapshot.frame.socket ||
              snapshot.connections.length !== 1
            ) {
              return undefined
            }
            return snapshot
          })
          .toBeDefined()
        const reconnectedSnapshot = profileSessionSnapshot(
          sessionFrames.slice(beforeDropFrame),
        )!
        const reconnectedSelf = deliveryObject(
          deliveryObject(reconnectedSnapshot.payload.data).selfConnection,
        )
        expect(reconnectedSelf.acceptKey).toEqual(expect.any(String))
        expect(reconnectedSelf.acceptKey).not.toBe(acceptKeyBeforeDrop)
        expect(reconnectedSnapshot.connections[0]?.acceptKey).toBe(
          reconnectedSelf.acceptKey,
        )
        expect(reconnectedSnapshot.sessions).toHaveLength(1)
        expect(reconnectedSnapshot.sessions[0]?.id).toBe(userASessionId)
        expect(await sessionToken(sessionsTab.page)).toBe(userACookie)
        expect(
          sessionFrames.filter((frame) => frame.failure !== undefined),
        ).toEqual([])

        const logoutATab = await session.openStandalonePage('/')
        stopSessionFrames?.()
        await session.expectIdentity(
          { userId: userA.userId, impersonatorUserId: null },
          logoutATab,
        )
        userALogoutAction = await logoutATab.recordAction(
          SIGN_OUT_ACTION,
          async (tabPage) => {
            await expectSessionRotation(expect, tabPage, async () => {
              await logout(expect, tabPage, { profileId: 'nav-profile' })
              await expect(tabPage.getByTestId('nav-signin')).toBeVisible()
            })
          },
          { allowsSessionRotation: true },
        )
        await session.expectIdentity(
          { userId: null, impersonatorUserId: null },
          logoutATab,
        )
        await expect
          .poll(() => sessionToken(logoutATab.page))
          .not.toBe(userACookie)

        const replacedUserAVisit = await session.waitVisit(
          [userATimeZoneAction, userAThemeAction, userALogoutAction],
          { afterGeneration: userAInitialGeneration },
        )
        expect(replacedUserAVisit.browserSessionId).toBe(
          userAPublishedSessionId,
        )
        expect(replacedUserAVisit.visitNo).toBe(userAPublishedVisitNo)
        expect(replacedUserAVisit.matchedActionCount).toBe(3)
      },
    )

    let guestLoginBAction!: AnalyticsVisitExpectedAction
    let adminBTimeZoneAction!: AnalyticsVisitExpectedAction
    let adminBBeforeTakeoverVisitNo = 0
    let adminBBeforeTakeoverGeneration = 0

    await visitTest.step(
      'Second guest signs in as admin B, publishes B visit and survives nested interrupted takeover',
      async () => {
        const guestLoginBTab = await session.openStandalonePage('/')
        await session.expectIdentity(
          { userId: null, impersonatorUserId: null },
          guestLoginBTab,
        )
        const guestCookieBeforeB = await sessionToken(guestLoginBTab.page)
        guestLoginBAction = await guestLoginBTab.recordAction(
          AUTH_ACTION_LOGIN,
          async (tabPage) => {
            await openSignIn(expect, tabPage)
            await login(expect, tabPage, adminB.email, PASSWORD)
          },
          { allowsSessionRotation: true },
        )
        await session.expectAdminReady(guestLoginBTab)
        await expect
          .poll(() => sessionToken(guestLoginBTab.page))
          .not.toBe(guestCookieBeforeB)

        const adminBProfileTab = await session.openStandalonePage('/profile')
        await session.expectAdminReady(adminBProfileTab)
        adminBTimeZoneAction = await adminBProfileTab.recordAction(
          'hilos_time_zone_pick',
          async (tabPage) => {
            await chooseProfileTimeZone(expect, tabPage, 'Asia/Tokyo')
            await expectProfileTimeZone(
              expect,
              tabPage,
              'Asia/Tokyo',
              'Atlantic/Cape_Verde',
            )
          },
        )
        const adminBBeforeTakeover = await session.waitVisit([
          adminBTimeZoneAction,
        ])
        expect(adminBBeforeTakeover.browserSessionId).toBe(
          userAPublishedSessionId,
        )
        expect(adminBBeforeTakeover.visitNo).not.toBe(userAPublishedVisitNo)
        adminBBeforeTakeoverVisitNo = adminBBeforeTakeover.visitNo
        adminBBeforeTakeoverGeneration =
          adminBBeforeTakeover.publishedGeneration

        const nestedInterruption = new Error(
          'Nested impersonation preparation interrupted',
        )
        let nestedTabPage: Page | undefined
        let nestedAdminRestoredBeforeClose = false
        let caughtNestedError: unknown

        try {
          await cleanupFixtures({ page }, async (nestedCleanup) => {
            const nestedSession = await createIsolatedVisitSession(
              expect,
              browser,
              nestedCleanup,
              {
                baseURL,
                ignoreHTTPSErrors,
                sendCommand,
              },
            )
            expect(nestedSession.userA.userId).not.toBe(userA.userId)
            expect(nestedSession.userA.userId).not.toBe(adminB.userId)
            expect(nestedSession.adminB.userId).not.toBe(userA.userId)
            expect(nestedSession.adminB.userId).not.toBe(adminB.userId)

            const nestedTab = await nestedSession.bindAdminPage('/')
            nestedTabPage = nestedTab.page

            nestedCleanup.defer(async () => {
              expect(nestedTab.page.isClosed()).toBe(false)
              expect(nestedSession.context.pages().length).toBeGreaterThan(0)
              const restoredNestedAdmin =
                await nestedSession.expectAdminReady(nestedTab)
              expect(restoredNestedAdmin).toEqual({
                userId: nestedSession.adminB.userId,
                admin: true,
                impersonatorUserId: null,
              })
              await expect(
                nestedTab.page.getByTestId('impersonation-banner'),
              ).toBeHidden()
              nestedAdminRestoredBeforeClose = true
            })

            await nestedSession.startImpersonation(nestedTab)
            await nestedSession.expectIdentity(
              {
                userId: nestedSession.userA.userId,
                impersonatorUserId: nestedSession.adminB.userId,
              },
              nestedTab,
            )
            await expect(
              nestedTab.page.getByTestId('impersonation-banner'),
            ).toBeVisible()

            throw nestedInterruption
          })
        } catch (error) {
          caughtNestedError = error
        }

        expect(caughtNestedError).toBe(nestedInterruption)
        expect(nestedAdminRestoredBeforeClose).toBe(true)
        expect(nestedTabPage?.isClosed()).toBe(true)

        const preservedMainAdmin =
          await session.expectAdminReady(adminBProfileTab)
        expect(preservedMainAdmin).toEqual({
          userId: adminB.userId,
          admin: true,
          impersonatorUserId: null,
        })
        await expect(
          adminBProfileTab.page.getByTestId('impersonation-banner'),
        ).toBeHidden()
        const adminBAfterNested = await session.waitVisit([
          adminBTimeZoneAction,
        ])
        expect(adminBAfterNested.browserSessionId).toBe(userAPublishedSessionId)
        expect(adminBAfterNested.visitNo).toBe(adminBBeforeTakeoverVisitNo)
        expect(adminBAfterNested.publishedGeneration).toBeGreaterThanOrEqual(
          adminBBeforeTakeoverGeneration,
        )
      },
    )

    let impersonationStopAction!: AnalyticsVisitExpectedAction
    let adminBLogoutAction!: AnalyticsVisitExpectedAction

    await visitTest.step(
      'Admin B impersonates user A, stops takeover in UI, signs out and proves six distinct visits',
      async () => {
        const startedTakeover = await session.startImpersonation()
        expect(startedTakeover.userId).toBe(userA.userId)
        expect(startedTakeover.impersonatorUserId).toBe(adminB.userId)

        const impersonatedMainTab = await session.openStandalonePage('/')
        await session.expectIdentity(
          {
            userId: userA.userId,
            impersonatorUserId: adminB.userId,
          },
          impersonatedMainTab,
        )
        const strip = impersonatedMainTab.page.getByTestId(
          'impersonation-banner',
        )
        await expect(strip).toBeVisible()
        const cookieDuringTakeover = await sessionToken(
          impersonatedMainTab.page,
        )

        impersonationStopAction = await impersonatedMainTab.recordAction(
          IMPERSONATION_ACTION_STOP,
          async (tabPage) => {
            await expectSessionRotation(expect, tabPage, async () => {
              await clickSubmit(
                expect,
                tabPage.getByTestId('impersonation-stop'),
              )
              await expect(strip).toBeHidden()
              await expect(tabPage.getByTestId('nav-admin')).toHaveAttribute(
                'data-access',
                'full',
              )
            })
          },
          { allowsSessionRotation: true },
        )
        const restoredMainAdmin =
          await session.confirmAdminRestored(impersonatedMainTab)
        expect(restoredMainAdmin).toEqual({
          userId: adminB.userId,
          admin: true,
          impersonatorUserId: null,
        })
        await expect
          .poll(() => sessionToken(impersonatedMainTab.page))
          .not.toBe(cookieDuringTakeover)

        const logoutBTab = await session.openStandalonePage('/')
        await session.expectAdminReady(logoutBTab)
        const adminBCookieBeforeLogout = await sessionToken(logoutBTab.page)
        adminBLogoutAction = await logoutBTab.recordAction(
          SIGN_OUT_ACTION,
          async (tabPage) => {
            await expectSessionRotation(expect, tabPage, async () => {
              await logout(expect, tabPage, { profileId: 'nav-profile' })
              await expect(tabPage.getByTestId('nav-signin')).toBeVisible()
            })
          },
          { allowsSessionRotation: true },
        )
        const trailingGuest = await session.expectIdentity(
          { userId: null, impersonatorUserId: null },
          logoutBTab,
        )
        expect(trailingGuest).toEqual({
          userId: null,
          admin: false,
          impersonatorUserId: null,
        })
        await expect(logoutBTab.page.getByTestId('nav-admin')).toHaveCount(0)
        await expect
          .poll(() => sessionToken(logoutBTab.page))
          .not.toBe(adminBCookieBeforeLogout)

        const recordedActions = [
          guestLoginAAction,
          userATimeZoneAction,
          userAThemeAction,
          userALogoutAction,
          guestLoginBAction,
          adminBTimeZoneAction,
          impersonationStopAction,
          adminBLogoutAction,
        ] as const
        for (const action of recordedActions) {
          expect(action.occurrence).toBe(1)
        }
        expect(
          new Set(recordedActions.map((action) => action.entryKey)).size,
        ).toBe(recordedActions.length)

        const visit1GuestBeforeA = await session.waitVisit([guestLoginAAction])
        const visit2UserA = await session.waitVisit([
          userATimeZoneAction,
          userAThemeAction,
          userALogoutAction,
        ])
        const visit3GuestBeforeB = await session.waitVisit([guestLoginBAction])
        const visit4AdminBBeforeTakeover = await session.waitVisit([
          adminBTimeZoneAction,
        ])
        const visit5ImpersonatingA = await session.waitVisit([
          impersonationStopAction,
        ])
        const visit6AdminBAfterTakeover = await session.waitVisit([
          adminBLogoutAction,
        ])

        const visits = [
          visit1GuestBeforeA,
          visit2UserA,
          visit3GuestBeforeB,
          visit4AdminBBeforeTakeover,
          visit5ImpersonatingA,
          visit6AdminBAfterTakeover,
        ] as const
        const expectedActionCounts = [1, 3, 1, 1, 1, 1] as const

        visits.forEach((visit, index) => {
          expect(visit.browserSessionId).toBe(userAPublishedSessionId)
          expect(visit.matchedActionCount).toBe(expectedActionCounts[index])
        })
        expect(visit2UserA.visitNo).toBe(userAPublishedVisitNo)
        expect(visit4AdminBBeforeTakeover.visitNo).toBe(
          adminBBeforeTakeoverVisitNo,
        )
        expect(new Set(visits.map((visit) => visit.visitNo)).size).toBe(6)
      },
    )
  },
)
