import { expect, test as base } from '../test.js'

import {
  PAGE_READY,
  cleanupFixtures,
  clickSubmit,
  createTestAdmin,
  dismissToasts,
  expectPageReady,
  gotoPage,
  liesAbove,
  typeInto,
  watchClientDocument,
  type TestCleanup,
} from '../../../../../framework/frontend/e2e/index.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { setAdminViewMode } from '../../../../../framework/frontend/scripts/adminViewMode.mjs'
import {
  clearContact,
  clearContactBlock,
  setContactsIntroLine,
} from '../../../../../framework/frontend/scripts/contacts.mjs'
import {
  contactsFixtures,
  type ContactsFixtureScope,
} from '../../../../../framework/frontend/scripts/contactsFixtures.mjs'

// The Contacts feature on Angular: the public /contacts page and the
// /hilos/contacts section reached without a reload, with live lists, admin
// actions and edits that merge incoming changes while a dialog stays open.

const test = base.extend<{
  contacts: ContactsFixtureScope
  cleanup: TestCleanup
}>({
  contacts: contactsFixtures,
  cleanup: cleanupFixtures,
})

// All tests share one live daemon and the contacts tables; run in file order
// so the empty, public and admin scenarios do not race over them.
test.describe.configure({ mode: 'default' })

const INITIAL_INTRO_LINE = 'Questions or ideas — reach out directly.'
const UPDATED_INTRO_LINE = 'Updated intro line for live visitors.'

const HIDDEN_CONTACT_EMAIL = 'hidden-draft-2503@example.com'
const HIDDEN_CONTACT_LABEL = 'Hidden Draft Contact 2503'
const EMPTY_BLOCK_TITLE = 'Draft Empty Block 2503'

test('site map opens the empty public contacts page without a footer link or reload', async ({
  page,
}) => {
  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })

  await gotoPage(expect, page, '/')
  await expect(page.getByTestId('conn-state')).toHaveText('connected')
  const loadsAfterColdLoad = fullLoads
  const document = await watchClientDocument(page)

  try {
    await expect(
      page.getByTestId(`footer-link-${HilosPages.PUBLIC_CONTACTS}`),
    ).toHaveCount(0)

    await page.getByTestId('footer-site-map').click()
    const contactsLink = page.getByTestId(
      `site-map-link-${HilosPages.PUBLIC_CONTACTS}`,
    )
    await expect(contactsLink).toBeVisible()
    await contactsLink.click()
    await expect(page.getByRole('dialog')).toBeHidden()
    await expectPageReady(expect, page)

    await expect.poll(() => new URL(page.url()).pathname).toBe('/contacts')

    const heading = page.getByRole('heading', { level: 1 })
    await expect(heading).toHaveCount(1)
    await expect(heading).toHaveText('Contacts')

    await expect(page.getByTestId('contacts-empty')).toHaveText(
      'No contacts yet.',
    )
    await expect(page.getByTestId('contacts-block')).toHaveCount(0)
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterColdLoad)
  } finally {
    await document.dispose()
  }
})

