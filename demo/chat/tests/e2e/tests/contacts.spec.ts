import { expect, test as base } from '../test.js'
import {
  PAGE_READY,
  clickSubmit,
  countSentFrames,
  createTestAdmin,
  deliveryObject,
  dismissToasts,
  expectPageReady,
  gotoPage,
  liesAbove,
  typeInto,
  watchClientDocument,
  watchDeliveryFrames,
} from '../../../../../framework/frontend/e2e/index.js'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
} from '../../../../../framework/frontend/core/src/admin/contacts/hilosContactsAdmin.js'
import { HILOS_CONTACTS_BLOCK_ADD_ACTION } from '../../../../../framework/frontend/core/src/admin/contacts/hilosContactsBlockAdd.js'
import { SIGNAL_TYPE_PAGE_RESPONSE } from '../../../../../framework/frontend/core/src/protocol/constants.js'
import { HILOS_PUBLIC_CONTACTS_LIST } from '../../../../../framework/frontend/core/src/public/publicContacts.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import { HILOS_VIEW_MODE_STRIP_TEXT_ID } from '../../../../../framework/frontend/core/src/state/viewMode.js'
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

// Contacts feature end-to-end journeys:
// - Public /contacts page: Site map navigation without a direct footer link,
//   empty state, server-filtered draft privacy over WebSocket frames, ordered
//   visible contacts, and live updates without reloading the document.
// - Admin /hilos/contacts section: dashboard Product card navigation without a
//   reload, empty state with the Add block opener, live ordered blocks
//   (including empty blocks) with Add contact actions, block delete controls,
//   visible/hidden contacts, intro-line updates, live return to empty, and
//   contact deletion with confirmation modal and live guest fan-out.
// - Admin intro-line edit: saving and clearing the text reaches an open guest
//   /contacts page without reloading either document.
// - Admin visibility switch: an open guest page loses and regains a contact and
//   its block through list deltas, with the hidden fields kept off the wire.
// - Admin block creation: adding blocks with and without a description in a
//   modal without reload, server validation refusal inside the open dialog,
//   persistence in display order across reload, and view-mode submission block.
// - Admin block deletion: confirmation modal naming the block and its full
//   contact count (visible + hidden), cancel path, confirm with success toast,
//   and live removal on both /hilos/contacts and an open guest /contacts tab
//   without reloading either document.
// - Add contact modal: server type validation refusal preserving the draft,
//   adding a label-free Telegram contact last in its block, switching to an
//   empty block for a labeled GitHub contact, live guest /contacts delivery
//   without reload, and persistence across reload.
// - Edit contact modal: an open block draft takes another admin's saved label,
//   then the same contact moves to the end of the destination block live.
// - Admin block edit: two admins and an open guest page merge a title draft
//   with a live description clear and show the saved block without reload.
// - Admin ordering: the up and down arrows step a block and a contact, the
//   keyboard focus stays on the row's arrows, and an open guest page follows
//   the order without reload.

const test = base.extend<{ contacts: ContactsFixtureScope }>({
  contacts: contactsFixtures,
})

// All tests share one live daemon and contacts tables; run in file order so
// the empty-page, public-live, and admin-live scenarios do not race over them.
test.describe.configure({ mode: 'default' })

const INITIAL_INTRO_LINE = 'Questions or ideas — reach out directly.'
const UPDATED_INTRO_LINE = 'Updated intro line for live visitors.'

const EXISTING_BLOCK_TITLE = 'Existing Block 2492'
const ADDED_BLOCK_WITH_DESC_TITLE = 'Support Channels 2492'
const ADDED_BLOCK_DESCRIPTION = 'Direct channels for the team.'
const ADDED_BLOCK_NO_DESC_TITLE = 'Press Room 2492'

const HIDDEN_INLINE_EMAIL = 'hidden-draft-2490@example.com'
const HIDDEN_INLINE_LABEL = 'Hidden Draft Contact 2490'
const DRAFT_EMPTY_BLOCK_TITLE = 'Draft Empty Block 2490'
const DRAFT_EMPTY_BLOCK_DESCRIPTION = 'Unpublished empty block description 2490'
const DRAFT_HIDDEN_BLOCK_TITLE = 'Draft Hidden Block 2490'
const DRAFT_HIDDEN_BLOCK_DESCRIPTION =
  'Unpublished hidden block description 2490'
const HIDDEN_BLOCK_EMAIL = 'secret-block-2490@example.com'
const HIDDEN_BLOCK_LABEL = 'Secret Block Contact 2490'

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

    const contactsLink = page.getByTestId(
      `site-map-link-${HilosPages.PUBLIC_CONTACTS}`,
    )
    await expect(contactsLink).toBeVisible()
    await contactsLink.click()
    await expect(page.getByRole('dialog')).toBeHidden()
    await expectPageReady(expect, page)

    await expect.poll(() => new URL(page.url()).pathname).toBe('/contacts')
    await expect(page).toHaveTitle('Contacts · Hilos Chat')

    const heading = page.getByRole('heading', { level: 1 })
    await expect(heading).toHaveCount(1)
    await expect(heading).toHaveText('Contacts')

    await expect(page.getByTestId('contacts-empty')).toHaveText(
      'No contacts yet.',
    )
    await expect(page.getByTestId('contacts-intro-line')).toHaveCount(0)
    await expect(page.getByTestId('contacts-block')).toHaveCount(0)
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterColdLoad)
  } finally {
    await document.dispose()
  }
})

test('public contacts renders ordered visible entries, keeps drafts off the socket, and updates live without reload', async ({
  page,
  contacts,
}) => {
  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })

  const delivery = watchDeliveryFrames(page)
  const publicContactsResponses = () =>
    delivery.packets
      .flatMap((packet) => packet.frames)
      .filter(({ wire }) => {
        const envelope = deliveryObject(wire)
        const data = deliveryObject(envelope.data)
        return (
          envelope.type === SIGNAL_TYPE_PAGE_RESPONSE &&
          data.page === HilosPages.PUBLIC_CONTACTS
        )
      })
  const assertDraftPrivacyOnWire = () => {
    const pageResponses = delivery.packets
      .flatMap((packet) => packet.frames)
      .filter(
        ({ wire }) => deliveryObject(wire).type === SIGNAL_TYPE_PAGE_RESPONSE,
      )
    expect(publicContactsResponses().length).toBeGreaterThan(0)
    for (const frame of pageResponses) {
      expect(frame.failure).toBeUndefined()
      expect(frame.raw).toEqual(expect.any(String))
      const serialized = JSON.stringify(frame.wire)
      for (const marker of HIDDEN_WIRE_MARKERS) {
        expect(frame.raw).not.toContain(marker)
        expect(serialized).not.toContain(marker)
      }
    }
  }

  let document: Awaited<ReturnType<typeof watchClientDocument>> | null = null
  try {
    await contacts.introLine(INITIAL_INTRO_LINE)

    // Declare blocks before contacts so LIFO teardown clears contacts first.
    // Create position 2 before position 1 so display order differs from id order.
    const secondBlock = await contacts.block({
      title: 'Project',
      description: null,
      position: 2,
    })
    const firstBlock = await contacts.block({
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

    const firstBlockSecondContact = await contacts.contact({
      blockId: firstBlock.id,
      type: 'website',
      value: 'https://example.com/support-docs',
      label: null,
      visible: true,
      position: 2,
    })
    const firstBlockFirstContact = await contacts.contact({
      blockId: firstBlock.id,
      type: 'email',
      value: 'support@example.com',
      label: 'Support desk',
      visible: true,
      position: 1,
    })
    await contacts.contact({
      blockId: firstBlock.id,
      type: 'email',
      value: HIDDEN_INLINE_EMAIL,
      label: HIDDEN_INLINE_LABEL,
      visible: false,
      position: 3,
    })
    const secondBlockContact = await contacts.contact({
      blockId: secondBlock.id,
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
    await expect(blocks).toHaveCount(2)

    assertDraftPrivacyOnWire()

    const supportBlock = blocks.nth(0)
    await expect(supportBlock.getByRole('heading', { level: 2 })).toHaveText(
      'Support',
    )
    await expect(supportBlock.locator('p')).toHaveText(
      'Direct channels for the team.',
    )

    const supportLinks = supportBlock.getByTestId('contacts-link')
    await expect(supportLinks).toHaveCount(2)

    await expect(supportLinks.nth(0)).toHaveText('Support desk')
    await expect(supportLinks.nth(0)).toHaveAccessibleName('Support desk')
    await expect(supportLinks.nth(0)).toHaveAttribute(
      'href',
      'mailto:support@example.com',
    )
    await expect(supportLinks.nth(0)).not.toHaveAttribute('target', /.*/)
    await expect(supportLinks.nth(0).locator('i')).toHaveAttribute(
      'aria-hidden',
      'true',
    )

    await expect(supportLinks.nth(1)).toHaveText(
      'https://example.com/support-docs',
    )
    await expect(supportLinks.nth(1)).toHaveAccessibleName(
      'https://example.com/support-docs',
    )
    await expect(supportLinks.nth(1)).toHaveAttribute(
      'href',
      'https://example.com/support-docs',
    )
    await expect(supportLinks.nth(1)).not.toHaveAttribute('target', /.*/)
    await expect(supportLinks.nth(1).locator('i')).toHaveAttribute(
      'aria-hidden',
      'true',
    )

    const projectBlock = blocks.nth(1)
    await expect(projectBlock.getByRole('heading', { level: 2 })).toHaveText(
      'Project',
    )
    await expect(projectBlock.locator('p')).toHaveCount(0)

    const projectLinks = projectBlock.getByTestId('contacts-link')
    await expect(projectLinks).toHaveCount(1)
    await expect(projectLinks.nth(0)).toHaveText('https://example.com/project')
    await expect(projectLinks.nth(0)).toHaveAccessibleName(
      'https://example.com/project',
    )
    await expect(projectLinks.nth(0)).toHaveAttribute(
      'href',
      'https://example.com/project',
    )
    await expect(projectLinks.nth(0)).not.toHaveAttribute('target', /.*/)
    await expect(projectLinks.nth(0).locator('i')).toHaveAttribute(
      'aria-hidden',
      'true',
    )

    const loadsBeforeLiveUpdates = fullLoads
    const responsesBeforeLiveUpdates = publicContactsResponses().length
    document = await watchClientDocument(page)

    const liveContact = await contacts.contact({
      blockId: firstBlock.id,
      type: 'telegram',
      value: '@hilos_team',
      label: 'Team Telegram',
      visible: true,
      position: 3,
    })

    await expect(supportLinks).toHaveCount(3)
    await expect(supportLinks.nth(2)).toHaveText('Team Telegram')
    await expect(supportLinks.nth(2)).toHaveAccessibleName('Team Telegram')
    await expect(supportLinks.nth(2)).toHaveAttribute(
      'href',
      'https://t.me/hilos_team',
    )
    await expect(supportLinks.nth(2)).not.toHaveAttribute('target', /.*/)
    await expect(supportLinks.nth(2).locator('i')).toHaveAttribute(
      'aria-hidden',
      'true',
    )
    await document.unchanged()
    expect(fullLoads).toBe(loadsBeforeLiveUpdates)

    await setContactsIntroLine(UPDATED_INTRO_LINE)
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)
    await expect(blocks).toHaveCount(2)
    await expect(supportLinks).toHaveCount(3)
    await expect(projectLinks).toHaveCount(1)
    await document.unchanged()
    expect(fullLoads).toBe(loadsBeforeLiveUpdates)

    await clearContact(secondBlockContact.id)
    await expect(blocks).toHaveCount(1)
    await expect(blocks.nth(0).getByRole('heading', { level: 2 })).toHaveText(
      'Support',
    )
    await document.unchanged()
    expect(fullLoads).toBe(loadsBeforeLiveUpdates)

    await clearContact(firstBlockFirstContact.id)
    await clearContact(firstBlockSecondContact.id)
    await clearContact(liveContact.id)

    await expect(blocks).toHaveCount(0)
    const emptyState = page.getByTestId('contacts-empty')
    await expect(emptyState).toHaveText('No contacts yet.')
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)
    await liesAbove(introLine, emptyState)
    await document.unchanged()
    expect(fullLoads).toBe(loadsBeforeLiveUpdates)

    expect(publicContactsResponses().length).toBeGreaterThan(
      responsesBeforeLiveUpdates,
    )
    assertDraftPrivacyOnWire()
  } finally {
    if (document !== null) {
      await document.dispose()
    }
    delivery.stop()
  }
})

