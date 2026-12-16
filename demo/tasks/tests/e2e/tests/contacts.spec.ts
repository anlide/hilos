import { expect, test as base } from '../test.js'
import {
  PAGE_READY,
  deliveryObject,
  expectPageReady,
  gotoPage,
  grantAdminToSelf,
  liesAbove,
  watchClientDocument,
  watchDeliveryFrames,
} from '../../../../../framework/frontend/e2e/index.js'
import { SIGNAL_TYPE_PAGE_RESPONSE } from '../../../../../framework/frontend/core/src/protocol/constants.js'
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

const test = base.extend<{ contacts: ContactsFixtureScope }>({
  contacts: contactsFixtures,
})

// Both tests share one live daemon and the contacts tables; run in file order
// so the public and admin scenarios do not race over them.
test.describe.configure({ mode: 'default' })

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
