import { expect, test } from '../test.js'

import {
  createTestAdmin,
  gotoPage,
  openIntegrationsFromDashboard,
  readServiceKeysTile,
} from '../../../../../framework/frontend/e2e/index.js'

test.use({ timezoneId: 'Atlantic/Azores' })

test('an admin opens Integrations from the dashboard and reads service-key counts', async ({
  page,
}) => {
  await createTestAdmin(expect, page)
  await gotoPage(expect, page, '/hilos')
  await openIntegrationsFromDashboard(expect, page)
  const { count, notSet } = await readServiceKeysTile(expect, page)
  expect(Number.isInteger(count)).toBe(true)
  expect(count).toBeGreaterThanOrEqual(1)
  expect(Number.isInteger(notSet)).toBe(true)
  expect(notSet).toBeLessThanOrEqual(count)
})
