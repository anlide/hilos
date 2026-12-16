import { expect, test as base } from '../test.js'
import {
  PAGE_READY,
  clickSubmit,
  deliveryObject,
  expectPageReady,
  gotoPage,
  grantAdminToSelf,
  holdSocketAction,
  liesAbove,
  trackedActionReplies,
  typeInto,
  watchClientDocument,
  watchDeliveryFrames,
} from '../../../../../framework/frontend/e2e/index.js'
import {
  HILOS_CONTACTS_BLOCK_MOVE_ACTION,
  HILOS_CONTACTS_CONTACT_MOVE_ACTION,
} from '../../../../../framework/frontend/core/src/admin/contacts/hilosContactsMove.js'
import {
  SIGNAL_TYPE_ACTION_SUCCESS,
  SIGNAL_TYPE_PAGE_RESPONSE,
} from '../../../../../framework/frontend/core/src/protocol/constants.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import {
  clearContact,
  clearContactBlock,
  setContactsIntroLine,
} from '../../../../../framework/frontend/scripts/contacts.mjs'
import {
  contactsFixtures,
  type ContactsFixtureScope,
} from '../../../../../framework/frontend/scripts/contactsFixtures.mjs'

// Contacts in the React view layer, end to end on the tasks stand:
// - Public /contacts page: Site map navigation without a reload onto the empty
//   page, live arrival of visible blocks, the same ordered screen on a direct
//   entry, hidden contacts, empty blocks and hidden-only blocks kept off the
//   socket, and live contact, intro-line and removal updates without a reload.
// - Admin /hilos/contacts section: the dashboard Product card opens it without
//   a reload; both live lists and the intro line redraw it — every block, the
//   empty one included, every contact, the hidden one with its badge — and a
//   cleared library returns it to the empty state.
// - Block and intro line dialogs: creation with inline refusal, concurrent
//   edits, deletion with owned contacts, and saving or clearing the public text.
// - Contact actions: creation after a validation refusal, a move during
//   another admin's edit, deletion and public visibility on an open guest page.
// - Ordering: keyboard steps keep focus with the moved row while both open
//   pages follow the committed order.

const test = base.extend<{ contacts: ContactsFixtureScope }>({
  contacts: contactsFixtures,
})

// The scenarios share one live daemon and the Contacts section.
test.describe.configure({ mode: 'default' })
test.use({ colorScheme: 'light' })

const INITIAL_INTRO_LINE = 'Questions or ideas — reach out directly.'
const UPDATED_INTRO_LINE = 'Updated intro line for live visitors.'

const HIDDEN_INLINE_EMAIL = 'hidden-draft-2501@example.com'
const HIDDEN_INLINE_LABEL = 'Hidden Draft Contact 2501'
const DRAFT_EMPTY_BLOCK_TITLE = 'Draft Empty Block 2501'
const DRAFT_EMPTY_BLOCK_DESCRIPTION = 'Unpublished empty block description 2501'
const DRAFT_HIDDEN_BLOCK_TITLE = 'Draft Hidden Block 2501'
const DRAFT_HIDDEN_BLOCK_DESCRIPTION =
  'Unpublished hidden block description 2501'
const HIDDEN_BLOCK_EMAIL = 'secret-block-2501@example.com'
const HIDDEN_BLOCK_LABEL = 'Secret Block Contact 2501'

const HIDDEN_WIRE_MARKERS = [
  HIDDEN_INLINE_EMAIL,
  HIDDEN_INLINE_LABEL,
  DRAFT_EMPTY_BLOCK_TITLE,
  DRAFT_EMPTY_BLOCK_DESCRIPTION,
  DRAFT_HIDDEN_BLOCK_TITLE,
  DRAFT_HIDDEN_BLOCK_DESCRIPTION,
  HIDDEN_BLOCK_EMAIL,
  HIDDEN_BLOCK_LABEL,
] as const