test('admin opens Contacts from the dashboard, sees empty state, and receives live block, contact, and intro updates without reload', async ({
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
    const productHeading = page.getByRole('heading', {
      level: 2,
      name: 'Product',
      exact: true,
    })
    await expect(productHeading).toBeVisible()
    const productGroup = productHeading.locator('xpath=../..')

    const contactsCard = productGroup.getByTestId(
      `dashboard-card-${HilosPages.CONTACTS}`,
    )
    await expect(
      productGroup.getByTestId(`dashboard-card-${HilosPages.INTEGRATIONS}`),
    ).toBeVisible()
    await expect(contactsCard).toBeVisible()
    await expect(
      productGroup.getByTestId(`dashboard-card-${HilosPages.I18N}`),
    ).toBeVisible()
    await expect(contactsCard).toContainText('Contacts')
    await expect(contactsCard).toContainText(
      'The public contacts page: blocks, contacts and their order.',
    )

    const productLinks = productGroup.getByRole('link')
    await expect
      .poll(async () => {
        const hrefs = await productLinks.evaluateAll((elements) =>
          elements.map((element) => element.getAttribute('href')),
        )
        const integrationsIndex = hrefs.indexOf(
          resolveHilosPath(HilosPages.INTEGRATIONS),
        )
        const contactsIndex = hrefs.indexOf('/hilos/contacts')
        const i18nIndex = hrefs.indexOf(resolveHilosPath(HilosPages.I18N))
        return (
          integrationsIndex !== -1 &&
          contactsIndex === integrationsIndex + 1 &&
          i18nIndex === contactsIndex + 1
        )
      })
      .toBe(true)

    await contactsCard.click()
    await expectPageReady(expect, page)

    await expect
      .poll(() => new URL(page.url()).pathname)
      .toBe('/hilos/contacts')
    await expect(page).toHaveTitle('Contacts · Hilos Chat')

    const heading = page.getByRole('heading', { level: 1 })
    await expect(heading).toHaveCount(1)
    await expect(heading).toHaveText('Contacts')

    const content = page.getByTestId('contacts-admin-content')
    await expect(content).toBeVisible()

    const intro = content.getByTestId('contacts-admin-intro')
    await expect(intro.getByRole('heading', { level: 2 })).toHaveText(
      'Intro line',
    )
    await expect(intro.getByTestId('contacts-admin-intro-empty')).toHaveText(
      'No intro line set.',
    )
    await expect(intro.getByTestId('contacts-admin-intro-line')).toHaveCount(0)

    await expect(content.getByRole('heading', { level: 2 })).toHaveText([
      'Intro line',
      'Blocks',
    ])
    await expect(content.getByTestId('contacts-admin-empty')).toHaveText(
      'No contact blocks yet.',
    )
    const addBlockOpen = content.getByTestId('contacts-admin-block-add-open')
    await expect(content.getByRole('button')).toHaveCount(2)
    await expect(addBlockOpen).toBeVisible()
    await expect(addBlockOpen).toHaveText('Add block')
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterDashboard)

    // Declare blocks before contacts so LIFO teardown clears contacts first.
    // Create position 2 before position 1 so display order differs from id order.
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

    await expect(content.getByRole('heading', { level: 2 })).toHaveText([
      'Intro line',
      'Blocks',
    ])
    await expect(content.getByRole('heading', { level: 3 })).toHaveText([
      'Support',
      'Press',
    ])

    const supportSection = content.getByTestId(
      `contacts-admin-block-${supportBlock.id}`,
    )
    await expect(supportSection.getByRole('heading', { level: 3 })).toHaveText(
      'Support',
    )
    await expect(supportSection.locator('p')).toHaveText(
      'Direct channels for the team.',
    )
    await expect(
      supportSection.getByTestId('contacts-admin-block-empty'),
    ).toHaveCount(0)
    await expect(supportSection.getByRole('link')).toHaveText([
      'Support desk',
      'Draft inbox',
    ])

    const visibleRow = supportSection.getByTestId(
      `contacts-admin-contact-${visibleContact.id}`,
    )
    await expect(visibleRow.getByRole('link')).toHaveText('Support desk')
    await expect(visibleRow.getByRole('link')).toHaveAttribute(
      'href',
      'mailto:support@example.com',
    )
    await expect(visibleRow.getByRole('link')).not.toHaveAttribute(
      'target',
      /.*/,
    )
    await expect(
      visibleRow.getByTestId('contacts-admin-contact-hidden'),
    ).toHaveCount(0)
    const visibleDeleteButton = visibleRow.getByTestId(
      `contacts-admin-contact-delete-${visibleContact.id}`,
    )
    await expect(visibleDeleteButton).toBeVisible()
    await expect(visibleDeleteButton).toHaveAccessibleName(
      'Delete contact Support desk',
    )

    const hiddenRow = supportSection.getByTestId(
      `contacts-admin-contact-${hiddenContact.id}`,
    )
    await expect(hiddenRow.getByRole('link')).toHaveText('Draft inbox')
    await expect(hiddenRow.getByRole('link')).toHaveAttribute(
      'href',
      'mailto:draft-admin@example.com',
    )
    await expect(hiddenRow.getByRole('link')).not.toHaveAttribute(
      'target',
      /.*/,
    )
    await expect(
      hiddenRow.getByTestId('contacts-admin-contact-hidden'),
    ).toHaveText('Hidden')
    const hiddenDeleteButton = hiddenRow.getByTestId(
      `contacts-admin-contact-delete-${hiddenContact.id}`,
    )
    await expect(hiddenDeleteButton).toBeVisible()
    await expect(hiddenDeleteButton).toHaveAccessibleName(
      'Delete contact Draft inbox',
    )

    const emptySection = content.getByTestId(
      `contacts-admin-block-${emptyBlock.id}`,
    )
    await expect(emptySection.getByRole('heading', { level: 3 })).toHaveText(
      'Press',
    )
    await expect(
      emptySection.getByTestId('contacts-admin-block-empty'),
    ).toHaveText('No contacts in this block yet.')

    await expect(content.getByRole('button')).toHaveCount(20)
    await expect(addBlockOpen).toBeVisible()
    await expect(addBlockOpen).toHaveText('Add block')
    await expect(supportSection.getByRole('button')).toHaveCount(13)
    const supportAddButton = supportSection.getByTestId(
      `contacts-admin-add-contact-${supportBlock.id}`,
    )
    await expect(supportAddButton).toBeVisible()
    await expect(supportAddButton).toHaveText('Add contact')
    const supportEditButton = supportSection.getByTestId(
      `contacts-block-edit-open-${supportBlock.id}`,
    )
    await expect(supportEditButton).toBeVisible()
    await expect(supportEditButton).toHaveAccessibleName('Edit block Support')
    const supportDeleteButton = supportSection.getByTestId(
      `contacts-block-delete-open-${supportBlock.id}`,
    )
    await expect(supportDeleteButton).toBeVisible()
    await expect(supportDeleteButton).toHaveAccessibleName(
      'Delete block Support',
    )
    await expect(emptySection.getByRole('button')).toHaveCount(5)
    const emptyAddButton = emptySection.getByTestId(
      `contacts-admin-add-contact-${emptyBlock.id}`,
    )
    await expect(emptyAddButton).toBeVisible()
    await expect(emptyAddButton).toHaveText('Add contact')
    const emptyEditButton = emptySection.getByTestId(
      `contacts-block-edit-open-${emptyBlock.id}`,
    )
    await expect(emptyEditButton).toBeVisible()
    await expect(emptyEditButton).toHaveAccessibleName('Edit block Press')
    const emptyDeleteButton = emptySection.getByTestId(
      `contacts-block-delete-open-${emptyBlock.id}`,
    )
    await expect(emptyDeleteButton).toBeVisible()
    await expect(emptyDeleteButton).toHaveAccessibleName('Delete block Press')
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterDashboard)

    await setContactsIntroLine(UPDATED_INTRO_LINE)
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterDashboard)

    await clearContact(visibleContact.id)
    await clearContact(hiddenContact.id)
    await expect(
      supportSection.getByTestId('contacts-admin-block-empty'),
    ).toHaveText('No contacts in this block yet.')

    await clearContactBlock(supportBlock.id)
    await clearContactBlock(emptyBlock.id)

    await expect(content.getByTestId('contacts-admin-empty')).toHaveText(
      'No contact blocks yet.',
    )
    await expect(content.getByRole('heading', { level: 2 })).toHaveText([
      'Intro line',
      'Blocks',
    ])
    await expect(content.getByRole('heading', { level: 3 })).toHaveCount(0)
    await expect(introLine).toHaveText(UPDATED_INTRO_LINE)
    await expect(supportSection).toHaveCount(0)
    await expect(emptySection).toHaveCount(0)
    await expect(content.getByRole('button')).toHaveCount(2)
    await expect(addBlockOpen).toBeVisible()
    await expect(page.getByTestId('conn-state')).toHaveText('connected')
    await document.unchanged()
    expect(fullLoads).toBe(loadsAfterDashboard)
  } finally {
    await document.dispose()
  }
})

