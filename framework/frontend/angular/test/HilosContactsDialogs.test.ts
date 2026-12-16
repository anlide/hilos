import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
  HILOS_ADMIN_CONTACT_BLOCKS_LIST,
  HILOS_ADMIN_CONTACT_TYPES_KEY,
  HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY,
  HILOS_ADMIN_CONTACTS_LIST,
  HILOS_CONTACT_ADD_ACTION,
  HILOS_CONTACTS_BLOCK_ADD_ACTION,
  HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
  HILOS_CONTACTS_CONTACT_DELETE_ACTION,
  HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
  HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION,
} from '@hilos/core/admin/contacts'
import { ingest } from '@hilos/core/base'
import { describe, expect, it } from 'vitest'

import {
  blockRow,
  byId,
  contactRow,
  element,
  harness,
  typeInto,
  updateContact,
} from './hilosContactsHarness.js'

const block = blockRow({
  id: 1,
  title: 'Help desk',
  description: 'Talk to our team.',
})
const intro = 'Ask us a question.'
const visible = contactRow({ id: 1, blockId: block.id })
const hidden = contactRow({ id: 2, blockId: block.id, visible: false })
const otherBlock = blockRow({ id: 2, title: 'Press desk' })
const contact = contactRow({
  id: 3,
  blockId: block.id,
  label: 'Help',
  value: 'help@example.com',
  href: 'mailto:help@example.com',
})
const phone = {
  key: 'phone',
  label: 'Phone',
  icon: 'bi-telephone',
  hint: 'Include the country calling code.',
}
const email = {
  key: 'email',
  label: 'Email',
  icon: 'bi-envelope',
  hint: 'Enter an email address.',
}

type ContactsHarness = ReturnType<typeof harness>

function updateBlock(h: ContactsHarness, changes: Partial<typeof block>): void {
  ingest(h.scope, {
    lists: {
      [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
        items: [
          {
            itemKey: block.id,
            slots: { [CONTACT_BLOCKS_SLOT]: { ...block, ...changes } },
          },
        ],
      },
    },
  })
  h.fixture.detectChanges()
}

function updateIntro(h: ContactsHarness, introLine: string): void {
  ingest(h.scope, {
    data: { [HILOS_ADMIN_CONTACTS_INTRO_LINE_KEY]: introLine },
  })
  h.fixture.detectChanges()
}

function removeBlock(h: ContactsHarness): void {
  ingest(h.scope, {
    lists: { [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [block.id] } },
  })
  h.fixture.detectChanges()
}

function pressKey(node: HTMLElement, key: string): void {
  node.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }))
}

function choose(select: HTMLSelectElement, value: string): void {
  select.value = value
  select.dispatchEvent(new Event('change', { bubbles: true }))
}

