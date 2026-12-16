import { expect, test as base } from '../test.js'

import {
  PAGE_READY,
  createTestAdmin,
  expectPageReady,
  gotoPage,
  liesAbove,
  watchClientDocument,
} from '../../../../../framework/frontend/e2e/index.js'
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

// The Contacts feature on Angular: the public /contacts page and the
// /hilos/contacts section reached without a reload, fed by their live lists
// and the intro line over the real socket. The frames themselves are proven
// once in chat (Vue), and block order is held by the core unit tests, so this
// file checks neither.

const test = base.extend<{ contacts: ContactsFixtureScope }>({
  contacts: contactsFixtures,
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