test('admin intro-line changes reach an open guest contacts page without reload', async ({
  browser,
  page,
  contacts,
}) => {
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
    const guestPage = await guestContext.newPage()
    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )

    const adminIntro = page.getByTestId('contacts-admin-intro-line')
    const emptyIntro = page.getByTestId('contacts-admin-intro-empty')
    const guestIntro = guestPage.getByTestId('contacts-intro-line')
    await expect(emptyIntro).toBeVisible()
    await expect(guestIntro).toHaveCount(0)

    const adminDocument = await watchClientDocument(page)
    try {
      const guestDocument = await watchClientDocument(guestPage)
      const edit = page.getByTestId('contacts-intro-line-edit-open')
      const dialog = page.getByRole('dialog', { name: 'Edit intro line' })
      const input = dialog.getByTestId('contacts-intro-line-edit-input')
      const save = dialog.getByTestId('contacts-intro-line-edit-submit')
      const introLine = 'Contact the team for support.'

      await test.step('save the intro line', async () => {
        await edit.click()
        await expect(dialog).toBeVisible()
        await expect(input).toHaveValue('')
        await typeInto(input, introLine)
        await clickSubmit(expect, save)
        await expect(dialog).toBeHidden()
        await expect(adminIntro).toHaveText(introLine)
        await expect(guestIntro).toHaveText(introLine)
        await expect(guestIntro).toBeVisible()
        await adminDocument.unchanged()
        await guestDocument.unchanged()
      })

      await test.step('clear the saved intro line', async () => {
        await edit.click()
        await expect(dialog).toBeVisible()
        await expect(input).toHaveValue(introLine)
        await input.fill('')
        await clickSubmit(expect, save)
        await expect(dialog).toBeHidden()
        await expect(emptyIntro).toBeVisible()
        await expect(guestIntro).toHaveCount(0)
        await adminDocument.unchanged()
        await guestDocument.unchanged()
      })
    } finally {
      await adminDocument.dispose()
    }
  } finally {
    await guestContext.close()
  }
})

test('admin toggles public contact visibility in an open guest page without reload', async ({
  browser,
  page,
  contacts,
}) => {
  const controlLabel = 'General inquiries website'
  const targetLabel = 'Visibility desk email 2499'
  const targetDescription = 'Visibility desk description 2499'
  // Create the second block first so restoring the first tests position order.
  const controlBlock = await contacts.block({
    title: 'General inquiries',
    description: null,
    position: 2,
  })
  const targetBlock = await contacts.block({
    title: 'Visibility Desk 2499',
    description: targetDescription,
    position: 1,
  })
  await contacts.contact({
    blockId: controlBlock.id,
    type: 'website',
    value: 'https://example.com/inquiries',
    label: controlLabel,
    visible: true,
    position: 1,
  })
  const target = await contacts.contact({
    blockId: targetBlock.id,
    type: 'email',
    value: 'visibility-desk-2499@example.com',
    label: targetLabel,
    visible: true,
    position: 1,
  })
  const targetHref = `mailto:${target.value}`
  const blockOrder = [targetBlock.title, controlBlock.title]
  const linkOrder = [targetLabel, controlLabel]
  const publicItem = expect.objectContaining({
    itemKey: target.id,
    slots: expect.objectContaining({
      [CONTACTS_SLOT]: expect.objectContaining({
        id: target.id,
        blockId: targetBlock.id,
        label: targetLabel,
        value: target.value,
        href: targetHref,
      }),
      [CONTACT_BLOCKS_SLOT]: expect.objectContaining({
        id: targetBlock.id,
        title: targetBlock.title,
        description: targetDescription,
      }),
    }),
  })

  await createTestAdmin(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )
  const guestContext = await browser.newContext()
  try {
    const guestPage = await guestContext.newPage()
    const delivery = watchDeliveryFrames(guestPage)
    try {
      await gotoPage(
        expect,
        guestPage,
        resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
        PAGE_READY,
      )

      const publicListsSince = (start: number) =>
        delivery.packets.slice(start).flatMap(({ frames }) =>
          frames.flatMap(({ wire, failure }) => {
            const envelope = deliveryObject(wire)
            const data = deliveryObject(envelope.data)
            if (
              failure !== undefined ||
              envelope.type !== SIGNAL_TYPE_PAGE_RESPONSE ||
              data.page !== HilosPages.PUBLIC_CONTACTS
            ) {
              return []
            }
            const payload = deliveryObject(data.payload)
            const list = deliveryObject(payload.lists)[
              HILOS_PUBLIC_CONTACTS_LIST
            ]
            return list === undefined ? [] : [list]
          }),
        )
      const adminBlockTitles = page
        .getByTestId('contacts-admin-content')
        .getByRole('heading', { level: 3 })
      const adminRow = page
        .getByTestId(`contacts-admin-block-${targetBlock.id}`)
        .getByTestId(`contacts-admin-contact-${target.id}`)
      const visibility = adminRow.getByTestId(
        `contacts-admin-contact-visibility-${target.id}`,
      )
      const hidden = adminRow.getByTestId('contacts-admin-contact-hidden')
      const guestBlocks = guestPage.getByTestId('contacts-block')
      const guestBlockTitles = guestBlocks.getByRole('heading', { level: 2 })
      const guestLinks = guestBlocks.getByTestId('contacts-link')
      const guestTargetBlock = guestBlocks.filter({
        has: guestPage.getByRole('heading', {
          level: 2,
          name: targetBlock.title,
          exact: true,
        }),
      })
      const guestTargetLink = guestTargetBlock.getByTestId('contacts-link')

      await expect(adminBlockTitles).toHaveText(blockOrder)
      await expect(adminRow.getByRole('link')).toHaveText(targetLabel)
      await expect(visibility).toBeEnabled()
      await expect(visibility).toBeChecked()
      await expect(hidden).toHaveCount(0)
      await expect(guestBlockTitles).toHaveText(blockOrder)
      await expect(guestLinks).toHaveText(linkOrder)
      await expect(guestTargetLink).toHaveAttribute('href', targetHref)
      await expect(guestTargetBlock).toContainText(targetDescription)
      await expect
        .poll(() => publicListsSince(0))
        .toContainEqual(
          expect.objectContaining({
            items: expect.arrayContaining([publicItem]),
          }),
        )

      const adminDocument = await watchClientDocument(page)
      try {
        const guestDocument = await watchClientDocument(guestPage)
        try {
          await test.step('hide the contact and remove its block from the guest', async () => {
            const beforeHide = delivery.packets.length
            await visibility.click()
            await expect(visibility).toBeEnabled()
            await expect(visibility).not.toBeChecked()
            await expect(hidden).toHaveText('Hidden')
            await expect(adminRow.getByRole('link')).toHaveAttribute(
              'href',
              targetHref,
            )
            await expect(adminBlockTitles).toHaveText(blockOrder)
            await expect(guestBlockTitles).toHaveText([controlBlock.title])
            await expect(guestLinks).toHaveText([controlLabel])
            await expect(guestTargetBlock).toHaveCount(0)

            await expect
              .poll(() => publicListsSince(beforeHide))
              .toContainEqual({ deleted: [target.id] })
            await adminDocument.unchanged()
            await guestDocument.unchanged()
            const hiddenMarkers = [
              targetHref,
              target.value,
              targetLabel,
              targetBlock.title,
              targetDescription,
            ]
            for (const packet of delivery.packets.slice(beforeHide)) {
              const decoded = JSON.stringify(
                packet.frames.map(({ wire }) => wire),
              )
              for (const marker of hiddenMarkers) {
                expect(packet.raw ?? '').not.toContain(marker)
                expect(decoded).not.toContain(marker)
              }
            }
          })

          await test.step('restore the same contact and its block in order', async () => {
            const beforeShow = delivery.packets.length
            await visibility.click()
            await expect(visibility).toBeEnabled()
            await expect(visibility).toBeChecked()
            await expect(hidden).toHaveCount(0)
            await expect(adminRow.getByRole('link')).toHaveText(targetLabel)
            await expect(adminBlockTitles).toHaveText(blockOrder)
            await expect(guestBlockTitles).toHaveText(blockOrder)
            await expect(guestLinks).toHaveText(linkOrder)
            await expect(guestTargetLink).toHaveAttribute('href', targetHref)
            await expect(guestTargetBlock).toContainText(targetDescription)

            await expect
              .poll(() => publicListsSince(beforeShow))
              .toContainEqual({ items: [publicItem] })
            await adminDocument.unchanged()
            await guestDocument.unchanged()
          })
        } finally {
          await guestDocument.dispose()
        }
      } finally {
        await adminDocument.dispose()
      }
    } finally {
      delivery.stop()
    }
  } finally {
    await guestContext.close()
  }
})

