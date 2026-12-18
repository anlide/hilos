import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_CONTACT_ADD_ACTION,
  HILOS_CONTACTS_BLOCK_ADD_ACTION,
  HILOS_CONTACTS_BLOCK_DELETE_ACTION,
  HILOS_CONTACTS_BLOCK_MOVE_ACTION,
  HILOS_CONTACTS_CONTACT_DELETE_ACTION,
  HILOS_CONTACTS_CONTACT_MOVE_ACTION,
  HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
} from '@hilos/core/admin/contacts'
import {
  HILOS_VIEW_MODE_STRIP_TEXT_ID,
  hilosAdminAccess,
  hilosToasts,
  ingest,
} from '@hilos/core/base'
import { describe, expect, it } from 'vitest'

import { readTextWithoutAriaHidden } from '../../test/breadcrumb.js'
import {
  answerSection,
  blockRow,
  byId,
  contactRow,
  contactsContext,
  element,
  harness,
  SECTION_LEAD,
  typeInto,
  updateContact,
  type Answer,
} from './hilosContactsHarness.js'

/**
 * The block cards in document order.
 *
 * @param root The section's root element.
 */
function blockCards(root: HTMLElement): HTMLElement[] {
  return [
    ...root.querySelectorAll<HTMLElement>(
      'section[data-id^="contacts-admin-block-"]',
    ),
  ]
}

/**
 * The descriptive text shown alongside the contact link.
 *
 * @param row The contact row.
 */
function secondaryTexts(row: HTMLElement): string[] {
  const link = row.querySelector('a')
  return [...(link?.parentElement?.querySelectorAll('span') ?? [])].map(
    (span) => span.textContent?.trim() ?? '',
  )
}

const GENERAL = blockRow({
  id: 1,
  title: 'General',
  description: 'Direct lines for the team.',
  position: 1,
})
const PROJECT = blockRow({ id: 2, title: 'Project', position: 1 })
const EMPTY = blockRow({
  id: 3,
  title: 'Empty block',
  description: '',
  position: 2,
})
const SUPPORT = contactRow({
  id: 10,
  blockId: 1,
  label: 'Support',
  value: 'support@example.com',
  href: 'mailto:support@example.com',
  position: 1,
})
const PRIVATE_LINE = contactRow({
  id: 12,
  blockId: 1,
  type: 'phone',
  typeLabel: 'Phone',
  label: 'Private line',
  value: '+1 555 123 4567',
  icon: 'bi-telephone',
  href: 'tel:+15551234567',
  position: 1,
  visible: false,
})
const WEBSITE = contactRow({
  id: 11,
  blockId: 1,
  type: 'website',
  typeLabel: 'Website',
  label: '',
  value: 'https://example.com',
  icon: 'bi-globe',
  href: 'https://example.com',
  position: 2,
})
const REPOSITORY = contactRow({
  id: 20,
  blockId: 2,
  type: 'github',
  typeLabel: 'GitHub',
  value: 'hilos-dev/hilos',
  icon: 'bi-github',
  href: 'https://github.com/hilos-dev/hilos',
  position: 1,
})

/**
 * Check the full read surface of the sample section.
 *
 * @param root The section's root element.
 */
