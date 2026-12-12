import { expect, test as base } from '../test.js'
import {
  PAGE_READY,
  deliveryObject,
  expectPageReady,
  gotoPage,
  liesAbove,
  watchClientDocument,
  watchDeliveryFrames,
} from '../../../../../framework/frontend/e2e/index.js'
import { SIGNAL_TYPE_PAGE_RESPONSE } from '../../../../../framework/frontend/core/src/protocol/constants.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import {
  clearContact,
  setContactsIntroLine,
} from '../../../../../framework/frontend/scripts/contacts.mjs'
import {
  contactsFixtures,
  type ContactsFixtureScope,
} from '../../../../../framework/frontend/scripts/contactsFixtures.mjs'

// Public /contacts page: Site map navigation without a direct footer link,
// empty state, server-filtered draft privacy over WebSocket frames, ordered
// visible contacts, and live updates without reloading the document.

const test = base.extend<{ contacts: ContactsFixtureScope }>({
  contacts: contactsFixtures,
})

// Both tests share one live daemon and contacts tables; run in file order so
// the empty-page scenario and the live-updates scenario do not race over them.
test.describe.configure({ mode: 'default' })

const INITIAL_INTRO_LINE = 'Questions or ideas — reach out directly.'
const UPDATED_INTRO_LINE = 'Updated intro line for live visitors.'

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