test('admin deletes contacts through the confirmation modal and guest public page updates live without reload', async ({
  browser,
  page,
  contacts,
}) => {
  let adminLoads = 0
  page.on('load', () => {
    adminLoads += 1
  })

  // Declare the block before its contacts so LIFO teardown clears contacts first.
  const block = await contacts.block({
    title: 'Support',
    description: 'Direct channels for the team.',
    position: 1,
  })
  const firstContact = await contacts.contact({
    blockId: block.id,
    type: 'email',
    value: 'support@example.com',
    label: 'Support desk',
    visible: true,
    position: 1,
  })
  const secondContact = await contacts.contact({
    blockId: block.id,
    type: 'website',
    value: 'https://example.com/support-docs',
    label: null,
    visible: true,
    position: 2,
  })

  const guestContext = await browser.newContext()
  let adminDocument: Awaited<ReturnType<typeof watchClientDocument>> | null =
    null
  let guestDocument: Awaited<ReturnType<typeof watchClientDocument>> | null =
    null

  try {
    const guestPage = await guestContext.newPage()
    let guestLoads = 0
    guestPage.on('load', () => {
      guestLoads += 1
    })

    await createTestAdmin(expect, page)
    await gotoPage(
      expect,
      page,
      resolveHilosPath(HilosPages.CONTACTS),
      PAGE_READY,
    )
    await expectPageReady(expect, page)
    await expect(page.getByTestId('conn-state')).toHaveText('connected')

    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    await expectPageReady(expect, guestPage)
    await expect(guestPage.getByTestId('conn-state')).toHaveText('connected')

    const adminBlock = page.getByTestId(`contacts-admin-block-${block.id}`)
    const adminFirstRow = adminBlock.getByTestId(
      `contacts-admin-contact-${firstContact.id}`,
    )
    const adminSecondRow = adminBlock.getByTestId(
      `contacts-admin-contact-${secondContact.id}`,
    )
    await expect(adminFirstRow).toBeVisible()
    await expect(adminSecondRow).toBeVisible()
    await expect(adminBlock.getByRole('link')).toHaveText([
      'Support desk',
      'https://example.com/support-docs',
    ])

    const guestBlocks = guestPage.getByTestId('contacts-block')
    await expect(guestBlocks).toHaveCount(1)
    const guestLinks = guestBlocks.nth(0).getByTestId('contacts-link')
    await expect(guestLinks).toHaveText([
      'Support desk',
      'https://example.com/support-docs',
    ])

    const adminLoadsAfterOpen = adminLoads
    const guestLoadsAfterOpen = guestLoads
    const watchedAdminDocument = await watchClientDocument(page)
    adminDocument = watchedAdminDocument
    const watchedGuestDocument = await watchClientDocument(guestPage)
    guestDocument = watchedGuestDocument

    const expectNoReloads = async (): Promise<void> => {
      await watchedAdminDocument.unchanged()
      await watchedGuestDocument.unchanged()
      expect(adminLoads).toBe(adminLoadsAfterOpen)
      expect(guestLoads).toBe(guestLoadsAfterOpen)
    }

    const dialog = page.getByRole('dialog', { name: 'Delete contact' })

    await test.step('open and cancel contact deletion', async () => {
      await page
        .getByTestId(`contacts-admin-contact-delete-${firstContact.id}`)
        .click()
      await expect(dialog).toBeVisible()
      await expect(
        dialog.getByTestId('hilos-contacts-contact-delete'),
      ).toContainText('This permanently removes the contact from Support.')
      await expect(
        dialog.getByTestId('hilos-contacts-contact-delete-label'),
      ).toHaveText('Support desk')
      await expect(
        dialog.getByTestId('hilos-contacts-contact-delete-value'),
      ).toHaveText('support@example.com · Email')
      await expect(
        dialog.getByTestId('hilos-contacts-contact-delete-type'),
      ).toHaveCount(0)

      await dialog.getByTestId('hilos-contacts-contact-delete-cancel').click()
      await expect(dialog).toBeHidden()

      await expect(adminFirstRow).toBeVisible()
      await expect(adminSecondRow).toBeVisible()
      await expect(guestBlocks).toHaveCount(1)
      await expect(guestLinks).toHaveText([
        'Support desk',
        'https://example.com/support-docs',
      ])
      await expectNoReloads()
    })

    await test.step('delete the first contact and observe live fan-out', async () => {
      await page
        .getByTestId(`contacts-admin-contact-delete-${firstContact.id}`)
        .click()
      await expect(dialog).toBeVisible()
      await clickSubmit(
        expect,
        dialog.getByTestId('hilos-contacts-contact-delete-confirm'),
      )
      await expect(dialog).toBeHidden()
      await expect(page.getByTestId('hilos-toast-success')).toContainText(
        'Contact deleted.',
      )

      await expect(adminFirstRow).toHaveCount(0)
      await expect(adminSecondRow).toBeVisible()
      await expect(adminBlock.getByRole('link')).toHaveText([
        'https://example.com/support-docs',
      ])
      await expect(guestBlocks).toHaveCount(1)
      await expect(guestLinks).toHaveText(['https://example.com/support-docs'])
      await expectNoReloads()

      await dismissToasts(page)
    })

    await test.step('delete the last contact without a label and observe empty block on admin and vanished block on guest', async () => {
      await page
        .getByTestId(`contacts-admin-contact-delete-${secondContact.id}`)
        .click()
      await expect(dialog).toBeVisible()
      await expect(
        dialog.getByTestId('hilos-contacts-contact-delete'),
      ).toContainText('This permanently removes the contact from Support.')
      await expect(
        dialog.getByTestId('hilos-contacts-contact-delete-label'),
      ).toHaveText('https://example.com/support-docs')
      await expect(
        dialog.getByTestId('hilos-contacts-contact-delete-type'),
      ).toHaveText('Website')
      await expect(
        dialog.getByTestId('hilos-contacts-contact-delete-value'),
      ).toHaveCount(0)

      await clickSubmit(
        expect,
        dialog.getByTestId('hilos-contacts-contact-delete-confirm'),
      )
      await expect(dialog).toBeHidden()
      await expect(page.getByTestId('hilos-toast-success')).toContainText(
        'Contact deleted.',
      )

      await expect(adminSecondRow).toHaveCount(0)
      await expect(adminBlock).toBeVisible()
      await expect(
        adminBlock.getByTestId('contacts-admin-block-empty'),
      ).toHaveText('No contacts in this block yet.')
      await expect(adminBlock.getByRole('button')).toHaveCount(5)
      await expect(
        adminBlock.getByTestId(`contacts-admin-add-contact-${block.id}`),
      ).toHaveText('Add contact')
      await expect(
        adminBlock.getByTestId(`contacts-block-edit-open-${block.id}`),
      ).toHaveAccessibleName('Edit block Support')

      await expect(guestBlocks).toHaveCount(0)
      await expect(guestPage.getByTestId('contacts-empty')).toHaveText(
        'No contacts yet.',
      )
      await expect(page.getByTestId('conn-state')).toHaveText('connected')
      await expect(guestPage.getByTestId('conn-state')).toHaveText('connected')
      await expectNoReloads()
    })
  } finally {
    await adminDocument?.dispose().catch(() => undefined)
    await guestDocument?.dispose().catch(() => undefined)
    await guestContext.close()
  }
})

