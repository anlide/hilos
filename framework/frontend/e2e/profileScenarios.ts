import type {
  Expect,
  Page,
  PlaywrightTestArgs,
  PlaywrightTestOptions,
  PlaywrightWorkerArgs,
  PlaywrightWorkerOptions,
  TestType,
} from '@playwright/test'

import { waitForMailCode } from '../scripts/mail.mjs'
import {
  dictateGatewayBehavior,
  releaseGatewayAnswer,
} from '../scripts/standGateway.mjs'
import { waitForMailTo } from '../scripts/standMailbox.mjs'
import {
  dictateModerationVerdict,
  forgetModelKey,
  modelKey,
  readModelRequests,
} from '../scripts/standModel.mjs'

import { clickSubmit, typeInto } from './input.js'
import {
  expectDocumentUnchanged,
  expectPageReady,
  gotoPage,
  markDocument,
  PAGE_READY,
} from './page.js'
import { expectProfileHeadAccessibility } from './profilePhoto.js'
import {
  expectProfileNameSnapshot,
  type ProfileNameSnapshot,
  type ProfileRenameSessionResponse,
  watchProfileRenameFrames,
  watchProfileRenameStatus,
} from './profileRename.js'
import { nameFromEmail, PASSWORD, uniqueEmail } from './session.js'
import { countSentFrames } from './socket.js'
import { createTestUser } from './testUser.js'

type ProfileSection =
  'sign-in' | 'sessions' | 'security' | 'agreements' | 'data'
type EmailChangeVariant =
  'confirm-password-and-check-recipients' | 'retry-password'

interface ProfileNavigationOptions {
  sections: readonly ProfileSection[]
  showPhotoButton?: boolean
}

interface ProfileScenarioOptions extends ProfileNavigationOptions {
  emailChange: EmailChangeVariant
}

type ProfileTest = Pick<
  TestType<PlaywrightTestArgs, PlaywrightWorkerArgs>,
  'info' | 'step'
>
type ProfileCase = [
  title: string,
  body: (args: Pick<PlaywrightTestArgs, 'page'>) => Promise<void>,
]

interface ProfileCases {
  navigation: ProfileCase
  nameModeration: ProfileCase
  nameDraft: ProfileCase
  emailChange: ProfileCase
}

const EMAIL_CHANGE_TITLE = 'changes the account email in five steps (HIL-1277)'
const PROFILE_SECTION_CONTENT: Record<ProfileSection, string> = {
  'sign-in': 'profile-sign-in-view',
  sessions: 'profile-sessions',
  security: 'profile-security',
  agreements: 'profile-agreements-view',
  data: 'data-export-prepare',
}

/** Share profile behavior while each demo registers cases with its own runner. */
export function registerProfileScenarios<
  TestArgs extends PlaywrightTestArgs & PlaywrightTestOptions,
  WorkerArgs extends PlaywrightWorkerArgs & PlaywrightWorkerOptions,
>(
  test: TestType<TestArgs, WorkerArgs>,
  expect: Expect,
  register: (
    profileTest: TestType<TestArgs, WorkerArgs>,
    cases: ProfileCases,
  ) => void,
  options: ProfileScenarioOptions,
): void {
  register(test, {
    navigation: [
      'the header avatar leads to the profile root and its sections',
      ({ page }) => checkNavigation(expect, page, options),
    ],
    nameModeration: [
      'publishes a profile name only after the model approves it and keeps the previous name after a refusal',
      ({ page }) => checkNameModeration(test, expect, page),
    ],
    nameDraft: [
      'keeps an accessible name draft through close routes and reloads without sending it',
      ({ page }) => checkNameDraft(test, expect, page),
    ],
    emailChange: [
      options.emailChange === 'retry-password'
        ? 'refuses a wrong password then changes the email through both address codes'
        : EMAIL_CHANGE_TITLE,
      ({ page }) => checkEmailChange(test, expect, page, options.emailChange),
    ],
  })
}

async function confirmProfilePassword(
  expect: Expect,
  page: Page,
  confirmId: string,
): Promise<void> {
  await typeInto(page.getByTestId('step-up-password'), PASSWORD)
  await clickSubmit(expect, page.getByTestId(confirmId))
}

