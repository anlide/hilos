import type {
  Browser,
  Expect,
  Page,
  PlaywrightTestArgs,
  PlaywrightTestOptions,
  PlaywrightWorkerArgs,
  PlaywrightWorkerOptions,
  TestType,
} from '@playwright/test'

import { resolveHilosPath } from '../core/src/routing/hilosAdmin.js'
import { HilosPages } from '../core/src/routing/hilosPages.js'
import { HILOS_VIEW_MODE_COPY } from '../core/src/state/viewMode.js'
import { setAdminViewMode } from '../scripts/adminViewMode.mjs'
import type { ContactsFixtureScope } from '../scripts/contactsFixtures.mjs'
import { createAdminStorageState } from './adminGrant.js'
import type { TestCleanup } from './cleanupFixtures.js'
import { clickSubmit, typeInto } from './input.js'
import { watchClientDocument } from './lazyBundles.js'
import { expectPageReady, gotoPage, PAGE_READY } from './page.js'
import { dismissToasts } from './toasts.js'

/** The storage state of one administrator, minted before a file's first test. */
export type AdminStorageState = Awaited<
  ReturnType<typeof createAdminStorageState>
>

/** The two administrators the Contacts tests of one worker sign in as. */
export interface ContactsAdminStates {
  /** The administrator who opens the section in every admin scenario. */
  primary(): AdminStorageState
  /** A second account, for scenarios where two administrators edit at once. */
  secondary(): AdminStorageState
}

/**
 * Register the Contacts screen journeys with the demo's own runner and fixtures.
 *
 * Two administrators are minted once per worker, before the file's first test,
 * each in a setup context of its own; every test still opens them in its own
 * browser context, and a guest or a viewer stays in a clean one.
 *
 * @param test The demo's Playwright test with the contacts and cleanup fixtures.
 * @param expect The calling spec's Playwright expect.
 * @returns The two administrators, for the spec's own tests in the same file.
 */
export function registerContactsScenarios<
  TestArgs extends PlaywrightTestArgs &
    PlaywrightTestOptions & {
      contacts: ContactsFixtureScope
      cleanup: TestCleanup
    },
  WorkerArgs extends PlaywrightWorkerArgs & PlaywrightWorkerOptions,