test('admin adds contact blocks in a modal without reload, sees server refusal, persists order across reload, and view mode blocks submission', async ({
  browser,
  page,
  contacts,
}) => {
  let fullLoads = 0
  page.on('load', () => {
    fullLoads += 1
  })

  await contacts.block({
    title: EXISTING_BLOCK_TITLE,
    description: null,
    position: 1,
  })
  const titleWithDesc = await contacts.ownBlockTitle(
    ADDED_BLOCK_WITH_DESC_TITLE,
  )
  const titleNoDesc = await contacts.ownBlockTitle(ADDED_BLOCK_NO_DESC_TITLE)

  await createTestAdmin(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )
  await expectPageReady(expect, page)

  const content = page.getByTestId('contacts-admin-content')
  await expect(content.getByRole('heading', { level: 3 })).toHaveText([
    EXISTING_BLOCK_TITLE,
  ])

  const loadsAfterInitial = fullLoads
  const openButton = page.getByTestId('contacts-admin-block-add-open')
  const modal = page.getByTestId('contacts-admin-block-add')
  const titleInput = page.getByTestId('contacts-admin-block-add-title')
  const descriptionInput = page.getByTestId(
    'contacts-admin-block-add-description',
  )
  const submitButton = page.getByTestId('contacts-admin-block-add-submit')
  const cancelButton = page.getByTestId('contacts-admin-block-add-cancel')
  const blockWithDesc = content.locator('section').filter({
    has: page.getByRole('heading', {
      level: 3,
      name: titleWithDesc,
      exact: true,
    }),
  })
  const blockNoDesc = content.locator('section').filter({
    has: page.getByRole('heading', {
      level: 3,
      name: titleNoDesc,
      exact: true,
    }),
  })

  const watchedDocument = await watchClientDocument(page)
  try {
    await test.step('add a block with title and description without reload', async () => {
      await clickSubmit(expect, openButton)
      await expect(modal).toBeVisible()
      await expect(submitButton).toBeDisabled()

      await typeInto(titleInput, titleWithDesc)
      await typeInto(descriptionInput, ADDED_BLOCK_DESCRIPTION)
      await clickSubmit(expect, submitButton)

      await expect(modal).toBeHidden()
      await watchedDocument.unchanged()
      expect(fullLoads).toBe(loadsAfterInitial)
      await expect(page.getByTestId('hilos-toast-success')).toContainText(
        'Contact block added.',
      )
      await dismissToasts(page)

      await expect(content.getByRole('heading', { level: 3 })).toHaveText([
        EXISTING_BLOCK_TITLE,
        titleWithDesc,
      ])
      await expect(blockWithDesc.locator('p')).toHaveText([
        ADDED_BLOCK_DESCRIPTION,
        'No contacts in this block yet.',
      ])
    })

    await test.step('add a second block without description without reload', async () => {
      await clickSubmit(expect, openButton)
      await expect(modal).toBeVisible()
      await expect(titleInput).toHaveValue('')
      await expect(descriptionInput).toHaveValue('')

      await typeInto(titleInput, titleNoDesc)
      await clickSubmit(expect, submitButton)

      await expect(modal).toBeHidden()
      await watchedDocument.unchanged()
      expect(fullLoads).toBe(loadsAfterInitial)
      await expect(page.getByTestId('hilos-toast-success')).toContainText(
        'Contact block added.',
      )
      await dismissToasts(page)

      await expect(content.getByRole('heading', { level: 3 })).toHaveText([
        EXISTING_BLOCK_TITLE,
        titleWithDesc,
        titleNoDesc,
      ])
      await expect(blockNoDesc.locator('p')).toHaveText([
        'No contacts in this block yet.',
      ])
    })

    await test.step('show server validation refusal inside the open modal and confirm discard', async () => {
      await clickSubmit(expect, openButton)
      await expect(modal).toBeVisible()

      const overLimitTitle = 'A'.repeat(256)
      await typeInto(titleInput, overLimitTitle)
      await clickSubmit(expect, submitButton)

      await expect(
        page.getByTestId('contacts-admin-block-add-error'),
      ).toContainText('Block title must be at most 255 characters.')
      await expect(modal).toBeVisible()
      await expect(titleInput).toHaveValue(overLimitTitle)
      await expect(page.getByTestId('hilos-toast-error')).toHaveCount(0)
      await watchedDocument.unchanged()
      expect(fullLoads).toBe(loadsAfterInitial)

      await clickSubmit(expect, cancelButton)
      const confirm = page.getByTestId('modal-confirm')
      await expect(confirm).toBeVisible()
      await clickSubmit(expect, page.getByTestId('modal-confirm-discard'))
      await expect(confirm).toBeHidden()
      await expect(modal).toBeHidden()
      await expect(content.getByRole('heading', { level: 3 })).toHaveText([
        EXISTING_BLOCK_TITLE,
        titleWithDesc,
        titleNoDesc,
      ])
    })
  } finally {
    await watchedDocument.dispose()
  }

  await test.step('keep all three blocks in display order after a full reload', async () => {
    await page.reload()
    await expectPageReady(expect, page)

    await expect(content.getByRole('heading', { level: 3 })).toHaveText([
      EXISTING_BLOCK_TITLE,
      titleWithDesc,
      titleNoDesc,
    ])
    await expect(blockWithDesc.locator('p')).toHaveText([
      ADDED_BLOCK_DESCRIPTION,
      'No contacts in this block yet.',
    ])
    await expect(blockNoDesc.locator('p')).toHaveText([
      'No contacts in this block yet.',
    ])
  })

  await test.step('block submission for a guest viewer in admin view mode', async () => {
    try {
      await setAdminViewMode(true)
      const viewerContext = await browser.newContext()
      try {
        const viewerPage = await viewerContext.newPage()
        const sentBlockAdds = countSentFrames(
          viewerPage,
          HILOS_CONTACTS_BLOCK_ADD_ACTION,
        )

        await gotoPage(
          expect,
          viewerPage,
          resolveHilosPath(HilosPages.CONTACTS),
          PAGE_READY,
        )
        await expectPageReady(expect, viewerPage)

        const banner = viewerPage.getByTestId('view-mode-banner')
        await expect(banner).toBeVisible()
        await expect(
          banner.locator(`#${HILOS_VIEW_MODE_STRIP_TEXT_ID}`),
        ).toBeVisible()
        await expect(
          viewerPage
            .getByTestId('contacts-admin-content')
            .getByRole('heading', { level: 3 }),
        ).toHaveText([EXISTING_BLOCK_TITLE, titleWithDesc, titleNoDesc])

        await clickSubmit(
          expect,
          viewerPage.getByTestId('contacts-admin-block-add-open'),
        )
        const viewerModal = viewerPage.getByTestId('contacts-admin-block-add')
        await expect(viewerModal).toBeVisible()

        await typeInto(
          viewerPage.getByTestId('contacts-admin-block-add-title'),
          'Viewer draft block',
        )

        const viewerSave = viewerPage.getByTestId(
          'contacts-admin-block-add-submit',
        )
        await expect(viewerSave).toBeDisabled()
        await expect(viewerSave).toHaveAttribute(
          'aria-describedby',
          new RegExp(`(^| )${HILOS_VIEW_MODE_STRIP_TEXT_ID}( |$)`),
        )
        await expect(viewerSave).toHaveAccessibleDescription(
          'View mode · You can look around, but not change anything.',
        )

        await viewerPage
          .locator('#contacts-admin-block-add-form')
          .evaluate((form) => {
            if (!(form instanceof HTMLFormElement)) {
              throw new Error('Expected contacts block add form element')
            }
            form.requestSubmit()
          })
        await expect(viewerModal).toBeVisible()
        expect(sentBlockAdds()).toBe(0)

        await clickSubmit(
          expect,
          viewerPage.getByTestId('contacts-admin-block-add-cancel'),
        )
        const viewerConfirm = viewerPage.getByTestId('modal-confirm')
        await expect(viewerConfirm).toBeVisible()
        await clickSubmit(
          expect,
          viewerPage.getByTestId('modal-confirm-discard'),
        )
        await expect(viewerConfirm).toBeHidden()
        await expect(viewerModal).toBeHidden()
        expect(sentBlockAdds()).toBe(0)
      } finally {
        await viewerContext.close()
      }
    } finally {
      await setAdminViewMode(false)
    }
  })
})

test('admin cancels and then confirms contact block deletion with live admin and guest updates without reload', async ({
  page,
  browser,
  contacts,
}) => {
  let adminFullLoads = 0
  page.on('load', () => {
    adminFullLoads += 1
  })

  // Declare blocks before contacts so LIFO teardown clears contacts first.
  const targetBlockTitle = 'Legacy Support'
  const keptBlockTitle = 'General'
  const targetBlock = await contacts.block({
    title: targetBlockTitle,
    description: 'Old support channels scheduled for removal.',
    position: 1,
  })
  const keptBlock = await contacts.block({
    title: keptBlockTitle,
    description: 'Active contact channels.',
    position: 2,
  })

  const targetVisibleContact = await contacts.contact({
    blockId: targetBlock.id,
    type: 'email',
    value: 'legacy-public@example.com',
    label: 'Legacy desk',
    visible: true,
    position: 1,
  })
  const targetHiddenContact = await contacts.contact({
    blockId: targetBlock.id,
    type: 'email',
    value: 'legacy-hidden@example.com',
    label: 'Legacy internal',
    visible: false,
    position: 2,
  })
  const keptVisibleContact = await contacts.contact({
    blockId: keptBlock.id,
    type: 'email',
    value: 'general@example.com',
    label: 'General inbox',
    visible: true,
    position: 1,
  })

  await createTestAdmin(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )
  await expectPageReady(expect, page)
  await expect(page.getByTestId('conn-state')).toHaveText('connected')

  const guestContext = await browser.newContext()
  try {
    const guestPage = await guestContext.newPage()
    let guestFullLoads = 0
    guestPage.on('load', () => {
      guestFullLoads += 1
    })

    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    await expectPageReady(expect, guestPage)
    await expect(guestPage.getByTestId('conn-state')).toHaveText('connected')

    const adminLoadsBeforeActions = adminFullLoads
    const guestLoadsBeforeActions = guestFullLoads
    const adminDocument = await watchClientDocument(page)
    try {
      const guestDocument = await watchClientDocument(guestPage)
      try {
        const content = page.getByTestId('contacts-admin-content')
        const targetAdminSection = content.getByTestId(
          `contacts-admin-block-${targetBlock.id}`,
        )
        const keptAdminSection = content.getByTestId(
          `contacts-admin-block-${keptBlock.id}`,
        )
        const targetVisibleRow = targetAdminSection.getByTestId(
          `contacts-admin-contact-${targetVisibleContact.id}`,
        )
        const targetHiddenRow = targetAdminSection.getByTestId(
          `contacts-admin-contact-${targetHiddenContact.id}`,
        )
        const keptVisibleRow = keptAdminSection.getByTestId(
          `contacts-admin-contact-${keptVisibleContact.id}`,
        )
        const guestBlocks = guestPage.getByTestId('contacts-block')

        await test.step('initial state on admin and guest tabs', async () => {
          await expect(content.getByRole('heading', { level: 2 })).toHaveText([
            'Intro line',
            'Blocks',
          ])
          await expect(content.getByRole('heading', { level: 3 })).toHaveText([
            targetBlockTitle,
            keptBlockTitle,
          ])
          await expect(targetAdminSection).toBeVisible()
          await expect(targetVisibleRow.getByRole('link')).toHaveText(
            'Legacy desk',
          )
          await expect(targetHiddenRow.getByRole('link')).toHaveText(
            'Legacy internal',
          )
          await expect(
            targetHiddenRow.getByTestId('contacts-admin-contact-hidden'),
          ).toHaveText('Hidden')
          await expect(keptAdminSection).toBeVisible()
          await expect(keptVisibleRow.getByRole('link')).toHaveText(
            'General inbox',
          )

          await expect(guestBlocks).toHaveCount(2)
          await expect(
            guestBlocks.nth(0).getByRole('heading', { level: 2 }),
          ).toHaveText(targetBlockTitle)
          await expect(
            guestBlocks.nth(0).getByTestId('contacts-link'),
          ).toHaveText(['Legacy desk'])
          await expect(guestPage.getByText('Legacy internal')).toHaveCount(0)
          await expect(
            guestBlocks.nth(1).getByRole('heading', { level: 2 }),
          ).toHaveText(keptBlockTitle)
          await expect(
            guestBlocks.nth(1).getByTestId('contacts-link'),
          ).toHaveText(['General inbox'])
        })

        const openDeleteButton = content.getByTestId(
          `contacts-block-delete-open-${targetBlock.id}`,
        )
        const dialog = page.getByRole('dialog', {
          name: 'Delete block',
          exact: true,
        })
        const expectedSummary = `Block "${targetBlockTitle}" and its 2 contacts will be deleted.`

        await test.step('open confirmation dialog and cancel without changes', async () => {
          await openDeleteButton.click()
          await expect(dialog).toBeVisible()
          await expect(
            dialog.getByTestId('contacts-block-delete-summary'),
          ).toHaveText(expectedSummary)

          await dialog.getByTestId('contacts-block-delete-cancel').click()
          await expect(dialog).toHaveCount(0)

          await expect(targetAdminSection).toBeVisible()
          await expect(targetVisibleRow).toBeVisible()
          await expect(targetHiddenRow).toBeVisible()
          await expect(keptAdminSection).toBeVisible()
          await expect(keptVisibleRow).toBeVisible()

          await expect(guestBlocks).toHaveCount(2)
          await expect(
            guestBlocks.nth(0).getByTestId('contacts-link'),
          ).toHaveText(['Legacy desk'])
          await expect(
            guestBlocks.nth(1).getByTestId('contacts-link'),
          ).toHaveText(['General inbox'])

          await adminDocument.unchanged()
          await guestDocument.unchanged()
          expect(adminFullLoads).toBe(adminLoadsBeforeActions)
          expect(guestFullLoads).toBe(guestLoadsBeforeActions)
        })

        await test.step('confirm deletion and verify live updates on both tabs', async () => {
          await openDeleteButton.click()
          await expect(dialog).toBeVisible()
          await expect(
            dialog.getByTestId('contacts-block-delete-summary'),
          ).toHaveText(expectedSummary)

          await clickSubmit(
            expect,
            dialog.getByTestId('contacts-block-delete-confirm'),
          )
          await expect(dialog).toHaveCount(0)
          await expect(page.getByTestId('hilos-toast-success')).toContainText(
            `Block "${targetBlockTitle}" deleted.`,
          )

          await expect(targetAdminSection).toHaveCount(0)
          await expect(
            content.getByTestId(
              `contacts-admin-contact-${targetVisibleContact.id}`,
            ),
          ).toHaveCount(0)
          await expect(
            content.getByTestId(
              `contacts-admin-contact-${targetHiddenContact.id}`,
            ),
          ).toHaveCount(0)
          await expect(content.getByRole('heading', { level: 2 })).toHaveText([
            'Intro line',
            'Blocks',
          ])
          await expect(content.getByRole('heading', { level: 3 })).toHaveText([
            keptBlockTitle,
          ])
          await expect(keptAdminSection).toBeVisible()
          await expect(keptVisibleRow).toBeVisible()
          await expect(keptVisibleRow.getByRole('link')).toHaveText(
            'General inbox',
          )
          await expect(content.getByTestId('contacts-admin-empty')).toHaveCount(
            0,
          )
          await expect(page.getByTestId('conn-state')).toHaveText('connected')

          await expect(guestBlocks).toHaveCount(1)
          await expect(
            guestBlocks.nth(0).getByRole('heading', { level: 2 }),
          ).toHaveText(keptBlockTitle)
          await expect(
            guestBlocks.nth(0).getByTestId('contacts-link'),
          ).toHaveText(['General inbox'])
          await expect(guestPage.getByText(targetBlockTitle)).toHaveCount(0)
          await expect(guestPage.getByText('Legacy desk')).toHaveCount(0)
          await expect(guestPage.getByText('Legacy internal')).toHaveCount(0)
          await expect(guestPage.getByTestId('contacts-empty')).toHaveCount(0)
          await expect(guestPage.getByTestId('conn-state')).toHaveText(
            'connected',
          )

          await adminDocument.unchanged()
          await guestDocument.unchanged()
          expect(adminFullLoads).toBe(adminLoadsBeforeActions)
          expect(guestFullLoads).toBe(guestLoadsBeforeActions)
        })
      } finally {
        await guestDocument.dispose()
      }
    } finally {
      await adminDocument.dispose()
    }
  } finally {
    await guestContext.close()
  }
})