async function checkNavigation(
  expect: Expect,
  page: Page,
  { sections, showPhotoButton }: ProfileNavigationOptions,
): Promise<void> {
  const email = uniqueEmail()
  const name = nameFromEmail(email)
  await createTestUser(expect, page, { email })
  await expect(page.getByTestId('self-user')).toHaveText(name)
  await markDocument(page)

  await clickSubmit(expect, page.getByTestId('nav-profile-name'))
  await expect(page).toHaveURL(/\/profile$/)
  await expectPageReady(expect, page)
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(name)
  await expect(page.getByTestId('profile-name')).toHaveText(name)
  await expect(page.getByTestId('profile-edit')).toBeVisible()
  await expect(page.getByTestId('profile-edit')).toBeEnabled()
  await expect(page.getByTestId('profile-identity-email')).toHaveText(email)
  await expect(page.getByTestId('profile-email')).toContainText(email)
  if (showPhotoButton) {
    await expect(page.getByTestId('profile-photo-open')).toBeVisible()
  }
  await expectDocumentUnchanged(expect, page)

  for (const section of sections) {
    await clickSubmit(
      expect,
      page.getByTestId(
        `hilos-page-tab-hilos_profile_${section.replaceAll('-', '_')}`,
      ),
    )
    await expect(page).toHaveURL(new RegExp(`/profile/${section}$`))
    await expectPageReady(expect, page)
    await expect(
      page.getByTestId(PROFILE_SECTION_CONTENT[section]),
    ).toBeVisible()
    await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1)
    await expectDocumentUnchanged(expect, page)
    await clickSubmit(expect, page.getByTestId('hilos-page-tab-hilos_profile'))
    await expect(page).toHaveURL(/\/profile$/)
    await expectPageReady(expect, page)
    await expect(page.getByTestId('profile-name')).toHaveText(name)
    await expectDocumentUnchanged(expect, page)
  }
  await gotoPage(expect, page, '/profile/data', PAGE_READY)
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(name)
  await expect(page.getByTestId('data-export-prepare')).toBeVisible()
  await page.reload()
  await expectPageReady(expect, page)
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(name)
  await expect(page.getByTestId('profile-identity-email')).toHaveText(email)
  await expect(page.getByTestId('data-export-prepare')).toBeVisible()
  await markDocument(page)
  await clickSubmit(expect, page.getByTestId('hilos-page-tab-hilos_profile'))
  await expect(page).toHaveURL(/\/profile$/)
  await expectPageReady(expect, page)
  await expect(page.getByTestId('profile-name')).toHaveText(name)
  await expectDocumentUnchanged(expect, page)
  await page.goBack()
  await expect(page).toHaveURL(/\/profile\/data$/)
  await expectPageReady(expect, page)
  await expect(page.getByTestId('data-export-prepare')).toBeVisible()
  await expect(page.getByRole('heading', { level: 1 })).toHaveText(name)
  await expectDocumentUnchanged(expect, page)
}

function watchProfileSessions(page: Page) {
  const sessionResponses: ProfileRenameSessionResponse[] = []
  return {
    ...watchProfileRenameFrames(page, sessionResponses),
    sessionResponses,
  }
}

async function expectProfileSessionName(
  expect: Expect,
  wire: ReturnType<typeof watchProfileSessions>,
  snapshot: ProfileNameSnapshot,
  name: string,
  fromFrame = 0,
): Promise<void> {
  await expect
    .poll(
      () =>
        wire.sessionResponses
          .filter(
            ({ socket, frameIndex }) =>
              socket === snapshot.socket && frameIndex >= fromFrame,
          )
          .at(-1)?.currentUser,
    )
    .toMatchObject({ id: snapshot.state.userId, name })
  expect(wire.invalid).toEqual([])
}

