import { expect, test } from '../test.js'

import {
  PASSWORD,
  uniqueEmail,
  login,
  openSignIn,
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
  expectPageReady,
  gotoPage,
} from '../../../../../framework/frontend/e2e/index.js'
import { createCommandChannel } from '../../../../../framework/frontend/scripts/commandChannel.mjs'
import { seedTestUser } from '../../../../../framework/frontend/scripts/testUser.mjs'
import { setAdmin } from '../../../../../framework/frontend/scripts/adminGrant.mjs'
import { AUTH_ACTION_LOGIN } from '../../../../../framework/frontend/core/src/auth/authProtocol.js'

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