>(test: TestType<TestArgs, WorkerArgs>, expect: Expect): ContactsAdminStates {
  const publicPath = resolveHilosPath(HilosPages.PUBLIC_CONTACTS)
  const adminPath = resolveHilosPath(HilosPages.CONTACTS)
  let primaryState: AdminStorageState
  let secondaryState: AdminStorageState
  test.beforeAll(async ({ browser }) => {
    const { baseURL, ignoreHTTPSErrors } = test.info().project.use
    primaryState = await createAdminStorageState(expect, browser, {
      baseURL,
      ignoreHTTPSErrors,
    })
    secondaryState = await createAdminStorageState(expect, browser, {
      baseURL,
      ignoreHTTPSErrors,
    })
  })
  const admins: ContactsAdminStates = {
    primary: () => primaryState,
    secondary: () => secondaryState,
  }

  test('guest opens Contacts from the site map and follows the ordered public list live', async ({
    page,
    contacts,
    browser,
    baseURL,
    ignoreHTTPSErrors,
    timezoneId,
    viewport,
  }) => {
    const intro = 'Questions or ideas — reach out directly.'
    const updatedIntro = 'Updated intro line for live visitors.'
    const empty = page.getByTestId('contacts-empty')
    const introLine = page.getByTestId('contacts-intro-line')
    const blocks = page.getByTestId('contacts-block')
    const blockHeadings = blocks.getByRole('heading', { level: 2 })
    const heading = page.getByRole('heading', { level: 1 })
    await contacts.introLine('')
    await gotoPage(expect, page, '/', PAGE_READY)

    const siteMapDocument = await watchClientDocument(page)
    const { project, projectSite, support, supportSite, supportDesk } =
      await test.step('open the empty page from the site map and receive its first contacts', async () => {
        try {
          await expect(
            page.getByTestId(`footer-link-${HilosPages.PUBLIC_CONTACTS}`),
          ).toHaveCount(0)
          await page.getByTestId('footer-site-map').click()
          await page
            .getByTestId(`site-map-link-${HilosPages.PUBLIC_CONTACTS}`)
            .click()
          await expect(page.getByTestId('site-map-window')).toBeHidden()
          await expectPageReady(expect, page)
          await expect.poll(() => new URL(page.url()).pathname).toBe(publicPath)
          await expect(heading).toHaveText('Contacts')
          await expect(empty).toBeVisible()
          await expect(introLine).toHaveCount(0)
          await expect(blocks).toHaveCount(0)
          await siteMapDocument.unchanged()

          // Reverse creation order so ids cannot stand in for positions.
          const support = await contacts.block({
            title: 'Support',
            description: 'Direct channels for the team.',
            position: 2,
          })
          const project = await contacts.block({
            title: 'Project',
            position: 1,
          })
          await contacts.block({ title: 'Empty draft', position: 3 })
          const supportSite = await contacts.contact({
            blockId: support.id,
            type: 'website',
            value: 'https://example.com/support-docs',
            position: 2,
          })
          const supportDesk = await contacts.contact({
            blockId: support.id,
            type: 'email',
            value: 'support@example.com',
            label: 'Support desk',
            position: 1,
          })
          const projectSite = await contacts.contact({
            blockId: project.id,
            type: 'website',
            value: 'https://example.com/project',
          })
          await contacts.contact({
            blockId: project.id,
            type: 'email',
            value: 'draft@example.com',
            label: 'Draft inbox',
            visible: false,
            position: 2,
          })
          await contacts.introLine(intro)
          await expect(blockHeadings).toHaveText([project.title, support.title])
          await expect(introLine).toHaveText(intro)
          await expect(empty).toBeHidden()
          await siteMapDocument.unchanged()
          return { project, projectSite, support, supportSite, supportDesk }
        } finally {
          await siteMapDocument.dispose()
        }
      })

    const supportBlock = guestBlockNamed(page, support.title)
    const supportLinks = supportBlock.getByTestId('contacts-link')
    const projectLink = guestBlockNamed(page, project.title).getByTestId(
      'contacts-link',
    )
    await test.step('open the address directly and read the ordered links', async () => {
      await gotoPage(expect, page, publicPath, PAGE_READY)
      await expect(heading).toHaveText('Contacts')
      await expect(introLine).toHaveText(intro)
      await expect(blockHeadings).toHaveText([project.title, support.title])
      await expect(
        supportBlock.getByText('Direct channels for the team.', {
          exact: true,
        }),
      ).toBeVisible()

      await expect(supportLinks).toHaveText(['Support desk', supportSite.value])
      await expect(supportLinks.nth(0)).toHaveAccessibleName('Support desk')
      await expect(supportLinks.nth(0)).toHaveAttribute(
        'href',
        `mailto:${supportDesk.value}`,
      )
      await expect(supportLinks.nth(1)).toHaveAccessibleName(supportSite.value)
      await expect(supportLinks.nth(1)).toHaveAttribute(
        'href',
        supportSite.value,
      )
      await expect(projectLink).toHaveText(projectSite.value)
      await expect(projectLink).toHaveAttribute('href', projectSite.value)
    })

    const document = await watchClientDocument(page)
    try {
      await test.step('receive a new link and intro, then hide and restore a block in order', async () => {
        await contacts.contact({
          blockId: support.id,
          type: 'telegram',
          value: '@hilos_team',
          label: 'Team Telegram',
          position: 3,
        })
        const orderedSupportLinks = [
          'Support desk',
          supportSite.value,
          'Team Telegram',
        ]
        await expect(supportLinks).toHaveText(orderedSupportLinks)
        await expect(supportLinks.nth(2)).toHaveAttribute(
          'href',
          'https://t.me/hilos_team',
        )
        await contacts.introLine(updatedIntro)
        await expect(introLine).toHaveText(updatedIntro)

        const adminContext = await browser.newContext({
          baseURL,
          ignoreHTTPSErrors,
          timezoneId,
          viewport,
          colorScheme: 'light',
          storageState: admins.primary(),
        })
        try {
          const admin = await adminContext.newPage()
          await gotoPage(expect, admin, adminPath, PAGE_READY)
          const visibility = admin.getByTestId(
            `contacts-admin-contact-visibility-${projectSite.id}`,
          )
          await expect(visibility).toBeChecked()
          await visibility.click()
          await expect(visibility).toBeEnabled()
          await expect(visibility).not.toBeChecked()
          await expect(blockHeadings).toHaveText([support.title])
          await expect(supportLinks).toHaveText(orderedSupportLinks)
          await document.unchanged()

          await visibility.click()
          await expect(visibility).toBeEnabled()
          await expect(visibility).toBeChecked()
          await expect(blockHeadings).toHaveText([project.title, support.title])
          await expect(projectLink).toHaveText(projectSite.value)
          await expect(supportLinks).toHaveText(orderedSupportLinks)
          await document.unchanged()
        } finally {
          await adminContext.close()
        }
      })
    } finally {
      await document.dispose()
    }
  })

  test('admin opens Contacts from the dashboard, receives both live lists and keeps them after reload', async ({
    browser,
    contacts,
    cleanup,
  }) => {
    const intro = 'Direct channels for the team.'
    await contacts.introLine('')
    const page = await newScopedPage(browser, cleanup, admins.primary())
    await gotoPage(
      expect,
      page,
      resolveHilosPath(HilosPages.DASHBOARD),
      PAGE_READY,
    )

    const heading = page.getByRole('heading', { level: 1 })
    const content = page.getByTestId('contacts-admin-content')
    const document = await watchClientDocument(page)
    try {
      await page.getByTestId(`dashboard-card-${HilosPages.CONTACTS}`).click()
      await expectPageReady(expect, page)
      await expect.poll(() => new URL(page.url()).pathname).toBe(adminPath)
      await expect(heading).toHaveText('Contacts')
      await expect(
        content.getByTestId('contacts-admin-intro-empty'),
      ).toBeVisible()
      await expect(content.getByTestId('contacts-admin-empty')).toBeVisible()
      await document.unchanged()

      await contacts.introLine(intro)
      const press = await contacts.block({ title: 'Press', position: 2 })
      const support = await contacts.block({ title: 'Support', position: 1 })
      const hidden = await contacts.contact({
        blockId: support.id,
        type: 'email',
        value: 'draft-admin@example.com',
        label: 'Draft inbox',
        visible: false,
        position: 2,
      })
      const visible = await contacts.contact({
        blockId: support.id,
        type: 'email',
        value: 'support@example.com',
        label: 'Support desk',
        position: 1,
      })
      const supportSection = content.getByTestId(
        `contacts-admin-block-${support.id}`,
      )
      const hiddenRow = supportSection.getByTestId(
        `contacts-admin-contact-${hidden.id}`,
      )
      const visibleRow = supportSection.getByTestId(
        `contacts-admin-contact-${visible.id}`,
      )
      const pressSection = content.getByTestId(
        `contacts-admin-block-${press.id}`,
      )

      const expectSavedContacts = async () => {
        await expect(
          content.getByTestId('contacts-admin-intro-line'),
        ).toHaveText(intro)
        await expect(content.getByRole('heading', { level: 3 })).toHaveText([
          support.title,
          press.title,
        ])
        await expect(supportSection.getByRole('link')).toHaveText([
          'Support desk',
          'Draft inbox',
        ])
        await expect(visibleRow.getByRole('link')).toHaveAttribute(
          'href',
          `mailto:${visible.value}`,
        )
        await expect(hiddenRow.getByRole('link')).toHaveAttribute(
          'href',
          `mailto:${hidden.value}`,
        )
        await expect(
          hiddenRow.getByTestId('contacts-admin-contact-hidden'),
        ).toBeVisible()
        await expect(
          pressSection.getByTestId('contacts-admin-block-empty'),
        ).toBeVisible()
      }

      await test.step('receive the intro, blocks and both contacts in the open section', async () => {
        await expectSavedContacts()
        await expect(content.getByTestId('contacts-admin-empty')).toBeHidden()
        await document.unchanged()
      })

      await test.step('reload and read the saved values', async () => {
        await page.reload()
        await expectPageReady(expect, page)
        await expect(heading).toHaveText('Contacts')
        await expectSavedContacts()
      })
    } finally {
      await document.dispose()
    }
  })

  test('admin corrects a refused block title, edits the block and deletes its contacts', async ({
    browser,
    contacts,
    cleanup,
  }) => {
    const title = await contacts.ownBlockTitle('Event inquiries')
    const renamed = await contacts.ownBlockTitle('Event and venue inquiries')
    const neighbor = await contacts.block({ title: 'General inquiries' })
    const general = await contacts.contact({
      blockId: neighbor.id,
      type: 'email',
      value: 'general@example.com',
      label: 'General inbox',
    })
    const page = await openAdminContacts(
      expect,
      browser,
      cleanup,
      admins.primary(),
      adminPath,
    )
    const creationDocument = await watchScopedDocument(page, cleanup)
    const { guest, guestDocument } = await openGuestContacts(
      expect,
      browser,
      cleanup,
      publicPath,
    )

    const created = adminBlockNamed(page, title)
    const description = 'Direct channels for event organizers.'
    await test.step('correct the overlong title and create the block with its description', async () => {
      const dialog = page.getByRole('dialog', { name: 'Add block' })
      const titleInput = dialog.getByTestId('contacts-admin-block-add-title')
      const descriptionInput = dialog.getByTestId(
        'contacts-admin-block-add-description',
      )
      const submit = dialog.getByTestId('contacts-admin-block-add-submit')
      const overLimitPrefix = 'Event inquiries for '.padEnd(255, 'x')
      const overLimitTitle = `${overLimitPrefix}x`
      const add = page.getByTestId('contacts-admin-block-add-open')
      await expect(add).toBeEnabled()
      await add.click()
      // The prefix at the limit is set at once; the one key past it is typed.
      await titleInput.fill(overLimitPrefix)
      await titleInput.press('End')
      await titleInput.pressSequentially('x', { delay: 10 })
      await expect(titleInput).toHaveValue(overLimitTitle)
      await typeInto(descriptionInput, description)
      await clickSubmit(expect, submit)
      await expect(
        dialog.getByTestId('contacts-admin-block-add-error'),
      ).toContainText('Block title must be at most 255 characters.')
      await expect(titleInput).toHaveValue(overLimitTitle)
      await expect(descriptionInput).toHaveValue(description)
      await expect(adminBlockNamed(page, overLimitTitle)).toHaveCount(0)

      await typeInto(titleInput, title)
      await clickSubmit(expect, submit)
      await expect(dialog).toBeHidden()
      await expect(created).toContainText(description)
      await expect(
        created.getByTestId('contacts-admin-block-empty'),
      ).toBeVisible()
      await creationDocument.unchanged()
    })

    const adminDocument =
      await test.step('reload and read the block created in the form', async () => {
        await page.reload()
        await expectPageReady(expect, page)
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
          'Contacts',
        )
        await expect(created).toContainText(description)
        return watchScopedDocument(page, cleanup)
      })

    const blockHook = await created.getAttribute('data-id')
    const blockId = Number(blockHook?.slice('contacts-admin-block-'.length))
    const block = page.getByTestId(`contacts-admin-block-${blockId}`)
    const event = await contacts.contact({
      blockId,
      type: 'email',
      value: 'events@example.com',
      label: 'Event desk',
    })
    const internal = await contacts.contact({
      blockId,
      type: 'email',
      value: 'event-staff@example.com',
      visible: false,
    })
    const publicBlock = guestBlockNamed(guest, renamed)
    await test.step('rename the same block while its contact stays on the guest page', async () => {
      await expect(
        guestBlockNamed(guest, title).getByTestId('contacts-link'),
      ).toHaveText(event.label!)
      await dismissToasts(page)
      const edit = block.getByTestId(`contacts-block-edit-open-${blockId}`)
      await expect(edit).toHaveAccessibleName(`Edit block ${title}`)
      await expect(edit).toBeEnabled()
      await edit.click()
      const dialog = page.getByRole('dialog', { name: 'Edit block' })
      await expect(
        dialog.getByTestId('contacts-block-edit-description'),
      ).toHaveValue(description)
      await typeInto(dialog.getByTestId('contacts-block-edit-title'), renamed)
      await clickSubmit(
        expect,
        dialog.getByTestId('contacts-block-edit-submit'),
      )
      await expect(dialog).toBeHidden()
      await expect(block.getByRole('heading', { level: 3 })).toHaveText(renamed)
      await expect(publicBlock).toContainText(description)
      await expect(publicBlock.getByTestId('contacts-link')).toHaveText(
        event.label!,
      )
      await adminDocument.unchanged()
    })

    const remove = block.getByTestId(`contacts-block-delete-open-${blockId}`)
    const dialog = page.getByRole('dialog', { name: 'Delete block' })
    await test.step('cancel keeps the block and both of its contacts', async () => {
      await dismissToasts(page)
      await expect(remove).toHaveAccessibleName(`Delete block ${renamed}`)
      await expect(remove).toBeEnabled()
      await remove.click()
      await expect(
        dialog.getByTestId('contacts-block-delete-summary'),
      ).toContainText(`Block "${renamed}" and its 2 contacts will be deleted.`)
      await dialog.getByTestId('contacts-block-delete-cancel').click()
      await expect(dialog).toBeHidden()
      await expect(remove).toBeFocused()
      await expect(
        block.getByTestId(`contacts-admin-contact-${event.id}`),
      ).toBeVisible()
      await expect(
        block.getByTestId(`contacts-admin-contact-${internal.id}`),
      ).toBeVisible()
      await expect(publicBlock.getByTestId('contacts-link')).toHaveText(
        event.label!,
      )
    })

    await test.step('confirm removes the block and its contacts, leaving the neighboring block', async () => {
      await remove.click()
      await clickSubmit(
        expect,
        dialog.getByTestId('contacts-block-delete-confirm'),
      )
      await expect(dialog).toBeHidden()
      await expect(block).toHaveCount(0)
      await expect(
        page.getByTestId(`contacts-admin-contact-${event.id}`),
      ).toHaveCount(0)
      await expect(
        page.getByTestId(`contacts-admin-contact-${internal.id}`),
      ).toHaveCount(0)
      await expect(page.getByTestId('contacts-admin-content')).toBeFocused()
      await expect(
        page
          .getByTestId(`contacts-admin-block-${neighbor.id}`)
          .getByTestId(`contacts-admin-contact-${general.id}`)
          .getByRole('link'),
      ).toHaveText(general.label!)
      await expect(publicBlock).toHaveCount(0)
      await expect(
        guest.getByRole('link', { name: event.label!, exact: true }),
      ).toHaveCount(0)
      await expect(
        guestBlockNamed(guest, neighbor.title).getByTestId('contacts-link'),
      ).toHaveText(general.label!)
      await adminDocument.unchanged()
      await guestDocument.unchanged()
    })
  })

  test('admin corrects an invalid email, moves the contact and deletes it from the live list', async ({
    browser,
    contacts,
    cleanup,
  }) => {
    const source = await contacts.block({ title: 'Contact intake' })
    const destination = await contacts.block({ title: 'Customer service' })
    const email = 'service@example.com'
    const label = 'Intake desk'
    const editedLabel = 'Customer service desk'
    const href = `mailto:${email}`
    const intro = 'For service inquiries, contact our team.'
    await contacts.introLine(intro)
    const page = await openAdminContacts(
      expect,
      browser,
      cleanup,
      admins.primary(),
      adminPath,
    )
    const adminDocument = await watchScopedDocument(page, cleanup)
    const { guest, guestDocument } = await openGuestContacts(
      expect,
      browser,
      cleanup,
      publicPath,
    )
    const guestEmpty = guest.getByTestId('contacts-empty')
    const guestIntro = guest.getByTestId('contacts-intro-line')
    await expect(guestIntro).toHaveText(intro)

    const sourceBlock = page.getByTestId(`contacts-admin-block-${source.id}`)
    const destinationBlock = page.getByTestId(
      `contacts-admin-block-${destination.id}`,
    )
    const guestSource = guestBlockNamed(guest, source.title)
    const guestDestination = guestBlockNamed(guest, destination.title)
    const dialog = page.getByRole('dialog', { name: /^(Add|Edit) contact$/ })
    const submit = dialog.getByTestId('hilos-contact-modal-submit')
    const created = sourceBlock
      .getByTestId(/^contacts-admin-contact-\d+$/)
      .filter({
        has: page.getByRole('link', { name: label, exact: true }),
      })

    await test.step('keep the refused email draft and create the corrected contact', async () => {
      await sourceBlock
        .getByTestId(`contacts-admin-add-contact-${source.id}`)
        .click()
      const value = dialog.getByTestId('hilos-contact-modal-value')
      const labelInput = dialog.getByTestId('hilos-contact-modal-label')
      await typeInto(value, 'not-an-email')
      await typeInto(labelInput, label)
      await clickSubmit(expect, submit)
      await expect(
        dialog.getByTestId('hilos-contact-modal-error'),
      ).toContainText('Enter a valid email address.')
      await expect(value).toHaveValue('not-an-email')
      await expect(labelInput).toHaveValue(label)
      await expect(
        sourceBlock.getByTestId('contacts-admin-block-empty'),
      ).toBeVisible()
      await expect(guestSource).toHaveCount(0)

      await typeInto(value, email)
      await clickSubmit(expect, submit)
      await expect(dialog).toBeHidden()
      await expect(created.getByRole('link')).toHaveAttribute('href', href)
      await expect(guestSource.getByTestId('contacts-link')).toHaveText(label)
      await expect(guestSource.getByTestId('contacts-link')).toHaveAttribute(
        'href',
        href,
      )
      await expect(guestEmpty).toBeHidden()
      await adminDocument.unchanged()
      await guestDocument.unchanged()
    })

    const rowHook = (await created.getAttribute('data-id'))!
    const moved = destinationBlock.getByTestId(rowHook)
    const guestLink = guestDestination.getByTestId('contacts-link')
    await test.step('edit the label and move the same row into its new block', async () => {
      await dismissToasts(page)
      await created.getByTestId(/^contacts-admin-contact-edit-\d+$/).click()
      await typeInto(
        dialog.getByTestId('hilos-contact-modal-label'),
        editedLabel,
      )
      await dialog
        .getByTestId('hilos-contact-modal-block')
        .selectOption(String(destination.id))
      await clickSubmit(expect, submit)
      await expect(dialog).toBeHidden()
      await expect(sourceBlock.getByTestId(rowHook)).toHaveCount(0)
      await expect(moved.getByRole('link')).toHaveText(editedLabel)
      await expect(guestSource).toHaveCount(0)
      await expect(guestLink).toHaveText(editedLabel)
      await adminDocument.unchanged()
      await guestDocument.unchanged()
    })

    await test.step('a fresh guest document reads the saved destination and link', async () => {
      const coldGuest = await guest.context().newPage()
      cleanup.defer(() => coldGuest.close())
      await gotoPage(expect, coldGuest, publicPath, PAGE_READY)
      await expect(coldGuest.getByRole('heading', { level: 1 })).toHaveText(
        'Contacts',
      )
      await expect(guestBlockNamed(coldGuest, source.title)).toHaveCount(0)
      const coldLink = guestBlockNamed(
        coldGuest,
        destination.title,
      ).getByTestId('contacts-link')
      await expect(coldLink).toHaveText(editedLabel)
      await expect(coldLink).toHaveAttribute('href', href)
    })

    await test.step('cancel keeps the moved contact and confirmation removes its last guest block', async () => {
      await dismissToasts(page)
      const remove = moved.getByTestId(/^contacts-admin-contact-delete-\d+$/)
      const confirmation = page.getByRole('dialog', { name: 'Delete contact' })
      await expect(remove).toHaveAccessibleName(`Delete contact ${editedLabel}`)
      await remove.click()
      await expect(
        confirmation.getByTestId('hilos-contacts-contact-delete-label'),
      ).toHaveText(editedLabel)
      await expect
        .poll(() =>
          confirmation.evaluate((root) =>
            root.contains(document.activeElement),
          ),
        )
        .toBe(true)
      await confirmation
        .getByTestId('hilos-contacts-contact-delete-cancel')
        .click()
      await expect(confirmation).toBeHidden()
      await expect(remove).toBeFocused()
      await expect(moved).toBeVisible()
      await expect(guestLink).toHaveText(editedLabel)

      await remove.click()
      await clickSubmit(
        expect,
        confirmation.getByTestId('hilos-contacts-contact-delete-confirm'),
      )
      await expect(confirmation).toBeHidden()
      await expect(moved).toHaveCount(0)
      await expect(
        destinationBlock.getByTestId('contacts-admin-block-empty'),
      ).toBeVisible()
      await expect(page.getByTestId('contacts-admin-content')).toBeFocused()
      await expect(guestDestination).toHaveCount(0)
      await expect(
        guest.getByRole('link', { name: editedLabel, exact: true }),
      ).toHaveCount(0)
      await expect(guestEmpty).toBeVisible()
      await expect(guestEmpty).toHaveText('No contacts yet.')
      await expect(guestIntro).toHaveText(intro)
      await adminDocument.unchanged()
      await guestDocument.unchanged()
    })
  })

  test('admin hides and restores the same contact on an open guest page', async ({
    browser,
    contacts,
    cleanup,
  }) => {
    const block = await contacts.block({ title: 'Published desk' })
    const contact = await contacts.contact({
      blockId: block.id,
      type: 'email',
      value: 'desk@example.com',
      label: 'Public desk',
      position: 1,
    })
    const neighbor = await contacts.contact({
      blockId: block.id,
      type: 'email',
      value: 'general-desk@example.com',
      label: 'General desk',
      position: 2,
    })
    const page = await openAdminContacts(
      expect,
      browser,
      cleanup,
      admins.primary(),
      adminPath,
    )
    const adminDocument = await watchScopedDocument(page, cleanup)
    const { guest, guestDocument } = await openGuestContacts(
      expect,
      browser,
      cleanup,
      publicPath,
    )

    const row = page.getByTestId(`contacts-admin-contact-${contact.id}`)
    const visibility = row.getByTestId(
      `contacts-admin-contact-visibility-${contact.id}`,
    )
    const hidden = row.getByTestId('contacts-admin-contact-hidden')
    const guestBlock = guestBlockNamed(guest, block.title)
    const guestLinks = guestBlock.getByRole('link')
    await expect(guestLinks).toHaveText([contact.label!, neighbor.label!])
    await expect(visibility).toBeChecked()

    await test.step('hide the contact while its visible neighbor stays in the guest block', async () => {
      await visibility.click()
      await expect(visibility).toBeEnabled()
      await expect(visibility).not.toBeChecked()
      await expect(hidden).toBeVisible()
      await expect(guestLinks).toHaveText([neighbor.label!])
      await adminDocument.unchanged()
      await guestDocument.unchanged()
    })

    await test.step('show restores the link to its position beside its neighbor', async () => {
      await visibility.click()
      await expect(visibility).toBeEnabled()
      await expect(visibility).toBeChecked()
      await expect(hidden).toHaveCount(0)
      await expect(guestLinks).toHaveText([contact.label!, neighbor.label!])
      await expect(
        guestBlock.getByRole('link', { name: contact.label!, exact: true }),
      ).toHaveAttribute('href', `mailto:${contact.value}`)
      await adminDocument.unchanged()
      await guestDocument.unchanged()
    })
  })

  test('admin changes and clears the intro on an open guest page', async ({
    browser,
    contacts,
    cleanup,
  }) => {
    const original = 'Our team welcomes your questions.'
    const updated = 'For general inquiries, contact the team.'
    await contacts.introLine(original)
    const page = await openAdminContacts(
      expect,
      browser,
      cleanup,
      admins.primary(),
      adminPath,
    )
    const adminDocument = await watchScopedDocument(page, cleanup)
    const { guest, guestDocument } = await openGuestContacts(
      expect,
      browser,
      cleanup,
      publicPath,
    )

    const guestLine = guest.getByTestId('contacts-intro-line')
    const adminLine = page.getByTestId('contacts-admin-intro-line')
    const open = page.getByTestId('contacts-intro-line-edit-open')
    const dialog = page.getByRole('dialog', { name: 'Edit intro line' })
    const input = dialog.getByTestId('contacts-intro-line-edit-input')
    const save = dialog.getByTestId('contacts-intro-line-edit-submit')
    await expect(guestLine).toHaveText(original)

    await test.step('save shows the changed line on both open pages', async () => {
      await open.click()
      await expect(input).toHaveValue(original)
      await typeInto(input, updated)
      await clickSubmit(expect, save)
      await expect(dialog).toBeHidden()
      await expect(adminLine).toHaveText(updated)
      await expect(guestLine).toHaveText(updated)
      await adminDocument.unchanged()
      await guestDocument.unchanged()
    })

    await test.step('clear removes the public line', async () => {
      await dismissToasts(page)
      await open.click()
      await expect(input).toHaveValue(updated)
      await input.fill('')
      await clickSubmit(expect, save)
      await expect(dialog).toBeHidden()
      await expect(page.getByTestId('contacts-admin-intro-empty')).toBeVisible()
      await expect(guestLine).toHaveCount(0)
      await adminDocument.unchanged()
      await guestDocument.unchanged()
    })
  })

  test('keyboard moves reorder blocks and contacts live and focus the available arrow on the same row', async ({
    browser,
    contacts,
    cleanup,
  }) => {
    const support = await contacts.block({
      title: 'Support order',
      position: 1,
    })
    const sales = await contacts.block({ title: 'Sales order', position: 2 })
    const desk = await contacts.contact({
      blockId: support.id,
      type: 'email',
      value: 'order-desk@example.com',
      label: 'Support desk',
      position: 1,
    })
    const team = await contacts.contact({
      blockId: support.id,
      type: 'email',
      value: 'order-team@example.com',
      label: 'Support team',
      position: 2,
    })
    const billing = await contacts.contact({
      blockId: support.id,
      type: 'email',
      value: 'order-billing@example.com',
      label: 'Support billing',
      position: 3,
    })
    await contacts.contact({
      blockId: sales.id,
      type: 'email',
      value: 'order-sales@example.com',
      label: 'Sales desk',
    })
    const page = await openAdminContacts(
      expect,
      browser,
      cleanup,
      admins.primary(),
      adminPath,
    )
    const adminDocument = await watchScopedDocument(page, cleanup)
    const { guest, guestDocument } = await openGuestContacts(
      expect,
      browser,
      cleanup,
      publicPath,
    )

    const adminBlocks = page.getByTestId(/^contacts-admin-block-\d+$/)
    const salesBlock = page.getByTestId(`contacts-admin-block-${sales.id}`)
    const adminTitles = adminBlockNamed(page, support.title)
      .or(adminBlockNamed(page, sales.title))
      .getByRole('heading', { level: 3 })
    const guestTitles = guestBlockNamed(guest, support.title)
      .or(guestBlockNamed(guest, sales.title))
      .getByRole('heading', { level: 2 })
    await test.step('move Sales to the first block and back on both open pages', async () => {
      const up = page.getByTestId(`contacts-admin-block-move-up-${sales.id}`)
      const down = page.getByTestId(
        `contacts-admin-block-move-down-${sales.id}`,
      )
      await expect(up).toHaveAccessibleName(`Move block ${sales.title} up`)
      await expect(down).toHaveAccessibleName(`Move block ${sales.title} down`)
      await expect(adminTitles).toHaveText([support.title, sales.title])
      await expect(guestTitles).toHaveText([support.title, sales.title])
      const blockTitles = await adminBlocks
        .getByRole('heading', { level: 3 })
        .allTextContents()
      const start = blockTitles.findIndex(
        (title) => title.trim() === sales.title,
      )
      await page.bringToFront()
      await expect(up).toBeEnabled()
      await up.focus()
      for (let index = start - 1; index >= 0; index--) {
        await page.keyboard.press('Enter')
        await expect(up).not.toHaveAttribute('aria-busy', 'true')
        await expect(adminBlocks.nth(index).and(salesBlock)).toBeVisible()
        if (index > 0) {
          await expect(up).toBeFocused()
        }
      }
      await expect(adminTitles).toHaveText([sales.title, support.title])
      await expect(guestTitles).toHaveText([sales.title, support.title])
      await expect(up).toBeDisabled()
      await expect(down).toBeEnabled()
      await expect(down).toBeFocused()
      await adminDocument.unchanged()
      await guestDocument.unchanged()

      for (let index = 1; index <= start; index++) {
        await page.keyboard.press('Enter')
        await expect(down).not.toHaveAttribute('aria-busy', 'true')
        await expect(adminBlocks.nth(index).and(salesBlock)).toBeVisible()
        const nextArrow = index === blockTitles.length - 1 ? up : down
        await expect(nextArrow).toBeEnabled()
        await expect(nextArrow).toBeFocused()
      }
      await expect(adminTitles).toHaveText([support.title, sales.title])
      await expect(guestTitles).toHaveText([support.title, sales.title])
      await adminDocument.unchanged()
      await guestDocument.unchanged()
    })

    await test.step('two Enter presses move the support desk through the middle to the last position', async () => {
      const adminLinks = page
        .getByTestId(`contacts-admin-block-${support.id}`)
        .getByRole('link')
      const guestLinks = guestBlockNamed(guest, support.title).getByTestId(
        'contacts-link',
      )
      const up = page.getByTestId(`contacts-admin-contact-move-up-${desk.id}`)
      const down = page.getByTestId(
        `contacts-admin-contact-move-down-${desk.id}`,
      )
      await expect(up).toHaveAccessibleName(`Move contact ${desk.label!} up`)
      await expect(down).toHaveAccessibleName(
        `Move contact ${desk.label!} down`,
      )
      await expect(adminLinks).toHaveText([
        desk.label!,
        team.label!,
        billing.label!,
      ])
      await expect(guestLinks).toHaveText([
        desk.label!,
        team.label!,
        billing.label!,
      ])
      await expect(down).toBeEnabled()
      await expect(up).toBeDisabled()
      await down.focus()
      await page.keyboard.press('Enter')
      await expect(down).not.toHaveAttribute('aria-busy', 'true')
      await expect(adminLinks).toHaveText([
        team.label!,
        desk.label!,
        billing.label!,
      ])
      await expect(guestLinks).toHaveText([
        team.label!,
        desk.label!,
        billing.label!,
      ])
      await expect(down).toBeEnabled()
      await expect(down).toBeFocused()
      await adminDocument.unchanged()
      await guestDocument.unchanged()

      await page.keyboard.press('Enter')
      await expect(down).not.toHaveAttribute('aria-busy', 'true')
      await expect(down).toBeDisabled()
      await expect(up).toBeEnabled()
      await expect(up).toBeFocused()
      await expect(adminLinks).toHaveText([
        team.label!,
        billing.label!,
        desk.label!,
      ])
      await expect(guestLinks).toHaveText([
        team.label!,
        billing.label!,
        desk.label!,
      ])
      await adminDocument.unchanged()
      await guestDocument.unchanged()
    })
  })

  test('two admins merge a title draft and a cleared block description on the open guest page', async ({
    browser,
    contacts,
    cleanup,
  }) => {
    const description = 'Direct media inquiries.'
    const renamed = 'Media and press contacts'
    const block = await contacts.block({ title: 'Press contacts', description })
    const contact = await contacts.contact({
      blockId: block.id,
      type: 'email',
      value: 'press@example.com',
      label: 'Press desk',
    })
    const page = await openAdminContacts(
      expect,
      browser,
      cleanup,
      admins.primary(),
      adminPath,
    )
    const adminDocument = await watchScopedDocument(page, cleanup)
    const other = await openAdminContacts(
      expect,
      browser,
      cleanup,
      admins.secondary(),
      adminPath,
    )
    const otherDocument = await watchScopedDocument(other, cleanup)
    const { guest, guestDocument } = await openGuestContacts(
      expect,
      browser,
      cleanup,
      publicPath,
    )

    const original = guestBlockNamed(guest, block.title)
    const opener = `contacts-block-edit-open-${block.id}`
    const dialog = page.getByRole('dialog', { name: 'Edit block' })
    const adminTitles = [page, other].map((admin) =>
      admin
        .getByTestId(`contacts-admin-block-${block.id}`)
        .getByRole('heading', { level: 3 }),
    )
    const titleInput = dialog.getByTestId('contacts-block-edit-title')
    const descriptionInput = dialog.getByTestId(
      'contacts-block-edit-description',
    )

    for (const title of adminTitles) {
      await expect(title.locator('..').locator('p')).toHaveText(description)
    }
    await expect(original.locator('p')).toHaveText(description)
    await expect(original.getByTestId('contacts-link')).toHaveText(
      contact.label!,
    )
    await page.getByTestId(opener).click()
    await expect(titleInput).toHaveValue(block.title)
    await expect(descriptionInput).toHaveValue(description)
    await typeInto(titleInput, renamed)

    await test.step('the second admin clears the description and the open draft takes the change', async () => {
      await other.getByTestId(opener).click()
      const otherDialog = other.getByRole('dialog', { name: 'Edit block' })
      await otherDialog.getByTestId('contacts-block-edit-description').fill('')
      await clickSubmit(
        expect,
        otherDialog.getByTestId('contacts-block-edit-submit'),
      )
      await expect(otherDialog).toBeHidden()
      const clearedBlock = original.filter({ hasNot: guest.locator('p') })
      await expect(
        clearedBlock.getByRole('link', { name: contact.label!, exact: true }),
      ).toBeVisible()
      await expect(descriptionInput).toHaveValue('')
      await expect(titleInput).toHaveValue(renamed)
      await adminDocument.unchanged()
      await otherDocument.unchanged()
      await guestDocument.unchanged()
    })

    await test.step('save the drafted title with the incoming description still cleared', async () => {
      await clickSubmit(
        expect,
        dialog.getByTestId('contacts-block-edit-submit'),
      )
      await expect(dialog).toBeHidden()
      for (const title of adminTitles) {
        await expect(title).toHaveText(renamed)
        await expect(title.locator('..').locator('p')).toHaveCount(0)
      }
      const updated = guestBlockNamed(guest, renamed)
      await expect(updated.getByTestId('contacts-link')).toHaveText(
        contact.label!,
      )
      await expect(updated.locator('p')).toHaveCount(0)
      await adminDocument.unchanged()
      await otherDocument.unchanged()
      await guestDocument.unchanged()
    })
  })

  test('two admins merge a contact move draft and a label edit on the open guest page', async ({
    browser,
    contacts,
    cleanup,
  }) => {
    const source = await contacts.block({ title: 'Move origin' })
    const destination = await contacts.block({ title: 'Move destination' })
    const contact = await contacts.contact({
      blockId: source.id,
      type: 'email',
      value: 'moving@example.com',
      label: 'Before the move',
    })
    const resident = await contacts.contact({
      blockId: destination.id,
      type: 'email',
      value: 'destination@example.com',
      label: 'Destination inbox',
    })
    const label = 'Label edited elsewhere'
    const page = await openAdminContacts(
      expect,
      browser,
      cleanup,
      admins.primary(),
      adminPath,
    )
    const adminDocument = await watchScopedDocument(page, cleanup)
    const other = await openAdminContacts(
      expect,
      browser,
      cleanup,
      admins.secondary(),
      adminPath,
    )
    const otherDocument = await watchScopedDocument(other, cleanup)
    const { guest, guestDocument } = await openGuestContacts(
      expect,
      browser,
      cleanup,
      publicPath,
    )

    const guestSource = guestBlockNamed(guest, source.title)
    const guestDestination = guestBlockNamed(guest, destination.title)
    const rowHook = `contacts-admin-contact-${contact.id}`
    const opener = `contacts-admin-contact-edit-${contact.id}`
    const dialog = page.getByRole('dialog', { name: 'Edit contact' })
    const blockSelect = dialog.getByTestId('hilos-contact-modal-block')
    const labelInput = dialog.getByTestId('hilos-contact-modal-label')
    await expect(guestSource.getByTestId('contacts-link')).toHaveText(
      contact.label!,
    )
    await expect(guestDestination.getByTestId('contacts-link')).toHaveText(
      resident.label!,
    )
    await page.getByTestId(opener).click()
    await expect(blockSelect).toHaveValue(String(source.id))
    await blockSelect.selectOption(String(destination.id))

    await test.step('the second admin edits the label and the open move draft takes it', async () => {
      await other.getByTestId(opener).click()
      const otherDialog = other.getByRole('dialog', { name: 'Edit contact' })
      await typeInto(
        otherDialog.getByTestId('hilos-contact-modal-label'),
        label,
      )
      await clickSubmit(
        expect,
        otherDialog.getByTestId('hilos-contact-modal-submit'),
      )
      await expect(otherDialog).toBeHidden()
      await expect(guestSource.getByTestId('contacts-link')).toHaveText(label)
      await expect(labelInput).toHaveValue(label)
      await expect(blockSelect).toHaveValue(String(destination.id))
      await adminDocument.unchanged()
      await otherDocument.unchanged()
      await guestDocument.unchanged()
    })

    await test.step('saving appends the same contact with the incoming label in all open pages', async () => {
      await clickSubmit(
        expect,
        dialog.getByTestId('hilos-contact-modal-submit'),
      )
      await expect(dialog).toBeHidden()
      const orderedLabels = [resident.label!, label]
      for (const admin of [page, other]) {
        const sourceBlock = admin.getByTestId(
          `contacts-admin-block-${source.id}`,
        )
        const destinationBlock = admin.getByTestId(
          `contacts-admin-block-${destination.id}`,
        )
        await expect(sourceBlock.getByTestId(rowHook)).toHaveCount(0)
        await expect(
          destinationBlock.getByTestId(rowHook).getByRole('link'),
        ).toHaveText(label)
        await expect(destinationBlock.getByRole('link')).toHaveText(
          orderedLabels,
        )
      }
      await expect(guestSource).toHaveCount(0)
      await expect(guestDestination.getByTestId('contacts-link')).toHaveText(
        orderedLabels,
      )
      await adminDocument.unchanged()
      await otherDocument.unchanged()
      await guestDocument.unchanged()
    })
  })

  test('viewer reads Contacts and cannot save an edit through the form', async ({
    browser,
    contacts,
    cleanup,
  }) => {
    const description = 'Questions about our services.'
    const label = 'Service inbox'
    const block = await contacts.block({
      title: 'Service contacts',
      description,
    })
    const contact = await contacts.contact({
      blockId: block.id,
      type: 'email',
      value: 'viewer-service@example.com',
      label,
    })
    const page = await openAdminContacts(
      expect,
      browser,
      cleanup,
      admins.primary(),
      adminPath,
    )
    const viewer = await newScopedPage(browser, cleanup)
    let restored = false
    cleanup.defer(async () => {
      if (!restored) await setAdminViewMode(false)
    })
    await setAdminViewMode(true)

    await test.step('read the saved block and contact through the viewer section', async () => {
      await gotoPage(expect, viewer, adminPath, PAGE_READY)
      await expect(viewer.getByRole('heading', { level: 1 })).toHaveText(
        'Contacts',
      )
      await expect(viewer.getByTestId('view-mode-banner')).toBeVisible()
      const viewerBlock = viewer.getByTestId(`contacts-admin-block-${block.id}`)
      await expect(viewerBlock.getByRole('heading', { level: 3 })).toHaveText(
        block.title,
      )
      await expect(viewerBlock).toContainText(description)
      const link = viewerBlock
        .getByTestId(`contacts-admin-contact-${contact.id}`)
        .getByRole('link')
      await expect(link).toHaveText(label)
      await expect(link).toHaveAttribute('href', `mailto:${contact.value}`)
    })

    await test.step('saving is unavailable and discarding the draft leaves the original data', async () => {
      await viewer.getByTestId(`contacts-block-edit-open-${block.id}`).click()
      const dialog = viewer.getByRole('dialog', { name: 'Edit block' })
      const titleInput = dialog.getByTestId('contacts-block-edit-title')
      const draft = 'A viewer draft'
      await expect(titleInput).toHaveValue(block.title)
      await typeInto(titleInput, draft)
      const save = dialog.getByTestId('contacts-block-edit-submit')
      await expect(save).toBeDisabled()
      await expect(save).toHaveAccessibleDescription(
        `${HILOS_VIEW_MODE_COPY.mark} · ${HILOS_VIEW_MODE_COPY.explanation}`,
      )
      await titleInput.press('Enter')
      await expect(dialog).toBeVisible()
      await expect(titleInput).toHaveValue(draft)
      await dialog.getByTestId('contacts-block-edit-cancel').click()
      await clickSubmit(expect, viewer.getByTestId('modal-confirm-discard'))
      await expect(dialog).toBeHidden()
      await setAdminViewMode(false)
      restored = true

      await page.reload()
      await expectPageReady(expect, page)
      const saved = page.getByTestId(`contacts-admin-block-${block.id}`)
      await expect(saved.getByRole('heading', { level: 3 })).toHaveText(
        block.title,
      )
      await expect(saved).toContainText(description)
      await expect(
        saved
          .getByTestId(`contacts-admin-contact-${contact.id}`)
          .getByRole('link'),
      ).toHaveText(label)
    })
  })

  return admins
}