test('admin adds contacts in a modal with type validation, live guest delivery, and reload persistence', async ({
  browser,
  page,
  contacts,
}) => {
  let adminFullLoads = 0
  page.on('load', () => {
    adminFullLoads += 1
  })

  // Declare blocks before contacts so LIFO teardown clears fixture contacts
  // first and block deletion removes UI-added contacts inside each block.
  const firstBlock = await contacts.block({
    title: 'Support',
    description: 'Direct channels for the team.',
    position: 1,
  })
  const secondBlock = await contacts.block({
    title: 'Project',
    description: null,
    position: 2,
  })
  await contacts.contact({
    blockId: firstBlock.id,
    type: 'email',
    value: 'support@example.com',
    label: 'Support desk',
    visible: true,
    position: 1,
  })

  await createTestAdmin(expect, page)
  await gotoPage(
    expect,
    page,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )
  await expectPageReady(expect, page)

  const guestContext = await browser.newContext()
  let adminDoc: Awaited<ReturnType<typeof watchClientDocument>> | null = null
  let guestDoc: Awaited<ReturnType<typeof watchClientDocument>> | null = null

  try {
    const guestPage = await guestContext.newPage()
    let guestFullLoads = 0
    guestPage.on('load', () => {
      guestFullLoads += 1
    })

    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    await expectPageReady(expect, guestPage)

    const firstAdminSection = page.getByTestId(
      `contacts-admin-block-${firstBlock.id}`,
    )
    const secondAdminSection = page.getByTestId(
      `contacts-admin-block-${secondBlock.id}`,
    )
    const guestBlocks = guestPage.getByTestId('contacts-block')

    await expect(firstAdminSection.getByRole('link')).toHaveText([
      'Support desk',
    ])
    await expect(
      secondAdminSection.getByTestId('contacts-admin-block-empty'),
    ).toHaveText('No contacts in this block yet.')
    await expect(guestBlocks).toHaveCount(1)
    await expect(
      guestBlocks.nth(0).getByRole('heading', { level: 2 }),
    ).toHaveText('Support')
    await expect(guestBlocks.nth(0).getByTestId('contacts-link')).toHaveText([
      'Support desk',
    ])

    const adminLoadsBeforeActions = adminFullLoads
    const guestLoadsBeforeActions = guestFullLoads
    const activeAdminDoc = await watchClientDocument(page)
    adminDoc = activeAdminDoc
    const activeGuestDoc = await watchClientDocument(guestPage)
    guestDoc = activeGuestDoc

    const modal = page.getByTestId('hilos-contact-modal')
    const typeSelect = modal.getByTestId('hilos-contact-modal-type')
    const valueInput = modal.getByTestId('hilos-contact-modal-value')
    const valueHint = modal.getByTestId('hilos-contact-modal-value-hint')
    const labelInput = modal.getByTestId('hilos-contact-modal-label')
    const blockSelect = modal.getByTestId('hilos-contact-modal-block')
    const submitButton = page.getByTestId('hilos-contact-modal-submit')

    await test.step('server type validation refuses an invalid email and keeps the draft', async () => {
      await firstAdminSection
        .getByTestId(`contacts-admin-add-contact-${firstBlock.id}`)
        .click()
      await expect(modal).toBeVisible()
      await expect(typeSelect).toHaveValue('email')
      await expect(blockSelect).toHaveValue(String(firstBlock.id))
      await expect(valueHint).toHaveText(
        'Email address, e.g. support@example.com',
      )

      await typeInto(valueInput, 'not-an-email')
      await clickSubmit(expect, submitButton)

      await expect(
        modal.getByTestId('hilos-contact-modal-error'),
      ).toContainText('Enter a valid email address.')
      await expect(modal).toBeVisible()
      await expect(typeSelect).toHaveValue('email')
      await expect(valueInput).toHaveValue('not-an-email')
      await expect(blockSelect).toHaveValue(String(firstBlock.id))
      await expect(submitButton).toBeEnabled()
      await expect(firstAdminSection.getByRole('link')).toHaveText([
        'Support desk',
      ])
      await expect(guestBlocks.nth(0).getByTestId('contacts-link')).toHaveText([
        'Support desk',
      ])
    })

    await test.step('adding a label-free Telegram contact places it last and updates guest live', async () => {
      await typeSelect.selectOption('telegram')
      await expect(valueHint).toHaveText(
        'Username or t.me link, e.g. @username or https://t.me/username',
      )
      await typeInto(valueInput, '@hilos_added_2495')
      await expect(labelInput).toHaveValue('')
      await clickSubmit(expect, submitButton)

      await expect(modal).toHaveCount(0)
      await expect(page.getByTestId('hilos-toast-success')).toContainText(
        'Contact added.',
      )
      await dismissToasts(page)

      const firstAdminLinks = firstAdminSection.getByRole('link')
      await expect(firstAdminLinks).toHaveText([
        'Support desk',
        '@hilos_added_2495',
      ])
      await expect(firstAdminLinks.nth(1)).toHaveAttribute(
        'href',
        'https://t.me/hilos_added_2495',
      )
      await expect(firstAdminLinks.nth(1)).not.toHaveAttribute('target', /.*/)
      await expect(
        firstAdminSection.getByTestId('contacts-admin-contact-hidden'),
      ).toHaveCount(0)
      await activeAdminDoc.unchanged()
      expect(adminFullLoads).toBe(adminLoadsBeforeActions)

      await expect(guestBlocks).toHaveCount(1)
      const guestFirstLinks = guestBlocks.nth(0).getByTestId('contacts-link')
      await expect(guestFirstLinks).toHaveText([
        'Support desk',
        '@hilos_added_2495',
      ])
      await expect(guestFirstLinks.nth(1)).toHaveAttribute(
        'href',
        'https://t.me/hilos_added_2495',
      )
      await activeGuestDoc.unchanged()
      expect(guestFullLoads).toBe(guestLoadsBeforeActions)
    })

    await test.step('switching blocks adds a labeled GitHub contact and reveals the second block to guest live', async () => {
      await firstAdminSection
        .getByTestId(`contacts-admin-add-contact-${firstBlock.id}`)
        .click()
      await expect(modal).toBeVisible()
      await expect(blockSelect).toHaveValue(String(firstBlock.id))

      await blockSelect.selectOption(String(secondBlock.id))
      await typeSelect.selectOption('github')
      await expect(valueHint).toHaveText(
        'Owner, owner/repo, or github.com link, e.g. octocat or owner/repo',
      )
      await typeInto(valueInput, 'hilos-dev/hilos')
      await typeInto(labelInput, 'Hilos repo')
      await clickSubmit(expect, submitButton)

      await expect(modal).toHaveCount(0)
      await expect(page.getByTestId('hilos-toast-success')).toContainText(
        'Contact added.',
      )
      await dismissToasts(page)

      await expect(
        secondAdminSection.getByTestId('contacts-admin-block-empty'),
      ).toHaveCount(0)
      const secondAdminLinks = secondAdminSection.getByRole('link')
      await expect(secondAdminLinks).toHaveText(['Hilos repo'])
      await expect(secondAdminLinks.nth(0)).toHaveAttribute(
        'href',
        'https://github.com/hilos-dev/hilos',
      )
      await expect(secondAdminLinks.nth(0)).not.toHaveAttribute('target', /.*/)
      await expect(
        secondAdminSection.getByTestId('contacts-admin-contact-hidden'),
      ).toHaveCount(0)
      await expect(firstAdminSection.getByRole('link')).toHaveText([
        'Support desk',
        '@hilos_added_2495',
      ])
      await activeAdminDoc.unchanged()
      expect(adminFullLoads).toBe(adminLoadsBeforeActions)

      await expect(guestBlocks).toHaveCount(2)
      const guestSecondBlock = guestBlocks.nth(1)
      await expect(
        guestSecondBlock.getByRole('heading', { level: 2 }),
      ).toHaveText('Project')
      const guestSecondLinks = guestSecondBlock.getByTestId('contacts-link')
      await expect(guestSecondLinks).toHaveText(['Hilos repo'])
      await expect(guestSecondLinks.nth(0)).toHaveAttribute(
        'href',
        'https://github.com/hilos-dev/hilos',
      )
      await activeGuestDoc.unchanged()
      expect(guestFullLoads).toBe(guestLoadsBeforeActions)
    })

    await test.step('reloading the admin page keeps both added contacts in order', async () => {
      await activeAdminDoc.dispose()
      adminDoc = null

      await page.reload()
      await expectPageReady(expect, page)

      const firstAdminLinks = firstAdminSection.getByRole('link')
      await expect(firstAdminLinks).toHaveText([
        'Support desk',
        '@hilos_added_2495',
      ])
      await expect(firstAdminLinks.nth(1)).toHaveAttribute(
        'href',
        'https://t.me/hilos_added_2495',
      )
      await expect(
        firstAdminSection.getByTestId('contacts-admin-contact-hidden'),
      ).toHaveCount(0)

      await expect(
        secondAdminSection.getByTestId('contacts-admin-block-empty'),
      ).toHaveCount(0)
      const secondAdminLinks = secondAdminSection.getByRole('link')
      await expect(secondAdminLinks).toHaveText(['Hilos repo'])
      await expect(secondAdminLinks.nth(0)).toHaveAttribute(
        'href',
        'https://github.com/hilos-dev/hilos',
      )
      await expect(
        secondAdminSection.getByTestId('contacts-admin-contact-hidden'),
      ).toHaveCount(0)
    })
  } finally {
    try {
      if (adminDoc !== null) {
        await adminDoc.dispose()
      }
    } finally {
      try {
        if (guestDoc !== null) {
          await guestDoc.dispose()
        }
      } finally {
        await guestContext.close()
      }
    }
  }
})