async function checkNameModeration(
  test: ProfileTest,
  expect: Expect,
  page: Page,
): Promise<void> {
  const approvalKey = modelKey()
  const refusalKey = modelKey()
  const wire = watchProfileSessions(page)
  const sends = countSentFrames(page, 'hilos_profile_name_set')
  try {
    const user = await createTestUser(expect, page)
    await gotoPage(expect, page, '/profile')
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    await expect(page.getByTestId('profile-name')).toHaveText(user.name)
    const initial = await expectProfileNameSnapshot(
      expect,
      wire,
      user.userId,
      null,
    )
    await expectProfileSessionName(expect, wire, initial, user.name)
    expect(sends()).toBe(0)

    await clickSubmit(expect, page.getByTestId('profile-edit'))
    await confirmProfilePassword(expect, page, 'profile-name-step-up-confirm')
    const newName = `Updated ${approvalKey}`
    await typeInto(page.getByTestId('profile-name-input'), newName)
    await dictateModerationVerdict(approvalKey, true, 'ok')
    // The gateway holds the provider answer while the published identity is
    // checked; the test releases it afterwards.
    await dictateGatewayBehavior('/model/api/generate', approvalKey, {
      awaitRelease: true,
    })
    await clickSubmit(expect, page.getByTestId('profile-rename-save'))

    const checking = await expectProfileNameSnapshot(
      expect,
      wire,
      user.userId,
      {
        name: newName,
        phase: 'checking',
      },
    )
    await expect
      .poll(() => readModelRequests(approvalKey))
      .toEqual([{ ordinal: 1, key: approvalKey, imageHashes: [] }])
    await expect(
      page
        .getByTestId('modal')
        .getByRole('status')
        .filter({ hasText: 'Checking your name…' }),
    ).toHaveText('Checking your name…')
    await expect(page.getByTestId('profile-name')).toHaveText(user.name)
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(user.name)
    await expect(page.getByTestId('nav-profile-name')).toHaveAccessibleName(
      user.name,
    )

    const releaseFrame = wire.frames.length
    await releaseGatewayAnswer('/model/api/generate', approvalKey)
    const done = await expectProfileNameSnapshot(expect, wire, user.userId, {
      name: newName,
      phase: 'done',
    })
    await expect(page.getByTestId('modal')).toBeHidden()
    await expect(page.getByTestId('profile-name')).toHaveText(newName)
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(newName)
    await expect(page.getByTestId('nav-profile-name')).toHaveAccessibleName(
      newName,
    )
    await expectProfileSessionName(expect, wire, done, newName, releaseFrame)

    const attempt = wire.snapshots.filter(
      ({ state }) => state.change?.name === newName,
    )
    const requestId = done.state.change!.requestId
    expect(sends()).toBe(1)
    expect(attempt.length).toBeGreaterThan(0)
    expect([
      ...new Set(attempt.map(({ state }) => state.change?.requestId)),
    ]).toEqual([requestId])
    expect(requestId).toBe(checking.state.change!.requestId)
    expect(attempt.map(({ state }) => state.change?.phase)).toContain(
      'checking',
    )
    expect(attempt.at(-1)?.state.change?.phase).toBe('done')

    await clickSubmit(expect, page.getByTestId('profile-edit'))
    const refusedName = `Refused ${refusalKey}`
    await typeInto(page.getByTestId('profile-name-input'), refusedName)
    await dictateModerationVerdict(refusalKey, false, 'insult')
    await clickSubmit(expect, page.getByTestId('profile-rename-save'))
    const refused = await expectProfileNameSnapshot(expect, wire, user.userId, {
      name: refusedName,
      phase: 'refused',
    })
    await expect(page.getByTestId('profile-rename-error')).toHaveText(
      'This name was not accepted because it appears to contain an insult.',
    )
    await expect(page.getByTestId('profile-name-input')).toHaveValue(
      refusedName,
    )
    await expect(page.getByTestId('profile-name')).toHaveText(newName)
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(newName)
    await expect(page.getByTestId('nav-profile-name')).toHaveAccessibleName(
      newName,
    )
    expect(sends()).toBe(2)
    expect(await readModelRequests(approvalKey)).toEqual([
      { ordinal: 1, key: approvalKey, imageHashes: [] },
    ])
    expect(await readModelRequests(refusalKey)).toEqual([
      { ordinal: 1, key: refusalKey, imageHashes: [] },
    ])
    await expectProfileSessionName(expect, wire, refused, newName, releaseFrame)
  } finally {
    wire.stop()
    try {
      await test.info().attach('profile-name-wire', {
        body: JSON.stringify({ nameActions: sends(), ...wire }, null, 2),
        contentType: 'application/json',
      })
    } finally {
      try {
        await forgetModelKey(approvalKey)
      } finally {
        await forgetModelKey(refusalKey)
      }
    }
  }
}