test('public contacts shows the visible entries and follows live changes without reload', async ({
  page,
  contacts,
}) => {
  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })

  let document: Awaited<ReturnType<typeof watchClientDocument>> | null = null
  try {
    await contacts.introLine(INITIAL_INTRO_LINE)

    // Declare blocks before contacts so LIFO teardown clears contacts first.
    const supportBlock = await contacts.block({
      title: 'Support',
      description: 'Direct channels for the team.',
      position: 1,
    })
    const projectBlock = await contacts.block({
      title: 'Project',
      description: null,
      position: 2,
    })
    await contacts.block({
      title: EMPTY_BLOCK_TITLE,
      description: null,
      position: 3,
    })

    const supportDesk = await contacts.contact({
      blockId: supportBlock.id,
      type: 'email',
      value: 'support@example.com',
      label: 'Support desk',
      visible: true,
      position: 1,
    })
    await contacts.contact({
      blockId: supportBlock.id,
      type: 'email',
      value: HIDDEN_CONTACT_EMAIL,
      label: HIDDEN_CONTACT_LABEL,
      visible: false,
      position: 2,
    })
    const projectSite = await contacts.contact({
      blockId: projectBlock.id,
      type: 'website',
      value: 'https://example.com/project',
      label: null,
      visible: true,
      position: 1,
    })

    await gotoPage(
      expect,
      page,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    await expectPageReady(expect, page)

    const introLine = page.getByTestId('contacts-intro-line')
    await expect(introLine).toHaveText(INITIAL_INTRO_LINE)
    await expect(page.getByTestId('contacts-empty')).toHaveCount(0)

    const blocks = page.getByTestId('contacts-block')
    const blockTitled = (title: string) =>
      blocks.filter({
        has: page.getByRole('heading', { level: 2, name: title, exact: true }),
      })
    await expect(blocks).toHaveCount(2)

    const supportSection = blockTitled('Support')
    await expect(supportSection.locator('p')).toHaveText(
      'Direct channels for the team.',
    )
    const supportLinks = supportSection.getByTestId('contacts-link')
    await expect(supportLinks).toHaveText(['Support desk'])
    await expect(supportLinks).toHaveAttribute(
      'href',
      'mailto:support@example.com',
    )

    const projectSection = blockTitled('Project')
    await expect(projectSection.locator('p')).toHaveCount(0)
    const projectLinks = projectSection.getByTestId('contacts-link')
    await expect(projectLinks).toHaveText(['https://example.com/project'])
    await expect(projectLinks).toHaveAttribute(
      'href',
      'https://example.com/project',
    )

    await expect(page.getByText(HIDDEN_CONTACT_LABEL)).toHaveCount(0)
    await expect(page.getByText(HIDDEN_CONTACT_EMAIL)).toHaveCount(0)
    await expect(blockTitled(EMPTY_BLOCK_TITLE)).toHaveCount(0)

    const loadsBeforeLiveUpdates = fullLoads
    document = await watchClientDocument(page)

    const liveContact = await contacts.contact({
      blockId: supportBlock.id,
      type: 'telegram',
      value: '@hilos_team',
      label: 'Team Telegram',
      visible: true,
      position: 3,
    })
    await expect(supportLinks).toHaveCount(2)
    await expect(
      supportLinks.filter({ hasText: 'Team Telegram' }),
    ).toHaveAttribute('href', 'https://t.me/hilos_team')
    await document.unchanged()
    expect(fullLoads).toBe(loadsBeforeLiveUpdates)

    await setContactsIntroLine(UPDATED_INTRO_LINE)
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)
    await document.unchanged()
    expect(fullLoads).toBe(loadsBeforeLiveUpdates)

    await clearContact(projectSite.id)
    await expect(blocks).toHaveCount(1)
    await expect(projectSection).toHaveCount(0)
    await expect(supportSection).toHaveCount(1)
    await document.unchanged()
    expect(fullLoads).toBe(loadsBeforeLiveUpdates)

    await clearContact(supportDesk.id)
    await clearContact(liveContact.id)
    await expect(blocks).toHaveCount(0)
    const emptyState = page.getByTestId('contacts-empty')
    await expect(emptyState).toHaveText('No contacts yet.')
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)
    await liesAbove(introLine, emptyState)
    await document.unchanged()
    expect(fullLoads).toBe(loadsBeforeLiveUpdates)
  } finally {
    if (document !== null) {
      await document.dispose()
    }
  }
})