test('two admins merge a live contact label into an open move draft without reload', async ({
  browser,
  page,
  contacts,
}) => {
  const sourceTitle = 'Support channels'
  const destinationTitle = 'Project channels'
  const contactLabel = 'Support inbox'
  const updatedLabel = 'Project support inbox'
  const residentLabel = 'Project inbox'
  const contactValue = 'support@example.com'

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
  const contact = await contacts.contact({
    blockId: source.id,
    type: 'email',
    value: contactValue,
    label: contactLabel,
    visible: true,
    position: 1,
  })
  await contacts.contact({
    blockId: destination.id,
    type: 'email',
    value: 'project@example.com',
    label: residentLabel,
    visible: true,
    position: 1,
  })

  const secondPage = await browser.newPage()
  try {
    const guestPage = await browser.newPage()
    try {
      for (const adminPage of [page, secondPage]) {
        await createTestAdmin(expect, adminPage)
        await gotoPage(
          expect,
          adminPage,
          resolveHilosPath(HilosPages.CONTACTS),
          PAGE_READY,
        )
      }
      await gotoPage(
        expect,
        guestPage,
        resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
        PAGE_READY,
      )

      const documents = await Promise.all(
        [page, secondPage, guestPage].map(watchClientDocument),
      )
      try {
        const sourceId = `contacts-admin-block-${source.id}`
        const destinationId = `contacts-admin-block-${destination.id}`
        const rowId = `contacts-admin-contact-${contact.id}`
        const editId = `contacts-admin-contact-edit-${contact.id}`
        const guestBlocks = guestPage.getByTestId('contacts-block')
        const guestSource = guestBlocks.filter({
          has: guestPage.getByRole('heading', {
            name: sourceTitle,
            exact: true,
          }),
        })
        const guestDestination = guestBlocks.filter({
          has: guestPage.getByRole('heading', {
            name: destinationTitle,
            exact: true,
          }),
        })
        const firstDialog = page.getByRole('dialog', { name: 'Edit contact' })
        const secondDialog = secondPage.getByRole('dialog', {
          name: 'Edit contact',
        })
        const firstBlock = firstDialog.getByTestId('hilos-contact-modal-block')
        const firstLabel = firstDialog.getByTestId('hilos-contact-modal-label')

        await test.step('the first admin drafts a move from the current block', async () => {
          await expect(guestSource.getByTestId('contacts-link')).toHaveText([
            contactLabel,
          ])
          await expect(
            guestDestination.getByTestId('contacts-link'),
          ).toHaveText([residentLabel])
          await page.getByTestId(sourceId).getByTestId(editId).click()
          await expect(firstDialog).toBeVisible()
          await expect(firstLabel).toHaveValue(contactLabel)
          await expect(firstBlock).toHaveValue(String(source.id))
          await firstBlock.selectOption(String(destination.id))
        })

        await test.step('the second admin saves a label that reaches the open move draft', async () => {
          await secondPage.getByTestId(sourceId).getByTestId(editId).click()
          await expect(secondDialog).toBeVisible()
          await typeInto(
            secondDialog.getByTestId('hilos-contact-modal-label'),
            updatedLabel,
          )
          await clickSubmit(
            expect,
            secondDialog.getByTestId('hilos-contact-modal-submit'),
          )
          await expect(secondDialog).toBeHidden()
          await expect(
            secondPage.getByTestId('hilos-toast-success'),
          ).toContainText('Contact saved.')
          await expect(firstLabel).toHaveValue(updatedLabel)
          await expect(firstBlock).toHaveValue(String(destination.id))
          await expect(guestSource.getByTestId('contacts-link')).toHaveText([
            updatedLabel,
          ])
        })

        await test.step('saving moves the same contact to the end of the destination', async () => {
          await clickSubmit(
            expect,
            firstDialog.getByTestId('hilos-contact-modal-submit'),
          )
          await expect(firstDialog).toBeHidden()
          await expect(page.getByTestId('hilos-toast-success')).toContainText(
            'Contact saved.',
          )

          for (const adminPage of [page, secondPage]) {
            const adminSource = adminPage.getByTestId(sourceId)
            const adminDestination = adminPage.getByTestId(destinationId)
            await expect(adminSource.getByRole('link')).toHaveCount(0)
            await expect(adminDestination.getByRole('link')).toHaveText([
              residentLabel,
              updatedLabel,
            ])
            await expect(
              adminDestination.getByTestId(rowId).getByRole('link'),
            ).toHaveText(updatedLabel)
          }
          await expect(guestSource).toHaveCount(0)
          const guestLinks = guestDestination.getByTestId('contacts-link')
          await expect(guestLinks).toHaveText([residentLabel, updatedLabel])
          await expect(guestLinks.last()).toHaveAttribute(
            'href',
            `mailto:${contactValue}`,
          )
          await Promise.all(documents.map((document) => document.unchanged()))
        })
      } finally {
        await Promise.allSettled(
          documents.map((document) => document.dispose()),
        )
      }
    } finally {
      await guestPage.close()
    }
  } finally {
    await secondPage.close()
  }
})