test('guest opens Contacts from the site map and follows the ordered visible contacts live, with drafts kept off the socket', async ({
  page,
  contacts,
}) => {
  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })

  // Armed before the first navigation: every frame the guest receives — the
  // page answers and the list deltas — is checked for the hidden markers.
  const delivery = watchDeliveryFrames(page)
  const receivedFrames = () =>
    delivery.packets.flatMap((packet) => packet.frames)
  const publicContactsResponses = () =>
    receivedFrames().filter(({ wire }) => {
      const envelope = deliveryObject(wire)
      const data = deliveryObject(envelope.data)
      return (
        envelope.type === SIGNAL_TYPE_PAGE_RESPONSE &&
        data.page === HilosPages.PUBLIC_CONTACTS
      )
    })
  const assertDraftsOffTheSocket = () => {
    expect(publicContactsResponses().length).toBeGreaterThan(0)
    for (const frame of receivedFrames()) {
      expect(frame.failure).toBeUndefined()
      const seen = [frame.raw, JSON.stringify(frame.wire)].join('\n')
      for (const marker of HIDDEN_WIRE_MARKERS) {
        expect(seen).not.toContain(marker)
      }
    }
  }

  let document: Awaited<ReturnType<typeof watchClientDocument>> | null = null
  try {
    await gotoPage(expect, page, '/')
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    const loadsAfterColdLoad = fullLoads
    document = await watchClientDocument(page)

    await expect(
      page.getByTestId(`footer-link-${HilosPages.PUBLIC_CONTACTS}`),
    ).toHaveCount(0)
    await page.getByTestId('footer-site-map').click()
    const aboutGroup = page
      .getByTestId('site-map-window')
      .locator('section')
      .filter({
        has: page.getByRole('heading', {
          level: 2,
          name: 'About',
          exact: true,
        }),
      })
    await expect(aboutGroup.getByRole('link')).toHaveText([
      'About',
      'Contacts',
      'Status',
    ])
    await page
      .getByTestId(`site-map-link-${HilosPages.PUBLIC_CONTACTS}`)
      .click()
    await expect(page.getByRole('dialog')).toBeHidden()
    await expectPageReady(expect, page)

    await expect.poll(() => new URL(page.url()).pathname).toBe('/contacts')
    await expect(page).toHaveTitle('Contacts · Hilos Tasks')
    const heading = page.getByRole('heading', { level: 1 })
    await expect(heading).toHaveCount(1)
    await expect(heading).toHaveText('Contacts')

    const emptyState = page.getByTestId('contacts-empty')
    const introLine = page.getByTestId('contacts-intro-line')
    const blocks = page.getByTestId('contacts-block')
    await expect(emptyState).toHaveText('No contacts yet.')
    await expect(introLine).toHaveCount(0)
    await expect(blocks).toHaveCount(0)

    // Declare blocks before contacts so LIFO teardown clears contacts first.
    // Create position 2 before position 1 so display order differs from id order.
    await contacts.introLine(INITIAL_INTRO_LINE)
    const projectBlock = await contacts.block({
      title: 'Project',
      description: null,
      position: 2,
    })
    const supportBlock = await contacts.block({
      title: 'Support',
      description: 'Direct channels for the team.',
      position: 1,
    })
    await contacts.block({
      title: DRAFT_EMPTY_BLOCK_TITLE,
      description: DRAFT_EMPTY_BLOCK_DESCRIPTION,
      position: 3,
    })
    const hiddenOnlyBlock = await contacts.block({
      title: DRAFT_HIDDEN_BLOCK_TITLE,
      description: DRAFT_HIDDEN_BLOCK_DESCRIPTION,
      position: 4,
    })
    const supportWebsite = await contacts.contact({
      blockId: supportBlock.id,
      type: 'website',
      value: 'https://example.com/support-docs',
      label: null,
      visible: true,
      position: 2,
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
      value: HIDDEN_INLINE_EMAIL,
      label: HIDDEN_INLINE_LABEL,
      visible: false,
      position: 3,
    })
    const projectWebsite = await contacts.contact({
      blockId: projectBlock.id,
      type: 'website',
      value: 'https://example.com/project',
      label: null,
      visible: true,
      position: 1,
    })
    await contacts.contact({
      blockId: hiddenOnlyBlock.id,
      type: 'email',
      value: HIDDEN_BLOCK_EMAIL,
      label: HIDDEN_BLOCK_LABEL,
      visible: false,
      position: 1,
    })

    // The open page takes the library through its list deltas: only the two
    // blocks with a visible contact arrive, in display order.
    await expect(introLine).toHaveText(INITIAL_INTRO_LINE)
    await expect(blocks.getByRole('heading', { level: 2 })).toHaveText([
      'Support',
      'Project',
    ])
    await expect(emptyState).toHaveCount(0)
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterColdLoad)
    await document.dispose()
    document = null

    // A direct entry gives the same screen from the first page answer.
    await gotoPage(
      expect,
      page,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    await expect(introLine).toHaveText(INITIAL_INTRO_LINE)
    await expect(emptyState).toHaveCount(0)
    await expect(blocks).toHaveCount(2)

    const support = blocks.nth(0)
    await expect(support.getByRole('heading', { level: 2 })).toHaveText(
      'Support',
    )
    await expect(support.locator('p')).toHaveText(
      'Direct channels for the team.',
    )
    const supportLinks = support.getByTestId('contacts-link')
    await expect(supportLinks).toHaveText([
      'Support desk',
      'https://example.com/support-docs',
    ])
    await expect(supportLinks.nth(0)).toHaveAttribute(
      'href',
      'mailto:support@example.com',
    )
    await expect(supportLinks.nth(1)).toHaveAttribute(
      'href',
      'https://example.com/support-docs',
    )

    const project = blocks.nth(1)
    await expect(project.getByRole('heading', { level: 2 })).toHaveText(
      'Project',
    )
    await expect(project.locator('p')).toHaveCount(0)
    const projectLinks = project.getByTestId('contacts-link')
    await expect(projectLinks).toHaveText(['https://example.com/project'])
    await expect(projectLinks.nth(0)).toHaveAttribute(
      'href',
      'https://example.com/project',
    )
    assertDraftsOffTheSocket()

    const loadsBeforeLiveUpdates = fullLoads
    const responsesBeforeLiveUpdates = publicContactsResponses().length
    document = await watchClientDocument(page)

    const liveContact = await contacts.contact({
      blockId: supportBlock.id,
      type: 'telegram',
      value: '@hilos_team',
      label: 'Team Telegram',
      visible: true,
      position: 4,
    })
    await expect(supportLinks).toHaveText([
      'Support desk',
      'https://example.com/support-docs',
      'Team Telegram',
    ])
    await expect(supportLinks.nth(2)).toHaveAttribute(
      'href',
      'https://t.me/hilos_team',
    )

    await setContactsIntroLine(UPDATED_INTRO_LINE)
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)
    await expect(blocks).toHaveCount(2)

    // The last visible contact of a block leaves, and the block leaves with it.
    await clearContact(projectWebsite.id)
    await expect(blocks.getByRole('heading', { level: 2 })).toHaveText([
      'Support',
    ])

    await clearContact(supportDesk.id)
    await clearContact(supportWebsite.id)
    await clearContact(liveContact.id)
    await expect(blocks).toHaveCount(0)
    await expect(emptyState).toHaveText('No contacts yet.')
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)
    await liesAbove(introLine, emptyState)
    await document.unchanged()
    expect(fullLoads).toBe(loadsBeforeLiveUpdates)

    expect(publicContactsResponses().length).toBeGreaterThan(
      responsesBeforeLiveUpdates,
    )
    assertDraftsOffTheSocket()
  } finally {
    if (document !== null) {
      await document.dispose()
    }
    delivery.stop()
  }
})