describe('Angular Contacts dialogs', () => {
  it('creates a block from empty single-line fields and sends a null description', async () => {
    const h = harness()
    h.answer()
    const opener = element(h.root, 'contacts-admin-block-add-open')
    opener.focus()
    opener.click()
    await h.settle()

    const title = element<HTMLInputElement>(
      h.root,
      'contacts-admin-block-add-title',
    )
    const description = element<HTMLInputElement>(
      h.root,
      'contacts-admin-block-add-description',
    )
    const save = element<HTMLButtonElement>(
      h.root,
      'contacts-admin-block-add-submit',
    )
    expect(document.activeElement).toBe(title)
    expect(title.labels?.[0]?.textContent?.trim()).toBe('Title')
    expect(description.labels?.[0]?.textContent?.trim()).toBe('Description')
    expect(title.type).toBe('text')
    expect(description.type).toBe('text')
    expect(title.value).toBe('')
    expect(description.value).toBe('')
    expect(save.disabled).toBe(true)
    typeInto(title, '   ')
    h.fixture.detectChanges()
    expect(save.disabled).toBe(true)
    title.form!.requestSubmit()
    expect(h.writes).toEqual([])

    typeInto(title, 'Press contacts')
    h.fixture.detectChanges()
    expect(save.disabled).toBe(false)
    title.form!.requestSubmit()
    expect(h.writes).toEqual([
      expect.objectContaining({
        action: HILOS_CONTACTS_BLOCK_ADD_ACTION,
        data: { title: 'Press contacts', description: null },
      }),
    ])
    h.reply()
    await h.settle()
    expect(byId(h.root, 'modal')).toBeNull()
    expect(document.activeElement).toBe(opener)
  })

  it('asks before discarding a changed block and returns to the same draft on Keep editing', async () => {
    const h = harness()
    h.answer({ blocks: [block] })
    const opener = element(h.root, 'contacts-block-edit-open-1')
    opener.focus()
    opener.click()
    await h.settle()

    const title = element<HTMLInputElement>(h.root, 'contacts-block-edit-title')
    const description = element<HTMLInputElement>(
      h.root,
      'contacts-block-edit-description',
    )
    const save = element<HTMLButtonElement>(
      h.root,
      'contacts-block-edit-submit',
    )
    expect(title.value).toBe(block.title)
    expect(description.value).toBe(block.description)
    expect(save.disabled).toBe(true)
    title.form!.requestSubmit()
    expect(h.writes).toEqual([])

    typeInto(title, 'My title')
    h.fixture.detectChanges()
    pressKey(title, 'Escape')
    await h.settle()
    const discard = h.root.querySelector('[role="alertdialog"]')
    expect(discard?.textContent).toContain('Discard changes?')
    expect(document.activeElement).toBe(discard)
    element(h.root, 'modal-confirm-cancel').click()
    await h.settle()
    expect(title.value).toBe('My title')
    expect(document.activeElement).toBe(title)

    element(h.root, 'contacts-block-edit-cancel').click()
    await h.settle()
    element(h.root, 'modal-confirm-discard').click()
    await h.settle()
    expect(byId(h.root, 'modal')).toBeNull()
    expect(document.activeElement).toBe(opener)
    expect(h.writes).toEqual([])
  })

  it('merges block fields separately and sends the accepted live baseline with the draft', async () => {
    const h = harness()
    h.answer({ blocks: [block] })
    element(h.root, 'contacts-block-edit-open-1').click()
    await h.settle()

    const title = element<HTMLInputElement>(h.root, 'contacts-block-edit-title')
    const description = element<HTMLInputElement>(
      h.root,
      'contacts-block-edit-description',
    )
    const save = element<HTMLButtonElement>(
      h.root,
      'contacts-block-edit-submit',
    )
    typeInto(title, 'My title')
    updateBlock(h, { description: 'A new description' })
    expect(title.value).toBe('My title')
    expect(description.value).toBe('A new description')
    expect(save.disabled).toBe(false)

    updateBlock(h, {
      title: 'Their first title',
      description: 'A new description',
    })
    expect(save.disabled).toBe(true)
    expect(element(h.root, 'contacts-block-edit-notice').textContent).toContain(
      'Title changed elsewhere to "Their first title".',
    )
    title.form!.requestSubmit()
    expect(h.writes).toEqual([])
    element(h.root, 'conflict-accept-theirs').click()
    h.fixture.detectChanges()
    expect(title.value).toBe('Their first title')
    expect(save.disabled).toBe(true)

    typeInto(title, 'My final title')
    typeInto(description, '')
    updateBlock(h, {
      title: 'Their final title',
      description: 'A new description',
    })
    element(h.root, 'conflict-accept-mine').click()
    h.fixture.detectChanges()
    expect(title.value).toBe('My final title')
    expect(description.value).toBe('')
    save.click()
    expect(h.writes).toEqual([
      expect.objectContaining({
        action: HILOS_CONTACTS_BLOCK_UPDATE_ACTION,
        data: {
          id: block.id,
          title: 'My final title',
          description: null,
          expectedTitle: 'Their final title',
          expectedDescription: 'A new description',
        },
      }),
    ])
    h.reply()
    await h.settle()
    expect(byId(h.root, 'modal')).toBeNull()
  })

  it('keeps the removed block draft available for copying with saving disabled', async () => {
    const h = harness()
    h.answer({ blocks: [block] })
    element(h.root, 'contacts-block-edit-open-1').click()
    await h.settle()
    const title = element<HTMLInputElement>(h.root, 'contacts-block-edit-title')
    typeInto(title, 'Keep these words')
    removeBlock(h)

    const save = element<HTMLButtonElement>(
      h.root,
      'contacts-block-edit-submit',
    )
    expect(save.textContent?.trim()).toBe('Deleted')
    expect(save.disabled).toBe(true)
    expect(title.value).toBe('Keep these words')
    expect(title.matches(':disabled')).toBe(false)
    expect(byId(h.root, 'conflict-choices')).toBeNull()
    title.form!.requestSubmit()
    expect(h.writes).toEqual([])
    expect(byId(h.root, 'modal')).not.toBeNull()
  })

  it.each(['Cancel', 'Close', 'Escape', 'backdrop'])(
    'cancels a delete with %s and leaves the block intact',
    async (dismissal) => {
      const h = harness()
      h.answer({ blocks: [block], contacts: [visible, hidden] })
      const opener = element(h.root, 'contacts-block-delete-open-1')
      opener.focus()
      opener.click()
      await h.settle()

      const dialog = element(h.root, 'modal')
      expect(document.activeElement).toBe(dialog)
      expect(dialog.getAttribute('aria-label')).toBe('Delete block')
      expect(
        element(dialog, 'contacts-block-delete-summary').textContent?.trim(),
      ).toBe('Block "Help desk" and its 2 contacts will be deleted.')
      pressKey(dialog, 'Enter')
      expect(h.writes).toEqual([])

      if (dismissal === 'Cancel')
        element(dialog, 'contacts-block-delete-cancel').click()
      if (dismissal === 'Close') element(dialog, 'modal-close').click()
      if (dismissal === 'Escape') pressKey(dialog, 'Escape')
      if (dismissal === 'backdrop') dialog.click()
      await h.settle()
      expect(byId(h.root, 'modal')).toBeNull()
      expect(document.activeElement).toBe(opener)
      expect(h.writes).toEqual([])
      expect(byId(h.root, 'contacts-admin-block-1')).not.toBeNull()
    },
  )

  it.each(['title change', 'contact count change', 'block removal'])(
    'invalidates the delete confirmation after a %s',
    async (change) => {
      const h = harness()
      h.answer({ blocks: [block], contacts: [visible] })
      element(h.root, 'contacts-block-delete-open-1').click()
      await h.settle()
      const confirm = element<HTMLButtonElement>(
        h.root,
        'contacts-block-delete-confirm',
      )
      expect(confirm.disabled).toBe(false)
      if (change === 'title change') updateBlock(h, { title: 'Changed name' })
      if (change === 'block removal') removeBlock(h)
      if (change === 'contact count change') {
        ingest(h.scope, {
          lists: {
            [HILOS_ADMIN_CONTACTS_LIST]: {
              items: [
                {
                  itemKey: hidden.id,
                  slots: { [CONTACTS_SLOT]: { ...hidden } },
                },
              ],
            },
          },
        })
        h.fixture.detectChanges()
      }

      expect(confirm.disabled).toBe(true)
      confirm.click()
      expect(h.writes).toEqual([])
      expect(
        element(h.root, 'contacts-block-delete-notice').textContent,
      ).toContain(
        change === 'block removal' ? 'no longer exists' : 'confirm again',
      )
    },
  )

  it('edits the live single-line intro and can clear it after resolving a conflict', async () => {
    const h = harness()
    h.answer()
    const opener = element(h.root, 'contacts-intro-line-edit-open')
    expect(opener.getAttribute('aria-label')).toBe('Edit intro line')
    updateIntro(h, intro)
    opener.click()
    await h.settle()
    const field = element<HTMLInputElement>(
      h.root,
      'contacts-intro-line-edit-input',
    )
    const save = element<HTMLButtonElement>(
      h.root,
      'contacts-intro-line-edit-submit',
    )
    expect(field.type).toBe('text')
    expect(field.value).toBe(intro)

    updateIntro(h, 'Ask us about the project.')
    expect(field.value).toBe('Ask us about the project.')
    expect(save.disabled).toBe(true)
    typeInto(field, 'My draft')
    updateIntro(h, 'Their first line')
    expect(save.disabled).toBe(true)
    element(h.root, 'conflict-accept-theirs').click()
    h.fixture.detectChanges()
    expect(field.value).toBe('Their first line')

    typeInto(field, '')
    updateIntro(h, 'Their final line')
    expect(save.disabled).toBe(true)
    field.form!.requestSubmit()
    expect(h.writes).toEqual([])
    element(h.root, 'conflict-accept-mine').click()
    h.fixture.detectChanges()
    expect(field.value).toBe('')
    field.form!.requestSubmit()
    expect(h.writes).toEqual([
      expect.objectContaining({
        action: HILOS_CONTACTS_INTRO_LINE_UPDATE_ACTION,
        data: { introLine: '', expectedIntroLine: 'Their final line' },
      }),
    ])
    h.reply()
    await h.settle()
    expect(byId(h.root, 'modal')).toBeNull()
    expect(byId(h.root, 'contacts-admin-intro-line')?.textContent?.trim()).toBe(
      'Their final line',
    )
    updateIntro(h, '')
    expect(byId(h.root, 'contacts-admin-intro-line')).toBeNull()
    expect(byId(h.root, 'contacts-admin-intro-empty')).not.toBeNull()
  })

  it('uses the opening block and first type, then retries a server refusal from the draft', async () => {
    const h = harness()
    h.answer({ blocks: [block, otherBlock], contactTypes: [phone, email] })
    element(h.root, 'contacts-admin-add-contact-2').click()
    await h.settle()
    const modal = element(h.root, 'modal')
    const type = element<HTMLSelectElement>(modal, 'hilos-contact-modal-type')
    const owner = element<HTMLSelectElement>(modal, 'hilos-contact-modal-block')
    const value = element<HTMLInputElement>(modal, 'hilos-contact-modal-value')
    const label = element<HTMLInputElement>(modal, 'hilos-contact-modal-label')
    const save = element<HTMLButtonElement>(modal, 'hilos-contact-modal-submit')
    expect(modal.getAttribute('aria-label')).toBe('Add contact')
    expect(document.activeElement).toBe(type)
    expect(
      [type, value, label, owner].map((field) =>
        field.labels?.[0]?.textContent?.trim(),
      ),
    ).toEqual(['Type', 'Value', 'Label', 'Block'])
    expect(type.value).toBe(phone.key)
    expect(owner.value).toBe(String(otherBlock.id))
    expect(label.value).toBe('')
    expect(
      element(modal, 'hilos-contact-modal-value-hint').textContent?.trim(),
    ).toBe(phone.hint)
    expect(
      element(modal, 'hilos-contact-modal-value-icon').getAttribute(
        'aria-hidden',
      ),
    ).toBe('true')

    typeInto(value, '   ')
    h.fixture.detectChanges()
    expect(save.disabled).toBe(true)
    value.form!.requestSubmit()
    expect(h.writes).toEqual([])

    choose(type, email.key)
    typeInto(value, 'missing-at-sign')
    h.fixture.detectChanges()
    expect(
      element(modal, 'hilos-contact-modal-value-hint').textContent?.trim(),
    ).toBe(email.hint)
    expect(value.getAttribute('aria-describedby')).toBe(
      'hilos-contact-modal-value-hint',
    )
    expect(save.disabled).toBe(false)
    value.form!.requestSubmit()
    value.form!.requestSubmit()
    h.fixture.detectChanges()
    expect(h.writes).toEqual([
      expect.objectContaining({
        action: HILOS_CONTACT_ADD_ACTION,
        data: {
          blockId: otherBlock.id,
          type: email.key,
          label: null,
          value: 'missing-at-sign',
        },
      }),
    ])
    expect(save.getAttribute('aria-busy')).toBe('true')
    expect(
      element(modal, 'hilos-contact-modal-cancel').matches(':disabled'),
    ).toBe(true)
    expect(element(modal, 'modal-close').matches(':disabled')).toBe(true)
    pressKey(modal, 'Escape')
    modal.click()
    h.fixture.detectChanges()
    expect(element(h.root, 'modal')).toBe(modal)
    expect(byId(h.root, 'modal-confirm')).toBeNull()

    h.reply('Enter a valid email address.')
    await h.settle()
    expect(element(modal, 'hilos-action-error').textContent).toContain(
      'Enter a valid email address.',
    )
    expect(value.value).toBe('missing-at-sign')
    expect(type.value).toBe(email.key)
    expect(owner.value).toBe(String(otherBlock.id))
    typeInto(value, 'press@example.com')
    h.fixture.detectChanges()
    save.click()
    expect(h.writes.at(-1)).toMatchObject({
      action: HILOS_CONTACT_ADD_ACTION,
      data: {
        blockId: otherBlock.id,
        type: email.key,
        label: null,
        value: 'press@example.com',
      },
    })
    h.reply()
    await h.settle()
    expect(byId(h.root, 'modal')).toBeNull()
    expect(byId(h.root, 'contacts-admin-contact-3')).toBeNull()
    updateContact(h.scope, {
      ...contact,
      blockId: otherBlock.id,
      value: 'press@example.com',
    })
    h.fixture.detectChanges()
    expect(
      byId(
        element(h.root, 'contacts-admin-block-2'),
        'contacts-admin-contact-3',
      ),
    ).not.toBeNull()
  })

  it('keeps the selected type and block when their options arrive after the form', async () => {
    const h = harness()
    h.answer({ blocks: [block, otherBlock], contacts: [contact] })
    element(h.root, 'contacts-admin-contact-edit-3').click()
    await h.settle()
    const modal = element(h.root, 'modal')
    const type = element<HTMLSelectElement>(modal, 'hilos-contact-modal-type')
    const owner = element<HTMLSelectElement>(modal, 'hilos-contact-modal-block')
    const value = element<HTMLInputElement>(modal, 'hilos-contact-modal-value')
    const save = element<HTMLButtonElement>(modal, 'hilos-contact-modal-submit')
    expect(modal.getAttribute('aria-label')).toBe('Edit contact')
    expect(type.selectedOptions[0]?.disabled).toBe(true)
    expect(type.value).toBe(email.key)
    expect(owner.value).toBe(String(block.id))
    expect(value.value).toBe(contact.value)
    expect(
      element<HTMLInputElement>(modal, 'hilos-contact-modal-label').value,
    ).toBe(contact.label)
    expect(save.disabled).toBe(true)
    value.form!.requestSubmit()
    expect(h.writes).toEqual([])

    choose(owner, String(otherBlock.id))
    typeInto(value, 'draft@example.com')
    ingest(h.scope, {
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: { deleted: [otherBlock.id] },
      },
    })
    h.fixture.detectChanges()
    expect(owner.selectedOptions[0]).toBe(
      element(modal, 'hilos-contact-modal-deleted-block'),
    )
    expect(owner.value).toBe(String(otherBlock.id))
    expect(value.value).toBe('draft@example.com')
    expect(save.disabled).toBe(true)

    ingest(h.scope, {
      data: { [HILOS_ADMIN_CONTACT_TYPES_KEY]: [phone, email] },
      lists: {
        [HILOS_ADMIN_CONTACT_BLOCKS_LIST]: {
          items: [
            {
              itemKey: otherBlock.id,
              slots: { [CONTACT_BLOCKS_SLOT]: { ...otherBlock } },
            },
          ],
        },
      },
    })
    h.fixture.detectChanges()
    expect(type.selectedOptions[0]?.textContent?.trim()).toBe(email.label)
    expect(type.value).toBe(email.key)
    expect(owner.selectedOptions[0]?.textContent?.trim()).toBe(otherBlock.title)
    expect(owner.value).toBe(String(otherBlock.id))
    expect(value.value).toBe('draft@example.com')
    expect(save.disabled).toBe(false)
    save.click()
    expect(h.writes).toEqual([
      expect.objectContaining({
        action: HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
        data: {
          id: contact.id,
          blockId: otherBlock.id,
          type: email.key,
          label: contact.label,
          value: 'draft@example.com',
          expectedBlockId: block.id,
          expectedType: contact.type,
          expectedLabel: contact.label,
          expectedValue: contact.value,
        },
      }),
    ])
    h.reply()
    await h.settle()
    expect(byId(h.root, 'modal')).toBeNull()
    expect(
      byId(
        element(h.root, 'contacts-admin-block-2'),
        'contacts-admin-contact-3',
      ),
    ).toBeNull()
    updateContact(h.scope, {
      ...contact,
      blockId: otherBlock.id,
      value: 'draft@example.com',
    })
    h.fixture.detectChanges()
    const destination = element(h.root, 'contacts-admin-block-2')
    expect(
      element(destination, 'contacts-admin-contact-3')
        .querySelector('a')
        ?.textContent?.trim(),
    ).toBe(contact.label)
    expect(
      byId(
        element(h.root, 'contacts-admin-block-1'),
        'contacts-admin-contact-3',
      ),
    ).toBeNull()
  })

  it('keeps the chosen destination when a live snapshot reorders the blocks', async () => {
    const h = harness()
    const lastBlock = blockRow({ id: 3, title: 'Billing desk' })
    const answer = { contacts: [contact], contactTypes: [email] }
    h.answer({ ...answer, blocks: [block, otherBlock, lastBlock] })
    element(h.root, 'contacts-admin-contact-edit-3').click()
    await h.settle()
    const modal = element(h.root, 'modal')
    const owner = element<HTMLSelectElement>(modal, 'hilos-contact-modal-block')
    const save = element<HTMLButtonElement>(modal, 'hilos-contact-modal-submit')
    choose(owner, String(lastBlock.id))
    h.fixture.detectChanges()
    expect(owner.value).toBe(String(lastBlock.id))

    h.answer({
      ...answer,
      blocks: [
        { ...lastBlock, position: block.position },
        otherBlock,
        { ...block, position: lastBlock.position },
      ],
    })
    expect([...owner.options].map((option) => option.value)).toEqual([
      String(lastBlock.id),
      String(otherBlock.id),
      String(block.id),
    ])
    const displayedBlock = owner.value
    const displayedTitle = owner.selectedOptions[0]?.textContent?.trim()
    save.click()
    expect(h.writes).toEqual([
      expect.objectContaining({
        action: HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
        data: expect.objectContaining({
          id: contact.id,
          blockId: lastBlock.id,
          expectedBlockId: block.id,
        }),
      }),
    ])
    expect(displayedBlock).toBe(String(lastBlock.id))
    expect(displayedTitle).toBe(lastBlock.title)
    h.reply()
    await h.settle()
    expect(byId(h.root, 'modal')).toBeNull()
  })

  it('keeps an add draft when its block disappears and saves to another live block', async () => {
    const h = harness()
    h.answer({ blocks: [block, otherBlock], contactTypes: [email] })
    element(h.root, 'contacts-admin-add-contact-1').click()
    await h.settle()
    const value = element<HTMLInputElement>(h.root, 'hilos-contact-modal-value')
    const owner = element<HTMLSelectElement>(
      h.root,
      'hilos-contact-modal-block',
    )
    const save = element<HTMLButtonElement>(
      h.root,
      'hilos-contact-modal-submit',
    )
    typeInto(value, 'draft@example.com')
    removeBlock(h)

    expect(value.value).toBe('draft@example.com')
    expect(owner.value).toBe(String(block.id))
    expect(save.disabled).toBe(true)
    expect(
      element(h.root, 'hilos-contact-modal-block-notice').textContent,
    ).toContain('Choose another block to add this contact.')
    value.form!.requestSubmit()
    expect(h.writes).toEqual([])

    choose(owner, String(otherBlock.id))
    h.fixture.detectChanges()
    expect(byId(h.root, 'hilos-contact-modal-block-notice')).toBeNull()
    expect(save.disabled).toBe(false)
    value.form!.requestSubmit()
    expect(h.writes.at(-1)).toMatchObject({
      action: HILOS_CONTACT_ADD_ACTION,
      data: {
        blockId: otherBlock.id,
        type: email.key,
        label: null,
        value: 'draft@example.com',
      },
    })
  })

  it('keeps a contact draft through a live move and merges the untouched label independently', async () => {
    const h = harness()
    h.answer({
      blocks: [block, otherBlock],
      contacts: [contact],
      contactTypes: [email],
    })
    element(h.root, 'contacts-admin-contact-edit-3').click()
    await h.settle()
    const owner = element<HTMLSelectElement>(
      h.root,
      'hilos-contact-modal-block',
    )
    const value = element<HTMLInputElement>(h.root, 'hilos-contact-modal-value')
    const label = element<HTMLInputElement>(h.root, 'hilos-contact-modal-label')
    typeInto(value, 'my-draft@example.com')
    updateContact(h.scope, {
      ...contact,
      blockId: otherBlock.id,
      label: 'Public help',
    })
    h.fixture.detectChanges()

    expect(owner.value).toBe(String(otherBlock.id))
    expect(label.value).toBe('Public help')
    expect(value.value).toBe('my-draft@example.com')
    expect(byId(h.root, 'conflict-choices')).toBeNull()
    typeInto(label, '')
    value.form!.requestSubmit()
    expect(h.writes.at(-1)).toMatchObject({
      action: HILOS_CONTACTS_CONTACT_UPDATE_ACTION,
      data: {
        id: contact.id,
        blockId: otherBlock.id,
        label: null,
        value: 'my-draft@example.com',
        expectedBlockId: otherBlock.id,
        expectedLabel: 'Public help',
      },
    })
  })

  it.each(['Keep mine', 'Take theirs'])(
    'resolves a type and value conflict together with %s',
    async (choice) => {
      const h = harness()
      h.answer({
        blocks: [block, otherBlock],
        contacts: [contact],
        contactTypes: [email, phone],
      })
      element(h.root, 'contacts-admin-contact-edit-3').click()
      await h.settle()
      const type = element<HTMLSelectElement>(
        h.root,
        'hilos-contact-modal-type',
      )
      const value = element<HTMLInputElement>(
        h.root,
        'hilos-contact-modal-value',
      )
      const owner = element<HTMLSelectElement>(
        h.root,
        'hilos-contact-modal-block',
      )
      const save = element<HTMLButtonElement>(
        h.root,
        'hilos-contact-modal-submit',
      )
      typeInto(value, 'my-draft@example.com')
      choose(owner, String(otherBlock.id))
      updateContact(h.scope, {
        ...contact,
        type: phone.key,
        typeLabel: phone.label,
      })
      h.fixture.detectChanges()
      expect(type.value).toBe(email.key)
      expect(value.value).toBe('my-draft@example.com')
      expect(save.disabled).toBe(true)
      expect(
        element(h.root, 'hilos-contact-modal-block-notice').textContent,
      ).toContain('Type and value')
      value.form!.requestSubmit()
      expect(h.writes).toEqual([])

      const keep = choice === 'Keep mine'
      element(
        h.root,
        keep ? 'conflict-accept-mine' : 'conflict-accept-theirs',
      ).click()
      h.fixture.detectChanges()
      expect(type.value).toBe(keep ? email.key : phone.key)
      expect(value.value).toBe(keep ? 'my-draft@example.com' : contact.value)
      expect(owner.value).toBe(String(otherBlock.id))
      expect(save.disabled).toBe(false)
    },
  )

  it('asks before discarding a changed contact form and clears the next draft', async () => {
    const h = harness()
    h.answer({ blocks: [block], contactTypes: [email], contacts: [contact] })
    const opener = element(h.root, 'contacts-admin-contact-edit-3')
    opener.focus()
    opener.click()
    await h.settle()
    const modal = element(h.root, 'modal')
    const label = element<HTMLInputElement>(modal, 'hilos-contact-modal-label')
    typeInto(label, 'Changed label')
    h.fixture.detectChanges()
    pressKey(modal, 'Escape')
    await h.settle()
    element(h.root, 'modal-confirm-cancel').click()
    await h.settle()
    expect(label.value).toBe('Changed label')
    element(modal, 'hilos-contact-modal-cancel').click()
    await h.settle()
    element(h.root, 'modal-confirm-discard').click()
    await h.settle()
    expect(document.activeElement).toBe(opener)
    expect(h.writes).toEqual([])
    opener.click()
    await h.settle()
    expect(
      element<HTMLInputElement>(h.root, 'hilos-contact-modal-label').value,
    ).toBe(contact.label)
  })

  it.each(['Cancel', 'Close', 'Escape', 'backdrop'])(
    'shows the contact in its deletion dialog and dismisses it with %s',
    async (dismissal) => {
      const h = harness()
      h.answer({ blocks: [block], contacts: [contact] })
      const opener = element(h.root, 'contacts-admin-contact-delete-3')
      opener.focus()
      opener.click()
      await h.settle()
      const dialog = element(h.root, 'modal')
      expect(document.activeElement).toBe(dialog)
      expect(dialog.getAttribute('aria-label')).toBe('Delete contact')
      expect(dialog.textContent).toContain(
        'This permanently removes the contact from Help desk.',
      )
      expect(
        element(
          dialog,
          'hilos-contacts-contact-delete-label',
        ).textContent?.trim(),
      ).toBe(contact.label)
      expect(
        element(
          dialog,
          'hilos-contacts-contact-delete-value',
        ).textContent?.trim(),
      ).toBe('help@example.com · Email')
      pressKey(dialog, 'Enter')
      expect(h.writes).toEqual([])

      if (dismissal === 'Cancel')
        element(dialog, 'hilos-contacts-contact-delete-cancel').click()
      if (dismissal === 'Close') element(dialog, 'modal-close').click()
      if (dismissal === 'Escape') pressKey(dialog, 'Escape')
      if (dismissal === 'backdrop') dialog.click()
      await h.settle()
      expect(byId(h.root, 'modal')).toBeNull()
      expect(document.activeElement).toBe(opener)
      expect(h.writes).toEqual([])
    },
  )

  it.each([
    ['block change', { blockId: otherBlock.id }],
    ['type change', { type: phone.key }],
    ['label change', { label: 'Help line' }],
    ['value change', { value: 'support@example.com' }],
    ['removal', null],
  ] as const)(
    'invalidates a contact deletion confirmation after %s',
    async (_change, patch) => {
      const h = harness()
      h.answer({ blocks: [block, otherBlock], contacts: [contact] })
      element(h.root, 'contacts-admin-contact-delete-3').click()
      await h.settle()
      const confirm = element<HTMLButtonElement>(
        h.root,
        'hilos-contacts-contact-delete-confirm',
      )
      expect(confirm.disabled).toBe(false)
      if (patch) {
        updateContact(h.scope, { ...contact, ...patch })
      } else {
        ingest(h.scope, {
          lists: { [HILOS_ADMIN_CONTACTS_LIST]: { deleted: [contact.id] } },
        })
      }
      h.fixture.detectChanges()

      expect(confirm.disabled).toBe(true)
      expect(
        element(h.root, 'hilos-contacts-contact-delete-notice').textContent,
      ).toContain(patch ? 'confirm again' : 'no longer exists')
      confirm.click()
      expect(h.writes).toEqual([])
    },
  )

  it('keeps a deletion confirmation valid when only position and visibility change', async () => {
    const h = harness()
    h.answer({ blocks: [block], contacts: [contact, visible] })
    element(h.root, 'contacts-admin-contact-delete-3').click()
    await h.settle()
    updateContact(h.scope, { ...contact, position: 0, visible: false })
    h.fixture.detectChanges()
    const confirm = element<HTMLButtonElement>(
      h.root,
      'hilos-contacts-contact-delete-confirm',
    )
    expect(byId(h.root, 'hilos-contacts-contact-delete-notice')).toBeNull()
    expect(confirm.disabled).toBe(false)
    confirm.click()
    expect(h.writes).toEqual([
      expect.objectContaining({
        action: HILOS_CONTACTS_CONTACT_DELETE_ACTION,
        data: { id: contact.id },
      }),
    ])
  })
})