test('admin opens Contacts from the dashboard and receives live blocks, contacts and the intro line without reload', async ({
  page,
  contacts,
}) => {
  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })

  await createTestAdmin(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.DASHBOARD),
    PAGE_READY,
  )
  await expect(page.getByTestId('conn-state')).toHaveText('connected')
  const loadsAfterDashboard = fullLoads
  const document = await watchClientDocument(page)

  try {
    await page.getByTestId(`dashboard-card-${HilosPages.CONTACTS}`).click()
    await expectPageReady(expect, page)

    await expect
      .poll(() => new URL(page.url()).pathname)
      .toBe('/hilos/contacts')

    const heading = page.getByRole('heading', { level: 1 })
    await expect(heading).toHaveCount(1)
    await expect(heading).toHaveText('Contacts')

    const content = page.getByTestId('contacts-admin-content')
    const intro = content.getByTestId('contacts-admin-intro')
    await expect(intro.getByTestId('contacts-admin-intro-empty')).toHaveText(
      'No intro line set.',
    )
    await expect(content.getByTestId('contacts-admin-empty')).toHaveText(
      'No contact blocks yet.',
    )
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterDashboard)

    // Declare blocks before contacts so LIFO teardown clears contacts first.
    await contacts.introLine(INITIAL_INTRO_LINE)
    const emptyBlock = await contacts.block({
      title: 'Press',
      description: null,
      position: 2,
    })
    const supportBlock = await contacts.block({
      title: 'Support',
      description: 'Direct channels for the team.',
      position: 1,
    })
    const hiddenContact = await contacts.contact({
      blockId: supportBlock.id,
      type: 'email',
      value: 'draft-admin@example.com',
      label: 'Draft inbox',
      visible: false,
      position: 2,
    })
    const visibleContact = await contacts.contact({
      blockId: supportBlock.id,
      type: 'email',
      value: 'support@example.com',
      label: 'Support desk',
      visible: true,
      position: 1,
    })

    const introLine = intro.getByTestId('contacts-admin-intro-line')
    await expect(introLine).toHaveText(INITIAL_INTRO_LINE)
    await expect(intro.getByTestId('contacts-admin-intro-empty')).toHaveCount(0)
    await expect(content.getByTestId('contacts-admin-empty')).toHaveCount(0)

    const supportSection = content.getByTestId(
      `contacts-admin-block-${supportBlock.id}`,
    )
    await expect(supportSection.getByRole('heading', { level: 3 })).toHaveText(
      'Support',
    )
    await expect(
      supportSection.getByTestId('contacts-admin-block-empty'),
    ).toHaveCount(0)

    const visibleRow = supportSection.getByTestId(
      `contacts-admin-contact-${visibleContact.id}`,
    )
    await expect(visibleRow.getByRole('link')).toHaveText('Support desk')
    await expect(visibleRow.getByRole('link')).toHaveAttribute(
      'href',
      'mailto:support@example.com',
    )
    await expect(
      visibleRow.getByTestId('contacts-admin-contact-hidden'),
    ).toHaveCount(0)

    const hiddenRow = supportSection.getByTestId(
      `contacts-admin-contact-${hiddenContact.id}`,
    )
    await expect(hiddenRow.getByRole('link')).toHaveText('Draft inbox')
    await expect(
      hiddenRow.getByTestId('contacts-admin-contact-hidden'),
    ).toHaveText('Hidden')
    await expect(
      content.getByTestId('contacts-admin-contact-hidden'),
    ).toHaveCount(1)

    const emptySection = content.getByTestId(
      `contacts-admin-block-${emptyBlock.id}`,
    )
    await expect(emptySection.getByRole('heading', { level: 3 })).toHaveText(
      'Press',
    )
    await expect(
      emptySection.getByTestId('contacts-admin-block-empty'),
    ).toHaveText('No contacts in this block yet.')
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterDashboard)

    await setContactsIntroLine(UPDATED_INTRO_LINE)
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterDashboard)

    await clearContact(visibleContact.id)
    await clearContact(hiddenContact.id)
    await clearContactBlock(supportBlock.id)
    await clearContactBlock(emptyBlock.id)

    await expect(content.getByTestId('contacts-admin-empty')).toHaveText(
      'No contact blocks yet.',
    )
    await expect(supportSection).toHaveCount(0)
    await expect(emptySection).toHaveCount(0)
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterDashboard)
  } finally {
    await document.dispose()
  }
})