test('admin opens Contacts from the dashboard and follows both live lists and the intro line without reload', async ({
  page,
  contacts,
}) => {
  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })

  await grantAdminToSelf(expect, page)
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
    const contactsCard = page.getByTestId(
      `dashboard-card-${HilosPages.CONTACTS}`,
    )
    await expect(contactsCard).toContainText('Contacts')
    await expect(contactsCard).toContainText(
      'The public contacts page: blocks, contacts and their order.',
    )

    await contactsCard.click()
    await expectPageReady(expect, page)
    await expect
      .poll(() => new URL(page.url()).pathname)
      .toBe('/hilos/contacts')
    await expect(page).toHaveTitle('Contacts · Hilos Tasks')
    const heading = page.getByRole('heading', { level: 1 })
    await expect(heading).toHaveCount(1)
    await expect(heading).toHaveText('Contacts')

    const content = page.getByTestId('contacts-admin-content')
    const intro = content.getByTestId('contacts-admin-intro')
    const introLine = intro.getByTestId('contacts-admin-intro-line')
    const emptyState = content.getByTestId('contacts-admin-empty')
    await expect(content.getByRole('heading', { level: 2 })).toHaveText([
      'Intro line',
      'Blocks',
    ])
    await expect(intro.getByTestId('contacts-admin-intro-empty')).toHaveText(
      'No intro line set.',
    )
    await expect(emptyState).toHaveText('No contact blocks yet.')

    // Declare blocks before contacts so LIFO teardown clears contacts first.
    // Create position 2 before position 1 so display order differs from id order.
    await contacts.introLine(INITIAL_INTRO_LINE)
    const pressBlock = await contacts.block({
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

    await expect(introLine).toHaveText(INITIAL_INTRO_LINE)
    await expect(intro.getByTestId('contacts-admin-intro-empty')).toHaveCount(0)
    await expect(emptyState).toHaveCount(0)
    await expect(content.getByRole('heading', { level: 3 })).toHaveText([
      'Support',
      'Press',
    ])

    const supportSection = content.getByTestId(
      `contacts-admin-block-${supportBlock.id}`,
    )
    await expect(supportSection.getByRole('link')).toHaveText([
      'Support desk',
      'Draft inbox',
    ])
    const visibleRow = supportSection.getByTestId(
      `contacts-admin-contact-${visibleContact.id}`,
    )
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
    await expect(hiddenRow.getByRole('link')).toHaveAttribute(
      'href',
      'mailto:draft-admin@example.com',
    )
    await expect(
      hiddenRow.getByTestId('contacts-admin-contact-hidden'),
    ).toHaveText('Hidden')
    await expect(
      supportSection.getByTestId('contacts-admin-block-empty'),
    ).toHaveCount(0)

    const pressSection = content.getByTestId(
      `contacts-admin-block-${pressBlock.id}`,
    )
    await expect(
      pressSection.getByTestId('contacts-admin-block-empty'),
    ).toHaveText('No contacts in this block yet.')

    await setContactsIntroLine(UPDATED_INTRO_LINE)
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)

    await clearContact(visibleContact.id)
    await clearContact(hiddenContact.id)
    await expect(
      supportSection.getByTestId('contacts-admin-block-empty'),
    ).toHaveText('No contacts in this block yet.')
    await clearContactBlock(supportBlock.id)
    await clearContactBlock(pressBlock.id)
    await expect(emptyState).toHaveText('No contact blocks yet.')
    await expect(content.getByRole('heading', { level: 3 })).toHaveCount(0)
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterDashboard)
  } finally {
    await document.dispose()
  }
})

