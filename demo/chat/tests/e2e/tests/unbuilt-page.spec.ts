import { test, expect } from '../test.js'
import {
  gotoPage,
  PAGE_REFUSED,
  grantAdminToSelf,
} from '../../../../../framework/frontend/e2e/index.js'

test('unbuilt pages refuse guests and stay out of the admin dashboard', async ({
  page,
}) => {
  await test.step('answers 404 for a page the view layer has not built', async () => {
    await gotoPage(expect, page, '/hilos/roles', PAGE_REFUSED)
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    const error = page.getByTestId('page-error')
    await expect(error).toBeVisible()
    await expect(error).toHaveAttribute('data-error-code', '404')
    await expect(error).toContainText('Page Not Found')
    // A guest is not led into the admin catalog from a page nobody serves.
    await expect(error.getByTestId('hilos-breadcrumb')).toHaveCount(0)
  })

  await test.step('draws no card for a page the view layer has not built', async () => {
    await grantAdminToSelf(expect, page)
    await gotoPage(expect, page, '/hilos')
    await expect(page.getByTestId('dashboard-card-hilos_users')).toBeVisible()
    const daemonCard = page.getByTestId('dashboard-card-hilos_daemon')
    await expect(daemonCard).toBeVisible()
    await expect(daemonCard).toHaveAttribute('href', '/hilos/daemon')
    for (const key of [
      'hilos_roles',
      'hilos_billing',
      'hilos_mcp_skills',
      'hilos_sil',
    ]) {
      await expect(page.getByTestId(`dashboard-card-${key}`)).toHaveCount(0)
    }
  })
})