test('two admins merge a live description clear into an open title draft and a guest page shows the saved block without reload', async ({
  browser,
  page,
  contacts,
}) => {
  const blockTitle = 'Hours Desk 2493'
  const blockDescription = 'Weekday hours for the desk 2493'
  const renamedTitle = 'Hours Desk renamed 2493'
  const contactLabel = 'Hours desk 2493'

  let firstLoads = 0
  page.on('load', () => {
    firstLoads += 1
  })

  // Declare the block before its contact so LIFO teardown clears the contact first.
  const block = await contacts.block({
    title: blockTitle,
    description: blockDescription,
    position: 1,
  })
  await contacts.contact({
    blockId: block.id,
    type: 'email',
    value: 'hours-2493@example.com',
    label: contactLabel,
    visible: true,
    position: 1,
  })

  const secondContext = await browser.newContext()
  try {
    const guestContext = await browser.newContext()
    try {
      const secondPage = await secondContext.newPage()
      const guestPage = await guestContext.newPage()
      let secondLoads = 0
      let guestLoads = 0
      secondPage.on('load', () => {
        secondLoads += 1
      })
      guestPage.on('load', () => {
        guestLoads += 1
      })

      await createTestAdmin(expect, page)
      await gotoPage(
        expect,
        page,
        resolveHilosPath(HilosPages.CONTACTS),
        PAGE_READY,
      )
      await expectPageReady(expect, page)
      await expect(page.getByTestId('conn-state')).toHaveText('connected')

      await createTestAdmin(expect, secondPage)
      await gotoPage(
        expect,
        secondPage,
        resolveHilosPath(HilosPages.CONTACTS),
        PAGE_READY,
      )
      await expectPageReady(expect, secondPage)
      await expect(secondPage.getByTestId('conn-state')).toHaveText('connected')

      await gotoPage(
        expect,
        guestPage,
        resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
        PAGE_READY,
      )
      await expectPageReady(expect, guestPage)
      await expect(guestPage.getByTestId('conn-state')).toHaveText('connected')

      const firstLoadsBefore = firstLoads
      const secondLoadsBefore = secondLoads
      const guestLoadsBefore = guestLoads
      const firstDocument = await watchClientDocument(page)
      const secondDocument = await watchClientDocument(secondPage)
      const guestDocument = await watchClientDocument(guestPage)
      try {
        const firstSection = page.getByTestId(
          `contacts-admin-block-${block.id}`,
        )
        const secondSection = secondPage.getByTestId(
          `contacts-admin-block-${block.id}`,
        )
        const guestBlock = guestPage.getByTestId('contacts-block').filter({
          hasText: contactLabel,
        })
        const firstDialog = page.getByRole('dialog', {
          name: 'Edit block',
          exact: true,
        })
        const firstTitle = firstDialog.getByTestId('contacts-block-edit-title')
        const firstDescription = firstDialog.getByTestId(
          'contacts-block-edit-description',
        )

        await test.step('three open pages already show the saved block', async () => {
          await expect(
            firstSection.getByRole('heading', { level: 3 }),
          ).toHaveText(blockTitle)
          await expect(firstSection.locator('p')).toHaveText(blockDescription)
          await expect(
            secondSection.getByRole('heading', { level: 3 }),
          ).toHaveText(blockTitle)
          await expect(
            guestBlock.getByRole('heading', { level: 2 }),
          ).toHaveText(blockTitle)
          await expect(guestBlock.locator('p')).toHaveText(blockDescription)
          await expect(guestBlock.getByTestId('contacts-link')).toHaveText(
            contactLabel,
          )
        })

        await test.step('the first admin drafts a new title and leaves the description', async () => {
          await firstSection
            .getByTestId(`contacts-block-edit-open-${block.id}`)
            .click()
          await expect(firstDialog).toBeVisible()
          await expect(firstTitle).toBeFocused()
          await expect(firstTitle).toHaveValue(blockTitle)
          await expect(firstDescription).toHaveValue(blockDescription)
          await typeInto(firstTitle, renamedTitle)
          await expect(firstDialog).toBeVisible()
          await expect(firstTitle).toHaveValue(renamedTitle)
          await expect(firstDescription).toHaveValue(blockDescription)
        })

        await test.step('the second admin clears the description and saves', async () => {
          const secondDialog = secondPage.getByRole('dialog', {
            name: 'Edit block',
            exact: true,
          })
          const secondDescription = secondDialog.getByTestId(
            'contacts-block-edit-description',
          )
          await secondSection
            .getByTestId(`contacts-block-edit-open-${block.id}`)
            .click()
          await expect(secondDialog).toBeVisible()
          await expect(
            secondDialog.getByTestId('contacts-block-edit-title'),
          ).toHaveValue(blockTitle)
          await expect(secondDescription).toHaveValue(blockDescription)
          // A standalone clear stays fill(''); the empty value still comes from the window.
          await secondDescription.fill('')
          await expect(secondDescription).toHaveValue('')
          await clickSubmit(
            expect,
            secondDialog.getByTestId('contacts-block-edit-submit'),
          )
          await expect(secondDialog).toBeHidden()
          await expect(
            secondPage.getByTestId('hilos-toast-success'),
          ).toContainText('Contact block saved.')
          await secondDocument.unchanged()
          expect(secondLoads).toBe(secondLoadsBefore)
        })

        await test.step('the open draft takes the cleared description and saves the new title', async () => {
          await expect(firstDialog).toBeVisible()
          await expect(firstDescription).toHaveValue('')
          await expect(firstTitle).toHaveValue(renamedTitle)
          await expect(
            firstSection.getByRole('heading', { level: 3 }),
          ).toHaveText(blockTitle)
          await expect(firstSection.locator('p')).toHaveCount(0)
          await clickSubmit(
            expect,
            firstDialog.getByTestId('contacts-block-edit-submit'),
          )
          await expect(firstDialog).toBeHidden()
          await expect(page.getByTestId('hilos-toast-success')).toContainText(
            'Contact block saved.',
          )
          await expect(
            firstSection.getByRole('heading', { level: 3 }),
          ).toHaveText(renamedTitle)
          await expect(firstSection.locator('p')).toHaveCount(0)
          await firstDocument.unchanged()
          expect(firstLoads).toBe(firstLoadsBefore)
        })

        await test.step('the guest page opened at the start shows the saved block without reload', async () => {
          await expect(
            guestBlock.getByRole('heading', { level: 2 }),
          ).toHaveText(renamedTitle)
          await expect(guestBlock.locator('p')).toHaveCount(0)
          await expect(guestPage.getByText(blockDescription)).toHaveCount(0)
          await expect(guestBlock.getByTestId('contacts-link')).toHaveText(
            contactLabel,
          )
          await firstDocument.unchanged()
          await secondDocument.unchanged()
          await guestDocument.unchanged()
          expect(firstLoads).toBe(firstLoadsBefore)
          expect(secondLoads).toBe(secondLoadsBefore)
          expect(guestLoads).toBe(guestLoadsBefore)
        })
      } finally {
        await firstDocument.dispose().catch(() => undefined)
        await secondDocument.dispose().catch(() => undefined)
        await guestDocument.dispose().catch(() => undefined)
      }
    } finally {
      await guestContext.close()
    }
  } finally {
    await secondContext.close()
  }
})

test('admin reorders blocks and contacts from the keyboard and the open guest page follows without reload', async ({
  browser,
  page,
  contacts,
}) => {
  const alphaTitle = 'Reorder Alpha 2498'
  const betaTitle = 'Reorder Beta 2498'
  const firstLabel = 'Reorder first 2498'
  const secondLabel = 'Reorder second 2498'
  const thirdLabel = 'Reorder third 2498'
  const betaLabel = 'Reorder beta desk 2498'

  // Declare the blocks before their contacts so LIFO teardown clears contacts first.
  const alpha = await contacts.block({
    title: alphaTitle,
    description: null,
    position: 1,
  })
  const beta = await contacts.block({
    title: betaTitle,
    description: null,
    position: 2,
  })
  const first = await contacts.contact({
    blockId: alpha.id,
    type: 'email',
    value: 'reorder-first-2498@example.com',
    label: firstLabel,
    visible: true,
    position: 1,
  })
  await contacts.contact({
    blockId: alpha.id,
    type: 'email',
    value: 'reorder-second-2498@example.com',
    label: secondLabel,
    visible: true,
    position: 2,
  })
  await contacts.contact({
    blockId: alpha.id,
    type: 'email',
    value: 'reorder-third-2498@example.com',
    label: thirdLabel,
    visible: true,
    position: 3,
  })
  await contacts.contact({
    blockId: beta.id,
    type: 'email',
    value: 'reorder-beta-2498@example.com',
    label: betaLabel,
    visible: true,
    position: 1,
  })

  let adminLoads = 0
  page.on('load', () => {
    adminLoads += 1
  })
  const guestContext = await browser.newContext()
  let adminDocument: Awaited<ReturnType<typeof watchClientDocument>> | null =
    null
  let guestDocument: Awaited<ReturnType<typeof watchClientDocument>> | null =
    null

  try {
    const guestPage = await guestContext.newPage()
    let guestLoads = 0
    guestPage.on('load', () => {
      guestLoads += 1
    })

    await createTestAdmin(expect, page)
    await gotoPage(
      expect,
      page,
      resolveHilosPath(HilosPages.CONTACTS),
      PAGE_READY,
    )
    await expectPageReady(expect, page)
    await expect(page.getByTestId('conn-state')).toHaveText('connected')

    await gotoPage(
      expect,
      guestPage,
      resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
      PAGE_READY,
    )
    await expectPageReady(expect, guestPage)
    await expect(guestPage.getByTestId('conn-state')).toHaveText('connected')

    // The order is the data the admin sets: only this test's own rows are
    // compared, in document order, whatever else the tables hold.
    const ownTitle = /^Reorder (Alpha|Beta) 2498$/
    const adminTitles = page.getByRole('heading', { level: 3, name: ownTitle })
    const adminAlphaLinks = page
      .getByTestId(`contacts-admin-block-${alpha.id}`)
      .getByRole('link')
    const guestTitles = guestPage.getByRole('heading', {
      level: 2,
      name: ownTitle,
    })
    const guestAlphaLinks = guestPage
      .getByTestId('contacts-block')
      .filter({
        has: guestPage.getByRole('heading', { name: alphaTitle, exact: true }),
      })
      .getByTestId('contacts-link')
    await expect(adminTitles).toHaveText([alphaTitle, betaTitle])
    await expect(adminAlphaLinks).toHaveText([
      firstLabel,
      secondLabel,
      thirdLabel,
    ])
    await expect(guestTitles).toHaveText([alphaTitle, betaTitle])
    await expect(guestAlphaLinks).toHaveText([
      firstLabel,
      secondLabel,
      thirdLabel,
    ])

    const adminLoadsAfterOpen = adminLoads
    const guestLoadsAfterOpen = guestLoads
    const watchedAdminDocument = await watchClientDocument(page)
    adminDocument = watchedAdminDocument
    const watchedGuestDocument = await watchClientDocument(guestPage)
    guestDocument = watchedGuestDocument
    const expectNoReloads = async (): Promise<void> => {
      await watchedAdminDocument.unchanged()
      await watchedGuestDocument.unchanged()
      expect(adminLoads).toBe(adminLoadsAfterOpen)
      expect(guestLoads).toBe(guestLoadsAfterOpen)
    }

    const betaUp = page.getByTestId(`contacts-admin-block-move-up-${beta.id}`)
    const firstUp = page.getByTestId(
      `contacts-admin-contact-move-up-${first.id}`,
    )
    const firstDown = page.getByTestId(
      `contacts-admin-contact-move-down-${first.id}`,
    )

    await test.step('the admin steps Beta up and the guest sees it above Alpha', async () => {
      await expect(betaUp).toHaveAccessibleName(`Move block ${betaTitle} up`)
      await betaUp.click()
      await expect(betaUp).toBeDisabled()
      await expect(betaUp).not.toHaveAttribute('aria-busy', 'true')

      await expect(adminTitles).toHaveText([betaTitle, alphaTitle])
      await expect(guestTitles).toHaveText([betaTitle, alphaTitle])
      await expectNoReloads()
    })

    await test.step('a keyboard step down keeps the focus on the arrow of the contact now in the middle', async () => {
      await expect(firstDown).toHaveAccessibleName(
        `Move contact ${firstLabel} down`,
      )
      await firstDown.focus()
      await page.keyboard.press('Enter')
      await expect(adminAlphaLinks).toHaveText([
        secondLabel,
        firstLabel,
        thirdLabel,
      ])
      await expect(firstDown).not.toHaveAttribute('aria-busy', 'true')

      await expect(firstDown).toBeEnabled()
      await expect(firstDown).toBeFocused()
    })

    await test.step('a second step puts the contact last, its down arrow goes off and the focus moves to its up arrow', async () => {
      await page.keyboard.press('Enter')
      await expect(firstDown).toBeDisabled()
      await expect(firstUp).not.toHaveAttribute('aria-busy', 'true')

      await expect(firstUp).toBeFocused()
      await expect(adminAlphaLinks).toHaveText([
        secondLabel,
        thirdLabel,
        firstLabel,
      ])
      await expect(guestAlphaLinks).toHaveText([
        secondLabel,
        thirdLabel,
        firstLabel,
      ])
      await expect(guestTitles).toHaveText([betaTitle, alphaTitle])
      await expectNoReloads()
    })
  } finally {
    await adminDocument?.dispose().catch(() => undefined)
    await guestDocument?.dispose().catch(() => undefined)
    await guestContext.close()
  }
})