test('admin corrects a refused block title and sees the new block arrive live', async ({
  page,
  contacts,
}) => {
  const title = await contacts.ownBlockTitle('Browser contact block')
  const overLimitTitle = 'Contact block with a long title '.padEnd(256, 'x')
  const description = 'An optional description from the form.'
  await grantAdminToSelf(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )

  const dialog = page.getByRole('dialog', { name: 'Add block' })
  const titleInput = dialog.getByTestId('contacts-admin-block-add-title')
  const descriptionInput = dialog.getByTestId(
    'contacts-admin-block-add-description',
  )
  const save = dialog.getByTestId('contacts-admin-block-add-submit')
  const content = page.getByTestId('contacts-admin-content')
  await page.getByTestId('contacts-admin-block-add-open').click()
  await expect(titleInput).toBeFocused()
  await expect(titleInput).toHaveValue('')
  await expect(descriptionInput).toHaveValue('')

  await test.step('the server refuses a 256-character title and the editor keeps it', async () => {
    await typeInto(titleInput, overLimitTitle)
    await clickSubmit(expect, save)
    await expect(
      dialog.getByTestId('contacts-admin-block-add-error'),
    ).toContainText('Block title must be at most 255 characters.')
    await expect(dialog).toBeVisible()
    await expect(titleInput).toHaveValue(overLimitTitle)
    await expect(
      content.getByRole('heading', { name: overLimitTitle }),
    ).toHaveCount(0)
  })

  await test.step('the corrected draft creates an empty block with its description', async () => {
    await typeInto(titleInput, title)
    await typeInto(descriptionInput, description)
    await clickSubmit(expect, save)
    await expect(dialog).toBeHidden()

    const block = content.locator('section').filter({
      has: page.getByRole('heading', { name: title, exact: true }),
    })
    await expect(block).toContainText(description)
    await expect(block.getByTestId('contacts-admin-block-empty')).toBeVisible()
  })
})

test('two admins save different block fields and the merged block reaches an open guest page', async ({
  browser,
  page,
  contacts,
  timezoneId,
}) => {
  const block = await contacts.block({
    title: 'Reception',
    description: 'Original reception hours.',
  })
  const label = 'Reception desk'
  await contacts.contact({
    blockId: block.id,
    type: 'email',
    value: 'reception@example.com',
    label,
  })
  const renamedTitle = 'Reception and enquiries'
  const updatedDescription = 'Updated reception hours.'
  const adminPath = resolveHilosPath(HilosPages.CONTACTS)
  await grantAdminToSelf(expect, page)
  await gotoPage(expect, page, adminPath, PAGE_READY)

  const otherAdmin = await browser.newContext({
    colorScheme: 'light',
    timezoneId,
  })
  try {
    const guest = await browser.newContext({ colorScheme: 'light', timezoneId })
    try {
      const otherPage = await otherAdmin.newPage()
      const guestPage = await guest.newPage()
      await grantAdminToSelf(expect, otherPage)
      await gotoPage(expect, otherPage, adminPath, PAGE_READY)
      await gotoPage(
        expect,
        guestPage,
        resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
        PAGE_READY,
      )

      const guestBlock = guestPage.getByTestId('contacts-block').filter({
        has: guestPage.getByTestId('contacts-link').filter({ hasText: label }),
      })
      const adminBlock = page.getByTestId(`contacts-admin-block-${block.id}`)
      const opener = `contacts-block-edit-open-${block.id}`
      const dialog = page.getByRole('dialog', { name: 'Edit block' })
      const titleInput = dialog.getByTestId('contacts-block-edit-title')
      const descriptionInput = dialog.getByTestId(
        'contacts-block-edit-description',
      )

      await expect(guestBlock.getByRole('heading')).toHaveText(block.title)
      await page.getByTestId(opener).click()
      await expect(titleInput).toHaveValue(block.title)
      await expect(descriptionInput).toHaveValue(block.description!)
      await typeInto(titleInput, renamedTitle)

      await test.step('the second admin saves the description while the first has a title draft', async () => {
        await otherPage.getByTestId(opener).click()
        const otherDialog = otherPage.getByRole('dialog', {
          name: 'Edit block',
        })
        await typeInto(
          otherDialog.getByTestId('contacts-block-edit-description'),
          updatedDescription,
        )
        await clickSubmit(
          expect,
          otherDialog.getByTestId('contacts-block-edit-submit'),
        )
        await expect(otherDialog).toBeHidden()
        await expect(guestBlock).toContainText(updatedDescription)
        await expect(descriptionInput).toHaveValue(updatedDescription)
        await expect(titleInput).toHaveValue(renamedTitle)
        await expect(adminBlock.getByRole('heading')).toHaveText(block.title)
      })

      await test.step('the first admin saves the title with the description already received live', async () => {
        await clickSubmit(
          expect,
          dialog.getByTestId('contacts-block-edit-submit'),
        )
        await expect(dialog).toBeHidden()
        await expect(adminBlock.getByRole('heading')).toHaveText(renamedTitle)
        await expect(guestBlock.getByRole('heading')).toHaveText(renamedTitle)
        await expect(guestBlock).toContainText(updatedDescription)
      })
    } finally {
      await guest.close()
    }
  } finally {
    await otherAdmin.close()
  }
})