async function checkNameDraft(
  test: ProfileTest,
  expect: Expect,
  page: Page,
): Promise<void> {
  const wire = watchProfileSessions(page)
  const sends = countSentFrames(page, 'hilos_profile_name_set')
  try {
    const user = await createTestUser(expect, page)
    await gotoPage(expect, page, '/profile')
    await expect(page.getByTestId('profile-name')).toHaveText(user.name)

    await test.step('the profile name dialog exposes accessible focus and dirty-close behavior', async () => {
      await expectProfileHeadAccessibility(expect, page, user.name)
      const opener = page.getByTestId('profile-edit')
      await clickSubmit(expect, opener)
      await expect(page.getByTestId('modal')).toHaveAccessibleName(
        "Confirm it's you",
      )
      await confirmProfilePassword(expect, page, 'profile-name-step-up-confirm')

      const dialog = page.getByTestId('modal')
      const field = page.getByTestId('profile-name-input')
      await expect(dialog).toHaveRole('dialog')
      await expect(dialog).toHaveAttribute('aria-modal', 'true')
      await expect(dialog).toHaveAccessibleName('Change name')
      await expect(field).toHaveAccessibleName('Display name')
      await expect(field).toBeFocused()
      const status = await watchProfileRenameStatus(expect, page)
      await status.unchanged(false)

      const draft = 'Accessible draft'
      await typeInto(field, draft)
      const save = page.getByTestId('profile-rename-save')
      const cancel = page.getByTestId('profile-rename-cancel')
      const close = dialog.getByTestId('modal-close')
      const confirmation = page.getByTestId('modal-confirm')
      const keepEditing = page.getByTestId('modal-confirm-cancel')
      const discard = page.getByTestId('modal-confirm-discard')
      await expect(cancel).toHaveAccessibleName('Cancel')
      await expect(close).toHaveAccessibleName('Close')
      await expect(save).toHaveAccessibleName('Save')
      await expect(save).toBeEnabled()
      await status.unchanged(false)

      // The last enabled control wraps back to the close button in either direction.
      await close.focus()
      await close.press('Shift+Tab')
      await expect(save).toBeFocused()
      await save.press('Tab')
      await expect(close).toBeFocused()

      // Escape and every explicit close route raise the same discard confirmation.
      await page.keyboard.press('Escape')
      await expect(confirmation).toHaveRole('alertdialog')
      await expect(confirmation).toHaveAccessibleName('Discard changes?')
      await expect(confirmation).toBeFocused()
      await clickSubmit(expect, keepEditing)
      await expect(confirmation).toHaveCount(0)
      await expect(field).toHaveValue(draft)

      await clickSubmit(expect, cancel)
      await expect(confirmation).toBeVisible()
      await clickSubmit(expect, keepEditing)
      await expect(confirmation).toHaveCount(0)
      await expect(field).toHaveValue(draft)

      await clickSubmit(expect, close)
      await expect(confirmation).toBeVisible()
      await clickSubmit(expect, keepEditing)
      await expect(confirmation).toHaveCount(0)
      await expect(field).toHaveValue(draft)
      await status.unchanged(false)

      await dialog.click({ position: { x: 2, y: 2 } })
      await expect(confirmation).toBeVisible()
      await clickSubmit(expect, discard)
      await expect(dialog).toHaveCount(0)
      await expect(opener).toBeFocused()
    })

    await test.step('F5 restores an open unsent name draft and a closed modal', async () => {
      await clickSubmit(expect, page.getByTestId('profile-edit'))
      await typeInto(page.getByTestId('profile-name-input'), 'X')
      const beforeReload = await expectProfileNameSnapshot(
        expect,
        wire,
        user.userId,
        null,
      )
      await expectProfileSessionName(expect, wire, beforeReload, user.name)

      await page.reload()
      const restored = await expectProfileNameSnapshot(
        expect,
        wire,
        user.userId,
        null,
        beforeReload.socket,
      )
      await expectPageReady(expect, page)
      await expect(page.getByTestId('conn-state')).toHaveText('connected')
      await expect(page.getByTestId('modal')).toBeVisible()
      await expect(page.getByTestId('profile-name-input')).toHaveValue('X')
      await expect(page.getByTestId('profile-rename-save')).toBeDisabled()
      await expect(page.getByTestId('profile-name')).toHaveText(user.name)
      await expectProfileSessionName(expect, wire, restored, user.name)

      await clickSubmit(expect, page.getByTestId('profile-rename-cancel'))
      await expect(page.getByTestId('modal-confirm')).toHaveRole('alertdialog')
      await clickSubmit(expect, page.getByTestId('modal-confirm-discard'))
      await expect(page.getByTestId('modal')).toHaveCount(0)
      const closed = await expectProfileNameSnapshot(
        expect,
        wire,
        user.userId,
        null,
        beforeReload.socket,
      )

      await page.reload()
      const restoredClosed = await expectProfileNameSnapshot(
        expect,
        wire,
        user.userId,
        null,
        closed.socket,
      )
      await expectPageReady(expect, page)
      await expect(page.getByTestId('modal')).toHaveCount(0)
      await expect(page.getByTestId('profile-name')).toHaveText(user.name)
      await expectProfileSessionName(expect, wire, restoredClosed, user.name)
      expect(sends()).toBe(0)
    })
  } finally {
    await test.info().attach('unsent-profile-name-wire', {
      body: JSON.stringify({ nameActions: sends(), ...wire }, null, 2),
      contentType: 'application/json',
    })
    wire.stop()
  }
}