test('admin manages a block and updates the intro for an open guest page while a viewer can only read', async ({
  browser,
  page,
  contacts,
  cleanup,
}) => {
  const title = await contacts.ownBlockTitle('Press contacts for Polls')
  const renamed = await contacts.ownBlockTitle('Media contacts for Polls')
  const description = 'Direct media inquiries.'
  await contacts.introLine('')
  await createTestAdmin(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )

  const guestContext = await browser.newContext()
  try {
    const guest = await guestContext.newPage()
    await gotoPage(
      expect,
      guest,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    const guestDocument = await watchClientDocument(guest)
    const guestIntro = guest.getByTestId('contacts-intro-line')
    const blockNamed = (name: string, admin = page) =>
      admin.getByTestId(/^contacts-admin-block-\d+$/).filter({
        has: admin.getByRole('heading', { level: 3, name, exact: true }),
      })

    await test.step('add a block with its description', async () => {
      await page.getByTestId('contacts-admin-block-add-open').click()
      const dialog = page.getByRole('dialog', { name: 'Add block' })
      await typeInto(
        dialog.getByTestId('contacts-admin-block-add-title'),
        title,
      )
      await typeInto(
        dialog.getByTestId('contacts-admin-block-add-description'),
        description,
      )
      await clickSubmit(
        expect,
        dialog.getByTestId('contacts-admin-block-add-submit'),
      )
      await expect(dialog).toBeHidden()
      await expect(blockNamed(title)).toContainText(description)
    })

    await test.step('rename the block and keep its description', async () => {
      await blockNamed(title)
        .getByTestId(/^contacts-block-edit-open-\d+$/)
        .click()
      const dialog = page.getByRole('dialog', { name: 'Edit block' })
      await typeInto(dialog.getByTestId('contacts-block-edit-title'), renamed)
      await clickSubmit(
        expect,
        dialog.getByTestId('contacts-block-edit-submit'),
      )
      await expect(dialog).toBeHidden()
      await expect(blockNamed(renamed)).toContainText(description)
    })

    await test.step('save and clear the intro while the guest page stays open', async () => {
      const opener = page.getByTestId('contacts-intro-line-edit-open')
      const dialog = page.getByRole('dialog', { name: 'Edit intro line' })
      const input = dialog.getByTestId('contacts-intro-line-edit-input')
      const save = dialog.getByTestId('contacts-intro-line-edit-submit')
      const intro = 'Send press inquiries to our team.'
      await expect(guestIntro).toHaveCount(0)
      await dismissToasts(page)
      await opener.click()
      await typeInto(input, intro)
      await clickSubmit(expect, save)
      await expect(dialog).toBeHidden()
      await expect(guestIntro).toHaveText(intro)

      await dismissToasts(page)
      await opener.click()
      await input.fill('')
      await clickSubmit(expect, save)
      await expect(dialog).toBeHidden()
      await expect(page.getByTestId('contacts-admin-intro-empty')).toBeVisible()
      await expect(guestIntro).toHaveCount(0)
      await guestDocument.unchanged()
    })

    await test.step('open the same block as a viewer with saving disabled', async () => {
      let restored = false
      cleanup.defer(async () => {
        if (!restored) await setAdminViewMode(false)
      })
      await setAdminViewMode(true)
      const viewer = await guestContext.newPage()
      await gotoPage(
        expect,
        viewer,
        resolveHilosPath(HilosPages.CONTACTS),
        PAGE_READY,
      )
      await expect(viewer.getByTestId('view-mode-banner')).toBeVisible()
      await blockNamed(renamed, viewer)
        .getByTestId(/^contacts-block-edit-open-\d+$/)
        .click()
      const dialog = viewer.getByRole('dialog', { name: 'Edit block' })
      const titleInput = dialog.getByTestId('contacts-block-edit-title')
      await expect(titleInput).toHaveValue(renamed)
      const draftTitle = 'Viewer draft for Polls'
      await typeInto(titleInput, draftTitle)
      await expect(titleInput).toHaveValue(draftTitle)
      await expect(
        dialog.getByTestId('contacts-block-edit-submit'),
      ).toBeDisabled()
      await dialog.getByTestId('contacts-block-edit-cancel').click()
      await clickSubmit(expect, viewer.getByTestId('modal-confirm-discard'))
      await expect(dialog).toBeHidden()
      await viewer.close()
      await setAdminViewMode(false)
      restored = true
    })

    await test.step('confirm deletion and wait for the block to disappear', async () => {
      await dismissToasts(page)
      await blockNamed(renamed)
        .getByTestId(/^contacts-block-delete-open-\d+$/)
        .click()
      const dialog = page.getByRole('dialog', { name: 'Delete block' })
      await expect(
        dialog.getByTestId('contacts-block-delete-summary'),
      ).toContainText(renamed)
      await clickSubmit(
        expect,
        dialog.getByTestId('contacts-block-delete-confirm'),
      )
      await expect(dialog).toBeHidden()
      await expect(blockNamed(renamed)).toHaveCount(0)
    })
    await guestDocument.dispose()
  } finally {
    await guestContext.close()
  }
})

test('admin adds, moves, reorders, hides and deletes a contact while the open guest list follows', async ({
  browser,
  page,
  contacts,
}) => {
  const sourceTitle = 'Support channels for Polls'
  const destinationTitle = 'Project channels for Polls'
  // Both blocks are owned before the UI creates the contact. Their teardown
  // also removes the new contact wherever it is when the test ends.
  const source = await contacts.block({
    title: sourceTitle,
    description: null,
    position: 1,
  })
  const destination = await contacts.block({
    title: destinationTitle,
    description: null,
    position: 2,
  })
  const supportLabel = 'Support inbox'
  const projectLabel = 'Project inbox'
  await contacts.contact({
    blockId: source.id,
    type: 'email',
    value: 'support-polls@example.com',
    label: supportLabel,
    visible: true,
    position: 1,
  })
  await contacts.contact({
    blockId: destination.id,
    type: 'email',
    value: 'project-polls@example.com',
    label: projectLabel,
    visible: true,
    position: 1,
  })
  const label = 'Press inbox'
  const editedLabel = 'Project press inbox'
  const email = 'press-polls@example.com'

  await createTestAdmin(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )
  const guest = await browser.newPage()
  try {
    await gotoPage(
      expect,
      guest,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    const guestDocument = await watchClientDocument(guest)
    const guestBlocks = guest.getByTestId('contacts-block')
    const guestLinks = (name: string) =>
      guestBlocks
        .filter({
          has: guest.getByRole('heading', { level: 2, name, exact: true }),
        })
        .getByTestId('contacts-link')
    const sourceLinks = guestLinks(sourceTitle)
    const destinationLinks = guestLinks(destinationTitle)
    const adminSource = page.getByTestId(`contacts-admin-block-${source.id}`)
    const adminDestination = page.getByTestId(
      `contacts-admin-block-${destination.id}`,
    )
    const dialog = page.getByRole('dialog', { name: /^(Add|Edit) contact$/ })
    const value = dialog.getByTestId('hilos-contact-modal-value')
    const save = dialog.getByTestId('hilos-contact-modal-submit')
    const created = adminSource
      .getByTestId(/^contacts-admin-contact-\d+$/)
      .filter({
        has: page.getByRole('link', { name: label, exact: true }),
      })

    await test.step('keep the draft through an invalid email refusal, then create the contact', async () => {
      await adminSource
        .getByTestId(`contacts-admin-add-contact-${source.id}`)
        .click()
      await expect(dialog.getByTestId('hilos-contact-modal-type')).toHaveValue(
        'email',
      )
      await typeInto(value, 'not-an-email')
      await typeInto(dialog.getByTestId('hilos-contact-modal-label'), label)
      await clickSubmit(expect, save)
      await expect(
        dialog.getByTestId('hilos-contact-modal-error'),
      ).toContainText('Enter a valid email address.')
      await expect(value).toHaveValue('not-an-email')
      await expect(sourceLinks).toHaveText([supportLabel])

      await typeInto(value, email)
      await clickSubmit(expect, save)
      await expect(dialog).toBeHidden()
      await expect(created.getByRole('link')).toHaveAttribute(
        'href',
        `mailto:${email}`,
      )
      await expect(sourceLinks).toHaveText([supportLabel, label])
    })

    const rowId = (await created.getAttribute('data-id'))!
    const id = rowId.slice('contacts-admin-contact-'.length)
    const moved = adminDestination.getByTestId(rowId)
    await test.step('edit the label and move the same contact to another block', async () => {
      await dismissToasts(page)
      await created.getByTestId(`contacts-admin-contact-edit-${id}`).click()
      await typeInto(
        dialog.getByTestId('hilos-contact-modal-label'),
        editedLabel,
      )
      await dialog
        .getByTestId('hilos-contact-modal-block')
        .selectOption(String(destination.id))
      await clickSubmit(expect, save)
      await expect(dialog).toBeHidden()
      await expect(adminSource.getByTestId(rowId)).toHaveCount(0)
      await expect(moved.getByRole('link')).toHaveText(editedLabel)
      await expect(sourceLinks).toHaveText([supportLabel])
      await expect(destinationLinks).toHaveText([projectLabel, editedLabel])
    })

    await test.step('hide the contact and show it again on the guest page', async () => {
      await dismissToasts(page)
      const visibility = moved.getByTestId(
        `contacts-admin-contact-visibility-${id}`,
      )
      await visibility.click()
      await expect(visibility).not.toHaveAttribute('aria-busy', 'true')
      await expect(visibility).not.toBeChecked()
      await expect(destinationLinks).toHaveText([projectLabel])
      await visibility.click()
      await expect(visibility).not.toHaveAttribute('aria-busy', 'true')
      await expect(visibility).toBeChecked()
      await expect(destinationLinks).toHaveText([projectLabel, editedLabel])
    })

    await test.step('reorder both lists from the keyboard and follow the available arrow', async () => {
      const blockUp = adminDestination.getByTestId(
        `contacts-admin-block-move-up-${destination.id}`,
      )
      await expect(blockUp).toBeEnabled()
      await blockUp.focus()
      await page.keyboard.press('Enter')
      await expect(blockUp).not.toHaveAttribute('aria-busy', 'true')
      await expect(blockUp).toBeDisabled()
      await expect(
        adminDestination.getByTestId(
          `contacts-admin-block-move-down-${destination.id}`,
        ),
      ).toBeFocused()
      await expect(guestBlocks.getByRole('heading', { level: 2 })).toHaveText([
        destinationTitle,
        sourceTitle,
      ])

      const contactUp = moved.getByTestId(
        `contacts-admin-contact-move-up-${id}`,
      )
      await expect(contactUp).toBeEnabled()
      await contactUp.focus()
      await page.keyboard.press('Enter')
      await expect(contactUp).not.toHaveAttribute('aria-busy', 'true')
      await expect(contactUp).toBeDisabled()
      await expect(
        moved.getByTestId(`contacts-admin-contact-move-down-${id}`),
      ).toBeFocused()
      await expect(adminDestination.getByRole('link')).toHaveText([
        editedLabel,
        projectLabel,
      ])
      await expect(destinationLinks).toHaveText([editedLabel, projectLabel])
    })

    await test.step('cancel the first deletion and confirm the second', async () => {
      const remove = moved.getByTestId(`contacts-admin-contact-delete-${id}`)
      const confirmation = page.getByRole('dialog', { name: 'Delete contact' })
      await remove.click()
      await expect(
        confirmation.getByTestId('hilos-contacts-contact-delete-label'),
      ).toHaveText(editedLabel)
      await confirmation
        .getByTestId('hilos-contacts-contact-delete-cancel')
        .click()
      await expect(confirmation).toBeHidden()
      await expect(remove).toBeFocused()
      await expect(destinationLinks).toHaveText([editedLabel, projectLabel])

      await remove.click()
      await clickSubmit(
        expect,
        confirmation.getByTestId('hilos-contacts-contact-delete-confirm'),
      )
      await expect(confirmation).toBeHidden()
      await expect(moved).toHaveCount(0)
      await expect(destinationLinks).toHaveText([projectLabel])
      await guestDocument.unchanged()
    })
    await guestDocument.dispose()
  } finally {
    await guest.context().close()
  }
})

test('two admins merge live changes into open block and contact drafts', async ({
  browser,
  page,
  contacts,
}) => {
  const title = 'Editorial contacts for Polls'
  const renamed = 'Editorial desk for Polls'
  const description = 'Old description for the editorial desk.'
  const source = await contacts.block({ title, description, position: 1 })
  const destination = await contacts.block({
    title: 'News contacts for Polls',
    description: null,
    position: 2,
  })
  const contactLabel = 'Editorial inbox'
  const contact = await contacts.contact({
    blockId: source.id,
    type: 'email',
    value: 'editor-polls@example.com',
    label: contactLabel,
    visible: true,
    position: 1,
  })
  const residentLabel = 'News inbox'
  await contacts.contact({
    blockId: destination.id,
    type: 'email',
    value: 'news-polls@example.com',
    label: residentLabel,
    visible: true,
    position: 1,
  })
  const relabeled = 'Editorial and news inbox'
  const second = await browser.newPage()
  try {
    for (const admin of [page, second]) {
      await createTestAdmin(expect, admin)
      await gotoPage(
        expect,
        admin,
        resolveHilosPath(HilosPages.CONTACTS),
        PAGE_READY,
      )
    }

    await test.step('merge a dirty block title with a description cleared by the second admin', async () => {
      const firstDialog = page.getByRole('dialog', { name: 'Edit block' })
      const secondDialog = second.getByRole('dialog', { name: 'Edit block' })
      const titleField = firstDialog.getByTestId('contacts-block-edit-title')
      const descriptionField = firstDialog.getByTestId(
        'contacts-block-edit-description',
      )
      const opener = `contacts-block-edit-open-${source.id}`
      await page.getByTestId(opener).click()
      await expect(descriptionField).toHaveValue(description)
      await typeInto(titleField, renamed)

      await second.getByTestId(opener).click()
      await secondDialog.getByTestId('contacts-block-edit-description').fill('')
      await clickSubmit(
        expect,
        secondDialog.getByTestId('contacts-block-edit-submit'),
      )
      await expect(secondDialog).toBeHidden()
      await expect(descriptionField).toHaveValue('')
      await expect(titleField).toHaveValue(renamed)
      await clickSubmit(
        expect,
        firstDialog.getByTestId('contacts-block-edit-submit'),
      )
      await expect(firstDialog).toBeHidden()
      for (const admin of [page, second]) {
        const block = admin.getByTestId(`contacts-admin-block-${source.id}`)
        await expect(block.getByRole('heading', { level: 3 })).toHaveText(
          renamed,
        )
        await expect(block.getByText(description, { exact: true })).toHaveCount(
          0,
        )
      }
    })

    await test.step('merge a pending contact transfer with the second admin’s new label', async () => {
      await dismissToasts(page)
      await dismissToasts(second)
      const opener = `contacts-admin-contact-edit-${contact.id}`
      const firstDialog = page.getByRole('dialog', { name: 'Edit contact' })
      const secondDialog = second.getByRole('dialog', { name: 'Edit contact' })
      const blockField = firstDialog.getByTestId('hilos-contact-modal-block')
      const labelField = firstDialog.getByTestId('hilos-contact-modal-label')
      await page.getByTestId(opener).click()
      await expect(labelField).toHaveValue(contactLabel)
      await blockField.selectOption(String(destination.id))

      await second.getByTestId(opener).click()
      await typeInto(
        secondDialog.getByTestId('hilos-contact-modal-label'),
        relabeled,
      )
      await clickSubmit(
        expect,
        secondDialog.getByTestId('hilos-contact-modal-submit'),
      )
      await expect(secondDialog).toBeHidden()
      await expect(labelField).toHaveValue(relabeled)
      await expect(blockField).toHaveValue(String(destination.id))
      await clickSubmit(
        expect,
        firstDialog.getByTestId('hilos-contact-modal-submit'),
      )
      await expect(firstDialog).toBeHidden()

      const row = `contacts-admin-contact-${contact.id}`
      for (const admin of [page, second]) {
        const from = admin.getByTestId(`contacts-admin-block-${source.id}`)
        const to = admin.getByTestId(`contacts-admin-block-${destination.id}`)
        await expect(from.getByTestId(row)).toHaveCount(0)
        await expect(to.getByRole('link')).toHaveText([
          residentLabel,
          relabeled,
        ])
        await expect(to.getByTestId(row).getByRole('link')).toHaveText(
          relabeled,
        )
      }
    })
  } finally {
    await second.context().close()
  }
})