test('cancel keeps a block and confirmation removes it with all its contacts', async ({
  browser,
  page,
  contacts,
  timezoneId,
}) => {
  const block = await contacts.block({ title: 'Former support' })
  const visible = await contacts.contact({
    blockId: block.id,
    type: 'email',
    value: 'former-support@example.com',
    label: 'Former support inbox',
  })
  const hidden = await contacts.contact({
    blockId: block.id,
    type: 'email',
    value: 'former-internal@example.com',
    visible: false,
  })
  await grantAdminToSelf(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )

  const guest = await browser.newContext({ colorScheme: 'light', timezoneId })
  try {
    const guestPage = await guest.newPage()
    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )

    const opener = page.getByTestId(`contacts-block-delete-open-${block.id}`)
    const dialog = page.getByRole('dialog', { name: 'Delete block' })
    const adminBlock = page.getByTestId(`contacts-admin-block-${block.id}`)
    const visibleRow = page.getByTestId(`contacts-admin-contact-${visible.id}`)
    const hiddenRow = page.getByTestId(`contacts-admin-contact-${hidden.id}`)
    const guestBlock = guestPage.getByTestId('contacts-block').filter({
      has: guestPage.getByRole('heading', { name: block.title }),
    })

    await test.step('cancel keeps the block and its contacts on both pages', async () => {
      await expect(guestBlock.getByTestId('contacts-link')).toHaveText(
        visible.label!,
      )
      await opener.click()
      await expect(
        dialog.getByTestId('contacts-block-delete-summary'),
      ).toHaveText(`Block "${block.title}" and its 2 contacts will be deleted.`)
      await dialog.getByTestId('contacts-block-delete-cancel').click()
      await expect(dialog).toBeHidden()
      await expect(visibleRow).toBeVisible()
      await expect(hiddenRow).toBeVisible()
      await expect(guestBlock).toBeVisible()
    })

    await test.step('confirm removes the block and both rows and withdraws the guest block', async () => {
      await opener.click()
      await clickSubmit(
        expect,
        dialog.getByTestId('contacts-block-delete-confirm'),
      )
      await expect(dialog).toBeHidden()
      await expect(adminBlock).toHaveCount(0)
      await expect(visibleRow).toHaveCount(0)
      await expect(hiddenRow).toHaveCount(0)
      await expect(guestBlock).toHaveCount(0)
      await expect(page.getByTestId('contacts-admin-content')).toBeFocused()
    })
  } finally {
    await guest.close()
  }
})

test('admin saves and clears the intro line on an open guest Contacts page', async ({
  browser,
  page,
  contacts,
  timezoneId,
}) => {
  await contacts.introLine('')
  await grantAdminToSelf(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )

  const guest = await browser.newContext({ colorScheme: 'light', timezoneId })
  try {
    const guestPage = await guest.newPage()
    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )

    const line = 'For general enquiries, contact the team.'
    const guestLine = guestPage.getByTestId('contacts-intro-line')
    const adminLine = page.getByTestId('contacts-admin-intro-line')
    const opener = page.getByTestId('contacts-intro-line-edit-open')
    const dialog = page.getByRole('dialog', { name: 'Edit intro line' })
    const input = dialog.getByTestId('contacts-intro-line-edit-input')
    const save = dialog.getByTestId('contacts-intro-line-edit-submit')
    await expect(guestLine).toHaveCount(0)

    await test.step('save shows the same line in the admin and guest pages', async () => {
      await opener.click()
      await expect(input).toHaveValue('')
      await typeInto(input, line)
      await clickSubmit(expect, save)
      await expect(dialog).toBeHidden()
      await expect(adminLine).toHaveText(line)
      await expect(guestLine).toHaveText(line)
    })

    await test.step('clear removes the public paragraph', async () => {
      await opener.click()
      await expect(input).toHaveValue(line)
      await input.fill('')
      await clickSubmit(expect, save)
      await expect(dialog).toBeHidden()
      await expect(page.getByTestId('contacts-admin-intro-empty')).toBeVisible()
      await expect(guestLine).toHaveCount(0)
    })
  } finally {
    await guest.close()
  }
})

test('admin corrects an invalid email and receives the new contact live', async ({
  browser,
  page,
  contacts,
  timezoneId,
}) => {
  // Reserve cleanup before the UI creates a contact inside this owned block.
  const block = await contacts.block({ title: 'Contact creation' })
  const invalid = 'not-an-email'
  const email = 'creation@example.com'
  await grantAdminToSelf(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )

  const guest = await browser.newContext({ colorScheme: 'light', timezoneId })
  try {
    const guestPage = await guest.newPage()
    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    const guestBlock = guestPage.getByTestId('contacts-block').filter({
      has: guestPage.getByRole('heading', { name: block.title, exact: true }),
    })
    const adminBlock = page.getByTestId(`contacts-admin-block-${block.id}`)
    const dialog = page.getByRole('dialog', { name: 'Add contact' })
    const value = dialog.getByTestId('hilos-contact-modal-value')
    const submit = dialog.getByTestId('hilos-contact-modal-submit')
    await adminBlock
      .getByTestId(`contacts-admin-add-contact-${block.id}`)
      .click()
    await expect(dialog.getByTestId('hilos-contact-modal-type')).toHaveValue(
      'email',
    )
    await expect(dialog.getByTestId('hilos-contact-modal-block')).toHaveValue(
      String(block.id),
    )

    await test.step('the server refuses the email and preserves the draft', async () => {
      await typeInto(value, invalid)
      await clickSubmit(expect, submit)
      await expect(
        dialog.getByTestId('hilos-contact-modal-error'),
      ).toContainText('Enter a valid email address.')
      await expect(value).toHaveValue(invalid)
      await expect(guestBlock).toHaveCount(0)
      await expect(
        adminBlock.getByTestId('contacts-admin-block-empty'),
      ).toBeVisible()
    })

    await test.step('the corrected email becomes a contact in the selected block', async () => {
      await typeInto(value, email)
      await clickSubmit(expect, submit)
      await expect(dialog).toBeHidden()
      const link = adminBlock.getByRole('link', { name: email })
      await expect(link).toHaveAttribute('href', `mailto:${email}`)
      await expect(guestBlock.getByTestId('contacts-link')).toHaveAttribute(
        'href',
        `mailto:${email}`,
      )
    })
  } finally {
    await guest.close()
  }
})