function expectSampleSection(root: HTMLElement): void {
  const intro = byId(root, 'contacts-admin-intro')
  expect(intro?.querySelector('h2')?.textContent?.trim()).toBe('Intro line')
  expect(byId(root, 'contacts-admin-intro-line')?.textContent?.trim()).toBe(
    'Questions or ideas — reach out directly.',
  )
  expect(byId(root, 'contacts-admin-intro-empty')).toBeNull()
  expect(byId(root, 'contacts-admin-empty')).toBeNull()
  const content = byId(root, 'contacts-admin-content')
  expect(content?.getAttribute('tabindex')).toBe('-1')
  expect(
    [...(content?.querySelectorAll('h2') ?? [])].map((heading) =>
      heading.textContent?.trim(),
    ),
  ).toEqual(['Intro line', 'Blocks'])

  // Blocks by (position, id): General (1, 1), Project (1, 2), Empty block (2).
  const blocks = blockCards(root)
  expect(blocks.map((block) => block.getAttribute('data-id'))).toEqual([
    'contacts-admin-block-1',
    'contacts-admin-block-2',
    'contacts-admin-block-3',
  ])
  expect(
    blocks.map((block) => block.querySelector('h3')?.textContent?.trim()),
  ).toEqual(['General', 'Project', 'Empty block'])
  expect(blocks[0]!.querySelector('p')?.textContent?.trim()).toBe(
    'Direct lines for the team.',
  )
  expect(blocks[1]!.querySelector('p')).toBeNull()
  expect(blocks[2]!.querySelector('ul')).toBeNull()
  expect(
    byId(blocks[2]!, 'contacts-admin-block-empty')?.textContent?.trim(),
  ).toBe('No contacts in this block yet.')

  // Contacts by (position, id): Support (1, 10), Private line (1, 12), Website (2).
  const rows = [
    ...blocks[0]!.querySelectorAll<HTMLElement>(
      'ul > li[data-id^="contacts-admin-contact-"]',
    ),
  ]
  expect(rows.map((row) => row.getAttribute('data-id'))).toEqual([
    'contacts-admin-contact-10',
    'contacts-admin-contact-12',
    'contacts-admin-contact-11',
  ])
  for (const row of rows) {
    expect(row.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    expect(row.querySelector('a')?.getAttribute('target')).toBeNull()
  }
  const [support, privateLine, website] = rows
  expect(support!.querySelector('a')?.textContent?.trim()).toBe('Support')
  expect(support!.querySelector('a')?.getAttribute('href')).toBe(
    'mailto:support@example.com',
  )
  expect(secondaryTexts(support!)).toEqual(['support@example.com', 'Email'])
  expect(byId(support!, 'contacts-admin-contact-hidden')).toBeNull()

  expect(privateLine!.querySelector('a')?.textContent?.trim()).toBe(
    'Private line',
  )
  expect(secondaryTexts(privateLine!)).toEqual(['+1 555 123 4567', 'Phone'])
  const badge = byId(privateLine!, 'contacts-admin-contact-hidden')
  expect(badge?.textContent?.trim()).toBe('Hidden')
  expect(badge?.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')

  expect(website!.querySelector('a')?.textContent?.trim()).toBe(
    'https://example.com',
  )
  expect(secondaryTexts(website!)).toEqual(['Website'])

  const repository = byId(blocks[1]!, 'contacts-admin-contact-20')
  expect(repository?.querySelector('a')?.textContent?.trim()).toBe(
    'hilos-dev/hilos',
  )
  expect(secondaryTexts(repository!)).toEqual(['GitHub'])
}

const SAMPLE: Answer = {
  introLine: 'Questions or ideas — reach out directly.',
  blocks: [EMPTY, PROJECT, GENERAL],
  contacts: [PRIVATE_LINE, SUPPORT, WEBSITE, REPOSITORY],
  contactTypes: [
    {
      key: 'email',
      label: 'Email',
      icon: 'bi-envelope',
      hint: 'Enter an email address.',
    },
    {
      key: 'phone',
      label: 'Phone',
      icon: 'bi-telephone',
      hint: 'Include the country calling code.',
    },
  ],
}

describe('HilosContactsPage (admin)', () => {
  it('shows a skeleton until the first server answer arrives', () => {
    const { root, answer } = harness()
    expect(byId(root, 'hilos-skeleton')).not.toBeNull()
    expect(byId(root, 'contacts-admin-content')).toBeNull()

    answer()
    expect(byId(root, 'hilos-skeleton')).toBeNull()
    expect(byId(root, 'contacts-admin-content')).not.toBeNull()
  })

  it('renders the section head with one h1, breadcrumb, and no tab row', () => {
    const { root, answer } = harness()
    answer()

    expect(
      [...root.querySelectorAll('h1')].map((heading) =>
        heading.textContent?.trim(),
      ),
    ).toEqual(['Contacts'])
    expect(byId(root, 'hilos-page-head-block')?.textContent).toContain(
      SECTION_LEAD,
    )
    const breadcrumb = root.querySelector('nav[aria-label="Breadcrumb"]')
    expect(
      [...(breadcrumb?.querySelectorAll('li') ?? [])].map((crumb) =>
        readTextWithoutAriaHidden(crumb),
      ),
    ).toEqual(['Hilos', 'Contacts'])
    expect(breadcrumb?.querySelector('a')?.textContent?.trim()).toBe('Hilos')
    expect(
      readTextWithoutAriaHidden(
        breadcrumb!.querySelector('[aria-current="page"]')!,
      ),
    ).toBe('Contacts')
    expect(byId(root, 'hilos-page-tabs')).toBeNull()
  })

  it('renders an empty section: no intro line and no blocks', () => {
    const { root, answer } = harness()
    answer()

    expect(byId(root, 'contacts-admin-intro-empty')?.textContent?.trim()).toBe(
      'No intro line set.',
    )
    expect(byId(root, 'contacts-admin-intro-line')).toBeNull()
    expect(byId(root, 'contacts-admin-empty')?.textContent?.trim()).toBe(
      'No contact blocks yet.',
    )
    expect(blockCards(root)).toHaveLength(0)
    expect(
      [
        ...(byId(root, 'contacts-admin-content')?.querySelectorAll('h2') ?? []),
      ].map((heading) => heading.textContent?.trim()),
    ).toEqual(['Intro line', 'Blocks'])
  })

  it('renders the intro line, ordered blocks, empty blocks, and visible and hidden contacts', () => {
    const { root, answer } = harness()
    answer(SAMPLE)

    expectSampleSection(root)
  })

  it('follows live changes of the intro line and of both lists', () => {
    const { root, scope, answer, fixture } = harness()
    answer(SAMPLE)

    ingest(scope, {
      data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: '' },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: [
            {
              itemKey: 4,
              slots: {
                [CONTACT_BLOCKS_SLOT]: blockRow({
                  id: 4,
                  title: 'Press',
                  position: 0,
                }),
              },
            },
          ],
          deleted: [3],
        },
        [HILOS_ADMIN_CONTACTS_LIST]: {
          items: [
            {
              itemKey: 12,
              slots: {
                [CONTACTS_SLOT]: { ...PRIVATE_LINE, blockId: 2, visible: true },
              },
            },
          ],
          deleted: [11],
        },
      },
    })
    fixture.detectChanges()

    expect(byId(root, 'contacts-admin-intro-line')).toBeNull()
    expect(byId(root, 'contacts-admin-intro-empty')?.textContent?.trim()).toBe(
      'No intro line set.',
    )
    const blocks = blockCards(root)
    expect(
      blocks.map((block) => block.querySelector('h3')?.textContent?.trim()),
    ).toEqual(['Press', 'General', 'Project'])
    expect(
      byId(blocks[0]!, 'contacts-admin-block-empty')?.textContent?.trim(),
    ).toBe('No contacts in this block yet.')
    expect(
      [...blocks[1]!.querySelectorAll('li')].map((row) =>
        row.getAttribute('data-id'),
      ),
    ).toEqual(['contacts-admin-contact-10'])
    const moved = byId(blocks[2]!, 'contacts-admin-contact-12')
    expect(moved?.querySelector('a')?.textContent?.trim()).toBe('Private line')
    expect(byId(moved!, 'contacts-admin-contact-hidden')).toBeNull()
  })

  it('reads the new context when the input changes and ignores the old one', () => {
    const { root, fixture, scope } = harness()
    answerSection(scope, { introLine: 'First project.' })
    fixture.detectChanges()

    const replacement = contactsContext()
    fixture.componentRef.setInput('context', replacement.context)
    fixture.detectChanges()
    expect(byId(root, 'hilos-skeleton')).not.toBeNull()

    answerSection(replacement.scope, { introLine: 'Second project.' })
    answerSection(scope, { introLine: 'Stale project.' })
    fixture.detectChanges()
    expect(byId(root, 'contacts-admin-intro-line')?.textContent?.trim()).toBe(
      'Second project.',
    )
  })

  it('shows a view-mode viewer the same section, hidden contacts included', () => {
    const { root, answer } = harness(true)
    expect(hilosAdminAccess.get()).toBe('view')
    answer(SAMPLE)

    expectSampleSection(root)
  })

  it('names the contact controls and lets viewers read the contact without writing', async () => {
    const h = harness(true)
    h.answer(SAMPLE)
    const add = element(h.root, 'contacts-admin-add-contact-1')
    const edit = element(h.root, 'contacts-admin-contact-edit-12')
    const remove = element(h.root, 'contacts-admin-contact-delete-12')
    const toggle = element<HTMLInputElement>(
      h.root,
      'contacts-admin-contact-visibility-12',
    )
    expect(add.getAttribute('aria-label')).toBe('Add contact to General')
    expect(edit.getAttribute('aria-label')).toBe('Edit contact Private line')
    expect(remove.getAttribute('aria-label')).toBe(
      'Delete contact Private line',
    )
    expect(remove.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    expect(toggle.getAttribute('role')).toBe('switch')
    expect(toggle.getAttribute('aria-label')).toBe(
      'Show on public page for Private line',
    )
    expect(toggle.disabled).toBe(true)
    expect(toggle.checked).toBe(false)
    expect(toggle.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    toggle.click()
    edit.click()
    await h.settle()

    const field = element<HTMLInputElement>(h.root, 'hilos-contact-modal-value')
    const save = element<HTMLButtonElement>(
      h.root,
      'hilos-contact-modal-submit',
    )
    expect(field.value).toBe(PRIVATE_LINE.value)
    expect(field.matches(':disabled')).toBe(false)
    expect(save.disabled).toBe(true)
    expect(save.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    typeInto(field, '+1 555 123 0000')
    field.form!.requestSubmit()
    expect(h.writes).toEqual([])
    expect(
      element(h.root, 'hilos-contact-modal-cancel').matches(':disabled'),
    ).toBe(false)
  })

  it('lets viewers open Add and Delete while both mutations stay disabled', async () => {
    const h = harness(true)
    h.answer(SAMPLE)
    element(h.root, 'contacts-admin-add-contact-1').click()
    await h.settle()
    const field = element<HTMLInputElement>(h.root, 'hilos-contact-modal-value')
    const save = element<HTMLButtonElement>(
      h.root,
      'hilos-contact-modal-submit',
    )
    typeInto(field, 'draft@example.com')
    h.fixture.detectChanges()
    expect(save.disabled).toBe(true)
    expect(save.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    field.form!.requestSubmit()
    element(h.root, 'hilos-contact-modal-cancel').click()
    await h.settle()
    element(h.root, 'modal-confirm-discard').click()
    await h.settle()

    element(h.root, 'contacts-admin-contact-delete-10').click()
    await h.settle()
    const confirm = element<HTMLButtonElement>(
      h.root,
      'hilos-contacts-contact-delete-confirm',
    )
    expect(
      element(
        h.root,
        'hilos-contacts-contact-delete-label',
      ).textContent?.trim(),
    ).toBe('Support')
    expect(confirm.disabled).toBe(true)
    expect(confirm.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    confirm.click()
    expect(h.writes).toEqual([])
  })

  it('keeps the contact form and its opener mounted through a reload', async () => {
    const h = harness()
    h.answer(SAMPLE)
    const opener = element(h.root, 'contacts-admin-add-contact-2')
    opener.focus()
    opener.click()
    await h.settle()
    const modal = element(h.root, 'modal')
    const field = element<HTMLInputElement>(modal, 'hilos-contact-modal-value')
    const select = element<HTMLSelectElement>(
      modal,
      'hilos-contact-modal-block',
    )
    typeInto(field, 'A draft')

    h.scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined)
    h.fixture.detectChanges()
    expect(element(h.root, 'modal')).toBe(modal)
    expect(field.value).toBe('A draft')
    expect(select.value).toBe(String(PROJECT.id))
    expect(
      element(modal, 'hilos-contact-modal-submit').matches(':disabled'),
    ).toBe(true)

    h.answer(SAMPLE)
    expect(element(h.root, 'modal')).toBe(modal)
    expect(element(h.root, 'contacts-admin-add-contact-2')).toBe(opener)
    expect(field.value).toBe('A draft')
    element(modal, 'hilos-contact-modal-cancel').click()
    await h.settle()
    element(h.root, 'modal-confirm-discard').click()
    await h.settle()
    expect(document.activeElement).toBe(opener)
  })

  it.each([undefined, 'The first project refused the contact.'])(
    'keeps the replacement contact form when the old action settles with %s',
    async (reason) => {
      const h = harness()
      h.answer(SAMPLE)
      element(h.root, 'contacts-admin-add-contact-1').click()
      await h.settle()
      const first = element<HTMLInputElement>(
        h.root,
        'hilos-contact-modal-value',
      )
      typeInto(first, 'first@example.com')
      first.form!.requestSubmit()
      expect(h.writes.map(({ action }) => action)).toEqual([
        HILOS_CONTACT_ADD_ACTION,
      ])

      const replacement = contactsContext()
      answerSection(replacement.scope, SAMPLE)
      h.fixture.componentRef.setInput('context', replacement.context)
      h.fixture.detectChanges()
      expect(byId(h.root, 'modal')).toBeNull()
      element(h.root, 'contacts-admin-add-contact-2').click()
      await h.settle()
      const modal = element(h.root, 'modal')
      const second = element<HTMLInputElement>(
        modal,
        'hilos-contact-modal-value',
      )
      expect(second.value).toBe('')
      typeInto(second, 'second@example.com')

      h.reply(reason)
      await h.settle()
      expect(element(h.root, 'modal')).toBe(modal)
      expect(second.value).toBe('second@example.com')
      expect(byId(modal, 'hilos-action-error')).toBeNull()
      // The old refusal still reaches the person, as a toast (HIL-2657).
      expect(
        hilosToasts.toasts
          .get()
          .map(({ message, severity }) => ({ message, severity })),
      ).toEqual(
        reason === undefined ? [] : [{ message: reason, severity: 'error' }],
      )
      second.form!.requestSubmit()
      expect(replacement.writes).toHaveLength(1)
      replacement.reply()
      await h.settle()
      expect(byId(h.root, 'modal')).toBeNull()
    },
  )

  it('keeps pending visibility and its refusal with the same contact after a move', async () => {
    const h = harness()
    h.answer(SAMPLE)
    const switchId = 'contacts-admin-contact-visibility-10'
    const toggle = element<HTMLInputElement>(h.root, switchId)
    toggle.click()
    toggle.click()
    h.fixture.detectChanges()
    const hide = {
      action: HILOS_CONTACTS_CONTACT_VISIBILITY_SET_ACTION,
      data: { id: SUPPORT.id, visible: false },
    }
    expect(h.writes).toEqual([expect.objectContaining(hide)])
    expect(toggle.checked).toBe(true)
    expect(toggle.getAttribute('aria-busy')).toBe('true')

    const moved = { ...SUPPORT, blockId: PROJECT.id }
    ingest(h.scope, {
      lists: {
        [HILOS_ADMIN_CONTACTS_LIST]: {
          cleared: true,
          items: [PRIVATE_LINE, WEBSITE, REPOSITORY, moved].map((row) => ({
            itemKey: row.id,
            slots: { [CONTACTS_SLOT]: { ...row } },
          })),
        },
      },
    })
    h.fixture.detectChanges()
    const block = element(h.root, 'contacts-admin-block-2')
    const row = element(block, 'contacts-admin-contact-10')
    const movedToggle = element<HTMLInputElement>(row, switchId)
    expect(toggle.isConnected).toBe(false)
    expect(movedToggle.disabled).toBe(true)
    expect(movedToggle.checked).toBe(true)

    h.reply('Public visibility could not be changed.')
    await h.settle()
    expect(movedToggle.disabled).toBe(false)
    expect(element(row, 'hilos-action-error').textContent).toContain(
      'Public visibility could not be changed.',
    )
    expect(
      byId(element(h.root, 'contacts-admin-block-1'), 'hilos-action-error'),
    ).toBeNull()
    movedToggle.click()
    expect(h.writes).toEqual([
      expect.objectContaining(hide),
      expect.objectContaining(hide),
    ])
    h.reply()
    await h.settle()
    expect(byId(row, 'hilos-action-error')).toBeNull()
    expect(movedToggle.checked).toBe(true)
    expect(hilosToasts.toasts.get()).toEqual([])
    updateContact(h.scope, { ...moved, visible: false })
    h.fixture.detectChanges()
    expect(movedToggle.checked).toBe(false)
    expect(byId(row, 'contacts-admin-contact-hidden')).not.toBeNull()
  })

  it('names the openers and lets a viewer read a block without saving', async () => {
    const h = harness(true)
    h.answer(SAMPLE)

    const edit = element<HTMLButtonElement>(
      h.root,
      'contacts-block-edit-open-1',
    )
    const remove = element(h.root, 'contacts-block-delete-open-1')
    expect(edit.getAttribute('aria-label')).toBe('Edit block General')
    expect(remove.getAttribute('aria-label')).toBe('Delete block General')
    expect(remove.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')

    edit.focus()
    edit.click()
    await h.settle()
    const title = element<HTMLInputElement>(h.root, 'contacts-block-edit-title')
    const save = element<HTMLButtonElement>(
      h.root,
      'contacts-block-edit-submit',
    )
    expect(document.activeElement).toBe(title)
    expect(title.value).toBe('General')
    expect(save.disabled).toBe(true)
    expect(save.getAttribute('aria-describedby')).toBe(
      HILOS_VIEW_MODE_STRIP_TEXT_ID,
    )
    typeInto(title, 'Changed by viewer')
    title.form!.requestSubmit()
    expect(h.writes).toEqual([])
    expect(
      element(h.root, 'contacts-block-edit-cancel').matches(':disabled'),
    ).toBe(false)
  })

  it('names the arrows and disables only the edges of each live sibling list', () => {
    const h = harness()
    h.answer(SAMPLE)

    const first = element<HTMLButtonElement>(
      h.root,
      'contacts-admin-block-move-up-1',
    )
    const last = element<HTMLButtonElement>(
      h.root,
      'contacts-admin-block-move-down-3',
    )
    const middle = element<HTMLButtonElement>(
      h.root,
      'contacts-admin-contact-move-up-11',
    )
    const alone = element<HTMLButtonElement>(
      h.root,
      'contacts-admin-contact-move-up-20',
    )
    expect(first.getAttribute('aria-label')).toBe('Move block General up')
    expect(first.querySelector('i')?.getAttribute('aria-hidden')).toBe('true')
    expect(middle.getAttribute('aria-label')).toBe(
      'Move contact https://example.com up',
    )
    expect(first.disabled).toBe(true)
    expect(last.disabled).toBe(true)
    expect(middle.disabled).toBe(false)
    expect(alone.disabled).toBe(true)
    first.click()
    last.click()
    alone.click()
    expect(h.writes).toEqual([])
  })

  it('describes the ordering lock in view mode', () => {
    const h = harness(true)
    h.answer(SAMPLE)
    const down = element<HTMLButtonElement>(
      h.root,
      'contacts-admin-block-move-down-1',
    )
    const up = element<HTMLButtonElement>(
      h.root,
      'contacts-admin-contact-move-up-11',
    )
    for (const arrow of [down, up]) {
      expect(arrow.disabled).toBe(true)
      expect(arrow.getAttribute('aria-describedby')).toBe(
        HILOS_VIEW_MODE_STRIP_TEXT_ID,
      )
      arrow.click()
    }
    expect(h.writes).toEqual([])
  })

  it.each(['reply', 'delta'])(
    'moves focus to the opposite block arrow with %s first',
    async (first) => {
      const h = harness()
      h.answer(SAMPLE)
      const up = element<HTMLButtonElement>(
        h.root,
        'contacts-admin-block-move-up-2',
      )
      const down = element<HTMLButtonElement>(
        h.root,
        'contacts-admin-block-move-down-2',
      )
      up.focus()
      up.click()
      down.click()
      h.fixture.detectChanges()
      expect(up.getAttribute('aria-busy')).toBe('true')
      expect(down.getAttribute('aria-disabled')).toBe('true')
      expect(h.writes).toEqual([
        expect.objectContaining({
          action: HILOS_CONTACTS_BLOCK_MOVE_ACTION,
          data: { id: PROJECT.id, direction: 'up' },
        }),
      ])

      if (first === 'reply') {
        h.reply(undefined, null)
        await h.settle()
        expect(document.activeElement).toBe(up)
      }
      h.answer({
        ...SAMPLE,
        blocks: [
          { ...GENERAL, position: 2 },
          PROJECT,
          { ...EMPTY, position: 3 },
        ],
      })
      expect(
        blockCards(h.root).map(
          (block) => block.querySelector('h3')?.textContent,
        ),
      ).toEqual(['Project', 'General', 'Empty block'])
      expect(up.disabled).toBe(true)
      expect(document.activeElement).toBe(down)
      if (first === 'delta') {
        h.reply(undefined, null)
        await h.settle()
      }
      expect(down.getAttribute('aria-busy')).toBeNull()
      expect(document.activeElement).toBe(down)
      expect(hilosToasts.toasts.get()).toEqual([])
    },
  )

  it('keeps focus on the pressed contact arrow while it is still available', async () => {
    const h = harness()
    h.answer(SAMPLE)
    const down = element<HTMLButtonElement>(
      h.root,
      'contacts-admin-contact-move-down-10',
    )
    down.focus()
    down.click()
    h.reply(undefined, null)
    await h.settle()
    updateContact(h.scope, { ...PRIVATE_LINE, position: 0 })
    h.fixture.detectChanges()

    expect(h.writes[0]).toMatchObject({
      action: HILOS_CONTACTS_CONTACT_MOVE_ACTION,
      data: { id: SUPPORT.id, direction: 'down' },
    })
    expect(down.disabled).toBe(false)
    expect(document.activeElement).toBe(down)
  })

  it('tracks a pending contact step by id when a live delta moves it to another block', async () => {
    const h = harness()
    h.answer(SAMPLE)
    const down = element<HTMLButtonElement>(
      h.root,
      'contacts-admin-contact-move-down-10',
    )
    down.focus()
    down.click()

    updateContact(h.scope, { ...SUPPORT, blockId: PROJECT.id, position: 2 })
    h.fixture.detectChanges()
    const movedUp = element<HTMLButtonElement>(
      element(h.root, 'contacts-admin-block-2'),
      'contacts-admin-contact-move-up-10',
    )
    expect(document.activeElement).toBe(movedUp)
    expect(movedUp.getAttribute('aria-busy')).toBe('true')
    movedUp.click()
    expect(h.writes).toHaveLength(1)
    h.reply(undefined, null)
    await h.settle()
    expect(movedUp.getAttribute('aria-busy')).toBeNull()
    expect(document.activeElement).toBe(movedUp)
  })

  it('reports a refused move and allows retry without stealing focus after the delta', async () => {
    const h = harness()
    h.answer(SAMPLE)
    const up = element<HTMLButtonElement>(
      h.root,
      'contacts-admin-block-move-up-2',
    )
    up.focus()
    up.click()
    h.reply('This block could not be moved.')
    await h.settle()
    expect(hilosToasts.toasts.get()).toEqual([
      expect.objectContaining({
        severity: 'error',
        message: 'This block could not be moved.',
      }),
    ])
    expect(document.activeElement).toBe(up)

    up.click()
    expect(h.writes).toHaveLength(2)
    const intro = element(h.root, 'contacts-intro-line-edit-open')
    intro.focus()
    h.answer({
      ...SAMPLE,
      blocks: [{ ...GENERAL, position: 2 }, PROJECT, { ...EMPTY, position: 3 }],
    })
    h.reply(undefined, null)
    await h.settle()
    expect(up.disabled).toBe(true)
    expect(document.activeElement).toBe(intro)
  })

  it('keeps a late move refusal in the context that sent it', async () => {
    const h = harness()
    h.answer(SAMPLE)
    const moveId = 'contacts-admin-block-move-up-2'
    element(h.root, moveId).click()
    expect(h.writes[0]).toMatchObject({
      action: HILOS_CONTACTS_BLOCK_MOVE_ACTION,
      data: { id: PROJECT.id, direction: 'up' },
    })

    const replacement = contactsContext()
    answerSection(replacement.scope, SAMPLE)
    h.fixture.componentRef.setInput('context', replacement.context)
    h.fixture.detectChanges()
    const up = element<HTMLButtonElement>(h.root, moveId)
    up.focus()
    up.click()
    h.fixture.detectChanges()
    expect(replacement.writes).toHaveLength(1)

    h.reply('This block could not be moved.')
    await h.settle()
    expect(hilosToasts.toasts.get()).toEqual([])
    expect(up.getAttribute('aria-busy')).toBe('true')
    expect(document.activeElement).toBe(up)

    replacement.reply(undefined, null)
    await h.settle()
    expect(up.getAttribute('aria-busy')).toBeNull()
    expect(hilosToasts.toasts.get()).toEqual([])
  })

  it('keeps the intro dialog and its opener through temporary loading', async () => {
    const h = harness()
    h.answer(SAMPLE)
    const opener = element(h.root, 'contacts-intro-line-edit-open')
    opener.focus()
    opener.click()
    await h.settle()
    const modal = element(h.root, 'modal')
    const input = element<HTMLInputElement>(
      modal,
      'contacts-intro-line-edit-input',
    )
    typeInto(input, 'A draft')

    h.scope.data.set(HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY, undefined)
    h.fixture.detectChanges()
    expect(byId(h.root, 'hilos-skeleton')).not.toBeNull()
    expect(element(h.root, 'modal')).toBe(modal)
    expect(input.value).toBe('A draft')
    expect(
      element(modal, 'contacts-intro-line-edit-submit').matches(':disabled'),
    ).toBe(true)

    h.answer(SAMPLE)
    expect(element(h.root, 'modal')).toBe(modal)
    expect(element(h.root, 'contacts-intro-line-edit-open')).toBe(opener)
    expect(input.value).toBe('A draft')
    element(modal, 'contacts-intro-line-edit-cancel').click()
    await h.settle()
    element(h.root, 'modal-confirm-discard').click()
    await h.settle()
    expect(document.activeElement).toBe(opener)
  })

  it('holds a pending form through repeat submit and close attempts, then allows a retry', async () => {
    const h = harness()
    h.answer()
    element(h.root, 'contacts-admin-block-add-open').click()
    await h.settle()
    const dialog = element(h.root, 'modal')
    const title = element<HTMLInputElement>(
      dialog,
      'contacts-admin-block-add-title',
    )
    const save = element<HTMLButtonElement>(
      dialog,
      'contacts-admin-block-add-submit',
    )
    const cancel = element<HTMLButtonElement>(
      dialog,
      'contacts-admin-block-add-cancel',
    )
    const close = element<HTMLButtonElement>(dialog, 'modal-close')
    typeInto(title, 'New block')
    h.fixture.detectChanges()
    save.click()
    title.form!.dispatchEvent(
      new Event('submit', { bubbles: true, cancelable: true }),
    )
    h.fixture.detectChanges()

    expect(h.writes.map(({ action }) => action)).toEqual([
      HILOS_CONTACTS_BLOCK_ADD_ACTION,
    ])
    expect(save.getAttribute('aria-busy')).toBe('true')
    expect(cancel.disabled).toBe(true)
    expect(close.disabled).toBe(true)
    expect(title.matches(':disabled')).toBe(true)
    dialog.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }),
    )
    dialog.click()
    save.click()
    h.fixture.detectChanges()
    expect(byId(h.root, 'modal')).toBe(dialog)
    expect(h.root.querySelector('[role="alertdialog"]')).toBeNull()
    expect(h.writes).toHaveLength(1)

    h.reply('This block title is already in use.')
    await h.settle()
    expect(element(dialog, 'hilos-action-error').textContent).toContain(
      'This block title is already in use.',
    )
    expect(title.value).toBe('New block')
    expect(cancel.disabled).toBe(false)
    save.click()
    expect(h.writes).toHaveLength(2)
    h.reply()
    await h.settle()
    expect(byId(h.root, 'modal')).toBeNull()
    expect(blockCards(h.root)).toHaveLength(0)
    h.answer({ blocks: [blockRow({ id: 5, title: 'New block' })] })
    expect(blockCards(h.root)[0]?.textContent).toContain('New block')
  })

  it.each([undefined, 'The first project refused the write.'])(
    'keeps the new context isolated when the old request settles with %s',
    async (reason) => {
      const h = harness()
      h.answer()
      element(h.root, 'contacts-admin-block-add-open').click()
      await h.settle()
      const first = element<HTMLInputElement>(
        h.root,
        'contacts-admin-block-add-title',
      )
      typeInto(first, 'First draft')
      first.form!.requestSubmit()
      expect(h.writes).toHaveLength(1)

      const replacement = contactsContext()
      answerSection(replacement.scope)
      h.fixture.componentRef.setInput('context', replacement.context)
      h.fixture.detectChanges()
      expect(byId(h.root, 'modal')).toBeNull()
      element(h.root, 'contacts-admin-block-add-open').click()
      await h.settle()
      const second = element<HTMLInputElement>(
        h.root,
        'contacts-admin-block-add-title',
      )
      expect(second.value).toBe('')
      typeInto(second, 'Second draft')

      h.reply(reason)
      await h.settle()
      expect(byId(h.root, 'modal')).not.toBeNull()
      expect(second.value).toBe('Second draft')
      expect(byId(h.root, 'hilos-action-error')).toBeNull()
      // The old refusal still reaches the person, as a toast (HIL-2657).
      expect(
        hilosToasts.toasts
          .get()
          .map(({ message, severity }) => ({ message, severity })),
      ).toEqual(
        reason === undefined ? [] : [{ message: reason, severity: 'error' }],
      )
      second.form!.requestSubmit()
      expect(replacement.writes).toHaveLength(1)
      replacement.reply()
      await h.settle()
      expect(byId(h.root, 'modal')).toBeNull()
    },
  )

  it.each(['delta first', 'acknowledgment first'])(
    'returns focus to the section after deletion with %s',
    async (order) => {
      const h = harness()
      h.answer(SAMPLE)
      const opener = element(h.root, 'contacts-block-delete-open-1')
      opener.focus()
      opener.click()
      await h.settle()
      element(h.root, 'contacts-block-delete-confirm').click()
      expect(h.writes.map(({ action }) => action)).toEqual([
        HILOS_CONTACTS_BLOCK_DELETE_ACTION,
      ])

      const deleteDelta = () => {
        ingest(h.scope, {
          lists: {
            [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [GENERAL.id] },
          },
        })
        h.fixture.detectChanges()
        expect(opener.isConnected).toBe(false)
      }

      if (order === 'delta first') {
        deleteDelta()
        expect(element(h.root, 'modal').contains(document.activeElement)).toBe(
          true,
        )
      }
      h.reply()
      await h.settle()
      expect(byId(h.root, 'modal')).toBeNull()
      if (order === 'acknowledgment first') {
        expect(document.activeElement).toBe(opener)
        deleteDelta()
      }
      expect(document.activeElement).toBe(
        byId(h.root, 'contacts-admin-content'),
      )
    },
  )

  it.each(['delta first', 'acknowledgment first'])(
    'returns focus to the section after deleting a contact with %s',
    async (order) => {
      const h = harness()
      h.answer(SAMPLE)
      const opener = element(h.root, 'contacts-admin-contact-delete-10')
      opener.focus()
      opener.click()
      await h.settle()
      element(h.root, 'hilos-contacts-contact-delete-confirm').click()
      expect(h.writes).toEqual([
        expect.objectContaining({
          action: HILOS_CONTACTS_CONTACT_DELETE_ACTION,
          data: { id: SUPPORT.id },
        }),
      ])

      const deleteDelta = () => {
        ingest(h.scope, {
          lists: { [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [SUPPORT.id] } },
        })
        h.fixture.detectChanges()
        expect(opener.isConnected).toBe(false)
      }

      if (order === 'delta first') {
        deleteDelta()
        expect(element(h.root, 'modal').contains(document.activeElement)).toBe(
          true,
        )
      }
      h.reply()
      await h.settle()
      expect(byId(h.root, 'modal')).toBeNull()
      if (order === 'acknowledgment first') {
        expect(document.activeElement).toBe(opener)
        deleteDelta()
      }
      expect(document.activeElement).toBe(
        element(h.root, 'contacts-admin-content'),
      )
    },
  )
})