async function checkEmailChange(
  test: ProfileTest,
  expect: Expect,
  page: Page,
  variant: EmailChangeVariant,
): Promise<void> {
  const was = uniqueEmail()
  await createTestUser(expect, page, { email: was })
  await gotoPage(expect, page, '/profile')
  await expect(page.getByTestId('profile-email')).toContainText(was)
  await markDocument(page)
  const checkRecipients = variant === 'confirm-password-and-check-recipients'

  const changeEmail = async () => {
    await clickSubmit(expect, page.getByTestId('profile-email-send-current'))
    if (checkRecipients) {
      await expect(
        page.getByTestId('profile-email-current-send-line'),
      ).toContainText(`Sent to ${was}`)
    }
    const currentCode = await waitForMailCode(
      was,
      'Confirm it is you to change your email address',
    )
    await typeInto(page.getByTestId('profile-email-code-current'), currentCode)
    await clickSubmit(expect, page.getByTestId('profile-email-confirm-current'))

    const now = uniqueEmail()
    await typeInto(page.getByTestId('profile-email-new'), now)
    await clickSubmit(expect, page.getByTestId('profile-email-send-new'))
    if (checkRecipients) {
      await expect(
        page.getByTestId('profile-email-new-send-line'),
      ).toContainText(`Sent to ${now}`)
    }
    const newCode = await waitForMailCode(now, 'Confirm your new email address')
    await typeInto(page.getByTestId('profile-email-code-new'), newCode)
    await clickSubmit(expect, page.getByTestId('profile-email-confirm-new'))

    await expect(page.getByTestId('profile-email-was')).toHaveText(was)
    await expect(page.getByTestId('profile-email-now')).toHaveText(now)
    await page.getByTestId('profile-email-done').click()
    await expect(page.getByTestId('modal')).toBeHidden()
    await expectPageReady(expect, page)
    await expect(page.getByTestId('profile-email')).toContainText(now)
    await expect(page.getByTestId('profile-identity-email')).toHaveText(now)
    await expectDocumentUnchanged(expect, page)

    if (checkRecipients) {
      await waitForMailTo(was, 'Your email address was changed')
      await waitForMailTo(now, 'Your email address was changed')
    }
  }

  if (variant === 'retry-password') {
    await test.step('confirms an email change with the account password', async () => {
      await clickSubmit(expect, page.getByTestId('profile-email-change'))

      await typeInto(page.getByTestId('step-up-password'), 'wrong password')
      await clickSubmit(
        expect,
        page.getByTestId('profile-email-step-up-confirm'),
      )
      await expect(page.getByTestId('step-up-error')).toHaveText(
        'Incorrect password',
      )

      await confirmProfilePassword(
        expect,
        page,
        'profile-email-step-up-confirm',
      )
      await expect(page.getByTestId('profile-email-send-current')).toBeVisible()
    })
    await test.step(EMAIL_CHANGE_TITLE, changeEmail)
  } else {
    await page.getByTestId('profile-email-change').click()
    await confirmProfilePassword(expect, page, 'profile-email-step-up-confirm')
    await changeEmail()
  }
}