test('two admins merge a contact move and a label edit on an open guest page', async ({
  browser,
  page,
  contacts,
  timezoneId,
}) => {
  const origin = await contacts.block({ title: 'Move origin' })
  const destination = await contacts.block({ title: 'Move destination' })
  const contact = await contacts.contact({
    blockId: origin.id,
    type: 'email',
    value: 'moving@example.com',
    label: 'Before the move',
  })
  const label = 'Label edited elsewhere'
  const adminPath = resolveHilosPath(HilosPages.CONTACTS)
  await grantAdminToSelf(expect, page)
  await gotoPage(expect, page, adminPath, PAGE_READY)

  const otherAdmin = await browser.newContext({
    colorScheme: 'light',
    timezoneId,
  })
  try {
    const guest = await browser.newContext({ colorScheme: 'light', timezoneId })
    try {
      const otherPage = await otherAdmin.newPage()
      const guestPage = await guest.newPage()
      await grantAdminToSelf(expect, otherPage)
      await gotoPage(expect, otherPage, adminPath, PAGE_READY)
      await gotoPage(
        expect,
        guestPage,
        resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
        PAGE_READY,
      )

      const guestBlocks = guestPage.getByTestId('contacts-block')
      const guestOrigin = guestBlocks.filter({
        has: guestPage.getByRole('heading', {
          name: origin.title,
          exact: true,
        }),
      })
      const guestDestination = guestBlocks.filter({
        has: guestPage.getByRole('heading', {
          name: destination.title,
          exact: true,
        }),
      })
      const adminOrigin = page.getByTestId(`contacts-admin-block-${origin.id}`)
      const adminDestination = page.getByTestId(
        `contacts-admin-block-${destination.id}`,
      )
      const rowId = `contacts-admin-contact-${contact.id}`
      const opener = `contacts-admin-contact-edit-${contact.id}`
      const dialog = page.getByRole('dialog', { name: 'Edit contact' })
      const blockSelect = dialog.getByTestId('hilos-contact-modal-block')
      const labelInput = dialog.getByTestId('hilos-contact-modal-label')
      await expect(guestOrigin.getByTestId('contacts-link')).toHaveText(
        contact.label!,
      )
      await page.getByTestId(opener).click()
      await expect(blockSelect).toHaveValue(String(origin.id))
      await blockSelect.selectOption(String(destination.id))

      await test.step('the other admin saves a label while the move is in draft', async () => {
        await otherPage.getByTestId(opener).click()
        const otherDialog = otherPage.getByRole('dialog', {
          name: 'Edit contact',
        })
        await typeInto(
          otherDialog.getByTestId('hilos-contact-modal-label'),
          label,
        )
        await clickSubmit(
          expect,
          otherDialog.getByTestId('hilos-contact-modal-submit'),
        )
        await expect(otherDialog).toBeHidden()
        await expect(
          adminOrigin.getByTestId(rowId).getByRole('link'),
        ).toHaveText(label)
        await expect(guestOrigin.getByTestId('contacts-link')).toHaveText(label)
        await expect(labelInput).toHaveValue(label)
        await expect(blockSelect).toHaveValue(String(destination.id))
      })

      await test.step('saving moves the contact with the incoming label', async () => {
        await clickSubmit(
          expect,
          dialog.getByTestId('hilos-contact-modal-submit'),
        )
        await expect(dialog).toBeHidden()
        await expect(adminOrigin.getByTestId(rowId)).toHaveCount(0)
        await expect(
          adminDestination.getByTestId(rowId).getByRole('link'),
        ).toHaveText(label)
        await expect(guestOrigin).toHaveCount(0)
        await expect(guestDestination.getByTestId('contacts-link')).toHaveText(
          label,
        )
      })
    } finally {
      await guest.close()
    }
  } finally {
    await otherAdmin.close()
  }
})

test('cancel keeps a contact and confirm removes it from the admin and guest pages', async ({
  browser,
  page,
  contacts,
  timezoneId,
}) => {
  const block = await contacts.block({ title: 'Contact deletion' })
  const contact = await contacts.contact({
    blockId: block.id,
    type: 'email',
    value: 'former-desk@example.com',
    label: 'Former desk',
  })
  await grantAdminToSelf(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )

  const guest = await browser.newContext({ colorScheme: 'light', timezoneId })
  try {
    const guestPage = await guest.newPage()
    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    const dialog = page.getByRole('dialog', { name: 'Delete contact' })
    const opener = page.getByTestId(
      `contacts-admin-contact-delete-${contact.id}`,
    )
    const row = page.getByTestId(`contacts-admin-contact-${contact.id}`)
    const guestLink = guestPage.getByTestId('contacts-link').filter({
      hasText: contact.label!,
    })

    await test.step('cancel keeps the selected contact', async () => {
      await expect(guestLink).toBeVisible()
      await opener.click()
      await expect(dialog).toBeFocused()
      await expect(
        dialog.getByTestId('hilos-contacts-contact-delete-label'),
      ).toHaveText(contact.label!)
      await dialog.getByTestId('hilos-contacts-contact-delete-cancel').click()
      await expect(dialog).toBeHidden()
      await expect(opener).toBeFocused()
      await expect(row).toBeVisible()
      await expect(guestLink).toBeVisible()
    })

    await test.step('confirm removes the contact and leaves the owning admin block', async () => {
      await opener.click()
      await clickSubmit(
        expect,
        dialog.getByTestId('hilos-contacts-contact-delete-confirm'),
      )
      await expect(dialog).toBeHidden()
      await expect(row).toHaveCount(0)
      await expect(
        page
          .getByTestId(`contacts-admin-block-${block.id}`)
          .getByTestId('contacts-admin-block-empty'),
      ).toBeVisible()
      await expect(guestLink).toHaveCount(0)
      await expect(page.getByTestId('contacts-admin-content')).toBeFocused()
    })
  } finally {
    await guest.close()
  }
})