async function newScopedPage(
  browser: Browser,
  cleanup: TestCleanup,
  storageState?: AdminStorageState,
): Promise<Page> {
  const context = await browser.newContext({
    colorScheme: 'light',
    ...(storageState ? { storageState } : {}),
  })
  cleanup.defer(() => context.close())
  return context.newPage()
}

async function openAdminContacts(
  expect: Expect,
  browser: Browser,
  cleanup: TestCleanup,
  storageState: AdminStorageState,
  path: string,
): Promise<Page> {
  const admin = await newScopedPage(browser, cleanup, storageState)
  await gotoPage(expect, admin, path, PAGE_READY)
  await expect(admin.getByRole('heading', { level: 1 })).toHaveText('Contacts')
  return admin
}

async function openGuestContacts(
  expect: Expect,
  browser: Browser,
  cleanup: TestCleanup,
  path: string,
) {
  const guest = await newScopedPage(browser, cleanup)
  await gotoPage(expect, guest, path, PAGE_READY)
  await expect(guest.getByRole('heading', { level: 1 })).toHaveText('Contacts')
  const guestDocument = await watchScopedDocument(guest, cleanup)
  return { guest, guestDocument }
}

async function watchScopedDocument(page: Page, cleanup: TestCleanup) {
  const document = await watchClientDocument(page)
  cleanup.defer(document.dispose)
  return document
}

function adminBlockNamed(page: Page, name: string) {
  return page.getByTestId(/^contacts-admin-block-\d+$/).filter({
    has: page.getByRole('heading', { level: 3, name, exact: true }),
  })
}

function guestBlockNamed(page: Page, name: string) {
  return page.getByTestId('contacts-block').filter({
    has: page.getByRole('heading', { level: 2, name, exact: true }),
  })
}
