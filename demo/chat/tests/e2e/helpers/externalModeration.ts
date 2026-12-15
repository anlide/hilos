import type { Expect, Page } from '@playwright/test'

import {
  SERVICE_KEYS_PATH,
  borrowSetting,
  clickSubmit,
  dismissToasts,
  expectServiceKeySource,
  gotoPage,
  openSettingEdit,
  saveSettingEdit,
  serviceKeyRow,
  setCustomSetting,
  typeInto,
  type TestCleanup,
} from '../../../../../framework/frontend/e2e/index.js'
import { credentialId } from '../../../../../framework/frontend/scripts/standExternalModel.mjs'

const COMPATIBLE_KEY = 'LLM_EXTERNAL_API_KEY'

export async function borrowCompatibleModerationKey(
  expect: Expect,
  admin: Page,
  cleanup: TestCleanup,
): Promise<string> {
  const value = 'chat-moderation-e2e-key'
  await gotoPage(expect, admin, SERVICE_KEYS_PATH)
  await expectServiceKeySource(expect, admin, COMPATIBLE_KEY, 'Not set')

  const row = serviceKeyRow(admin, COMPATIBLE_KEY)
  const modal = admin.getByTestId('modal')
  cleanup.defer(async () => {
    await gotoPage(expect, admin, SERVICE_KEYS_PATH)
    const source = row.getByTestId('integrations-service-key-source')
    await expect(source).toHaveText(/^(Not set|Set here)$/)
    if ((await source.textContent())?.trim() === 'Set here') {
      await row.getByTestId('integrations-service-key-reset').click()
      await clickSubmit(
        expect,
        modal.getByTestId('integrations-service-key-reset-confirm'),
      )
      await expect(modal).toHaveCount(0)
    }
    await expectServiceKeySource(expect, admin, COMPATIBLE_KEY, 'Not set')
  })

  await row.getByTestId('integrations-service-key-set').click()
  await typeInto(modal.getByTestId('integrations-service-key-input'), value)
  await clickSubmit(
    expect,
    modal.getByTestId('integrations-service-key-submit'),
  )
  await expect(modal).toHaveCount(0)
  await expectServiceKeySource(expect, admin, COMPATIBLE_KEY, 'Set here')
  return credentialId(value)
}

export async function saveCompatibleModerationSettings(
  admin: Page,
  cleanup: TestCleanup,
  role: 'text' | 'image',
  model: string,
): Promise<void> {
  const providerKey = `moderation.${role}.provider`
  const modelKey = `moderation.${role}.model`
  await borrowSetting(cleanup, providerKey)
  await borrowSetting(cleanup, modelKey)

  const search = admin.getByTestId('hilos-table-search')
  await typeInto(search, providerKey)
  await openSettingEdit(admin, providerKey)
  await admin.getByTestId('hilos-settings-edit-custom').check()
  await admin.getByTestId('hilos-settings-edit-value').selectOption('external')
  await saveSettingEdit(admin)

  await dismissToasts(admin)
  await typeInto(search, modelKey)
  await setCustomSetting(admin, modelKey, model)
}