test('hide and show update the already open guest Contacts page', async ({
  browser,
  page,
  contacts,
  timezoneId,
}) => {
  const block = await contacts.block({ title: 'Publishable desk' })
  const contact = await contacts.contact({
    blockId: block.id,
    type: 'email',
    value: 'public-desk@example.com',
    label: 'Public desk',
    visible: true,
  })
  await grantAdminToSelf(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )

  const guest = await browser.newContext({ colorScheme: 'light', timezoneId })
  try {
    const guestPage = await guest.newPage()
    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )

    const row = page.getByTestId(`contacts-admin-contact-${contact.id}`)
    const visibility = row.getByTestId(
      `contacts-admin-contact-visibility-${contact.id}`,
    )
    const badge = row.getByTestId('contacts-admin-contact-hidden')
    const guestBlock = guestPage.getByTestId('contacts-block').filter({
      has: guestPage.getByRole('heading', { name: block.title, exact: true }),
    })
    const guestLink = guestBlock.getByTestId('contacts-link')
    await expect(guestLink).toHaveText(contact.label!)
    await expect(visibility).toBeChecked()

    const guestDocument = await watchClientDocument(guestPage)
    try {
      await test.step('hide the last visible contact and withdraw its guest block', async () => {
        await visibility.click()
        await expect(visibility).toBeEnabled()
        await expect(visibility).not.toBeChecked()
        await expect(badge).toHaveText('Hidden')
        await expect(guestBlock).toHaveCount(0)
        await guestDocument.unchanged()
      })

      await test.step('show restores the link and its block', async () => {
        await visibility.click()
        await expect(visibility).toBeEnabled()
        await expect(visibility).toBeChecked()
        await expect(badge).toHaveCount(0)
        await expect(guestLink).toHaveText(contact.label!)
        await expect(guestLink).toHaveAttribute(
          'href',
          `mailto:${contact.value}`,
        )
        await guestDocument.unchanged()
      })
    } finally {
      await guestDocument.dispose()
    }
  } finally {
    await guest.close()
  }
})

test('keyboard steps reorder blocks and contacts on both open pages and keep focus with the moved row', async ({
  browser,
  page,
  contacts,
  timezoneId,
}) => {
  const support = await contacts.block({ title: 'Support order', position: 1 })
  const sales = await contacts.block({ title: 'Sales order', position: 2 })
  const desk = await contacts.contact({
    blockId: support.id,
    type: 'email',
    value: 'order-desk@example.com',
    label: 'Desk',
    position: 1,
  })
  await contacts.contact({
    blockId: support.id,
    type: 'email',
    value: 'order-team@example.com',
    label: 'Team',
    position: 2,
  })
  await contacts.contact({
    blockId: support.id,
    type: 'email',
    value: 'order-office@example.com',
    label: 'Office',
    position: 3,
  })
  await contacts.contact({
    blockId: sales.id,
    type: 'email',
    value: 'order-sales@example.com',
    label: 'Sales desk',
  })

  const gate = await holdSocketAction(page)
  const delivery = watchDeliveryFrames(page)
  const expectMoved = async (action: string, since: number, log = delivery) => {
    await expect
      .poll(() =>
        trackedActionReplies(log, action, since).map(({ frame }) => frame.type),
      )
      .toEqual([SIGNAL_TYPE_ACTION_SUCCESS])
  }
  const adminPath = resolveHilosPath(HilosPages.CONTACTS)
  await grantAdminToSelf(expect, page)
  await gotoPage(expect, page, adminPath, PAGE_READY)

  const guest = await browser.newContext({ colorScheme: 'light', timezoneId })
  const otherAdmin = await browser.newContext({
    colorScheme: 'light',
    timezoneId,
  })
  try {
    const otherPage = await otherAdmin.newPage()
    const otherDelivery = watchDeliveryFrames(otherPage)
    await grantAdminToSelf(expect, otherPage)
    await gotoPage(expect, otherPage, adminPath, PAGE_READY)
    const guestPage = await guest.newPage()
    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    const adminTitles = page.getByRole('heading', {
      level: 3,
      name: /^(Support|Sales) order$/,
    })
    const guestTitles = guestPage.getByRole('heading', {
      level: 2,
      name: /^(Support|Sales) order$/,
    })
    const adminLinks = page
      .getByTestId(`contacts-admin-block-${support.id}`)
      .getByRole('link')
    const guestLinks = guestPage
      .getByTestId('contacts-block')
      .filter({
        has: guestPage.getByRole('heading', {
          name: support.title,
          exact: true,
        }),
      })
      .getByTestId('contacts-link')

    await expect(adminTitles).toHaveText([support.title, sales.title])
    await expect(guestTitles).toHaveText([support.title, sales.title])
    await expect(adminLinks).toHaveText(['Desk', 'Team', 'Office'])
    await expect(guestLinks).toHaveText(['Desk', 'Team', 'Office'])

    const moveSales = {
      up: `contacts-admin-block-move-up-${sales.id}`,
      down: `contacts-admin-block-move-down-${sales.id}`,
    }
    const guestDocument = await watchClientDocument(guestPage)
    try {
      await test.step('move Sales to the first block and focus its down arrow', async () => {
        const up = page.getByTestId(moveSales.up)
        const down = page.getByTestId(moveSales.down)
        await page.bringToFront()
        await expect(down).toBeDisabled()
        await up.focus()
        const since = delivery.sent.length
        await page.keyboard.press('Enter')
        await expectMoved(HILOS_CONTACTS_BLOCK_MOVE_ACTION, since)
        await expect(down).toBeEnabled()
        await expect(up).toBeDisabled()
        await expect(down).toBeFocused()
        await expect(adminTitles).toHaveText([sales.title, support.title])
        await expect(guestTitles).toHaveText([sales.title, support.title])
      })

      await test.step('leave the arrow with a pointer while its move is still pending', async () => {
        const down = page.getByTestId(moveSales.down)
        const body = page.locator('body')
        await expect(down).toBeFocused()
        const since = delivery.sent.length
        gate.hold(HILOS_CONTACTS_BLOCK_MOVE_ACTION)
        try {
          await page.keyboard.press('Enter')
          await expect.poll(() => gate.captured.length).toBe(1)
          await expect(down).toHaveAttribute('aria-busy', 'true')
          await page.getByTestId('footer-build').click()
          await expect(body).toBeFocused()
          await expect(adminTitles).toHaveText([sales.title, support.title])
        } finally {
          gate.release()
        }

        await expectMoved(HILOS_CONTACTS_BLOCK_MOVE_ACTION, since)
        await expect(down).toBeDisabled()
        await expect(page.getByTestId(moveSales.up)).toBeEnabled()
        await expect(body).toBeFocused()
        await expect(adminTitles).toHaveText([support.title, sales.title])
        await expect(guestTitles).toHaveText([support.title, sales.title])
      })

      await test.step('tab to the arrow and follow the other admin’s move to the edge', async () => {
        const up = page.getByTestId(moveSales.up)
        const down = page.getByTestId(moveSales.down)
        await page.bringToFront()
        await page.getByTestId(`contacts-admin-add-contact-${sales.id}`).focus()
        await page.keyboard.press('Tab')
        await expect(up).toBeFocused()
        const since = delivery.sent.length
        const otherSince = otherDelivery.sent.length

        await otherPage.getByTestId(moveSales.up).click()
        await expectMoved(
          HILOS_CONTACTS_BLOCK_MOVE_ACTION,
          otherSince,
          otherDelivery,
        )
        await expect(up).toBeDisabled()
        await expect(down).toBeEnabled()
        await expect(down).toBeFocused()
        await expect(adminTitles).toHaveText([sales.title, support.title])
        await expect(guestTitles).toHaveText([sales.title, support.title])
        expect(
          delivery.sent
            .slice(since)
            .filter(
              ({ wire }) =>
                deliveryObject(wire).action ===
                HILOS_CONTACTS_BLOCK_MOVE_ACTION,
            ),
        ).toEqual([])
      })

      await test.step('move Desk down twice and keep focus with it at both positions', async () => {
        const down = page.getByTestId(
          `contacts-admin-contact-move-down-${desk.id}`,
        )
        const up = page.getByTestId(`contacts-admin-contact-move-up-${desk.id}`)
        await expect(up).toBeDisabled()
        await down.focus()
        const beforeFirstStep = delivery.sent.length
        await page.keyboard.press('Enter')
        await expectMoved(HILOS_CONTACTS_CONTACT_MOVE_ACTION, beforeFirstStep)
        await expect(down).toBeEnabled()
        await expect(adminLinks).toHaveText(['Team', 'Desk', 'Office'])
        await expect(guestLinks).toHaveText(['Team', 'Desk', 'Office'])
        await expect(down).toBeFocused()

        const beforeSecondStep = delivery.sent.length
        await page.keyboard.press('Enter')
        await expectMoved(HILOS_CONTACTS_CONTACT_MOVE_ACTION, beforeSecondStep)
        await expect(up).toBeEnabled()
        await expect(down).toBeDisabled()
        await expect(up).toBeFocused()
        await expect(adminLinks).toHaveText(['Team', 'Office', 'Desk'])
        await expect(guestLinks).toHaveText(['Team', 'Office', 'Desk'])
        await expect(guestTitles).toHaveText([sales.title, support.title])
      })
      await guestDocument.unchanged()
    } finally {
      await guestDocument.dispose()
    }
  } finally {
    await Promise.all([guest.close(), otherAdmin.close()])
  }
})
