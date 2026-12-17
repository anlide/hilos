import { expect, test as base } from '../test.js'
import { registerContactsScenarios } from '../../../../../framework/frontend/e2e/contactsScenarios.js'
import {
  PAGE_READY,
  cleanupFixtures,
  deliveryObject,
  gotoPage,
  watchDeliveryFrames,
  type TestCleanup,
} from '../../../../../framework/frontend/e2e/index.js'
import {
  CONTACT_BLOCKS_SLOT,
  CONTACTS_SLOT,
} from '../../../../../framework/frontend/core/src/admin/contacts/hilosContactsAdmin.js'
import { SIGNAL_TYPE_PAGE_RESPONSE } from '../../../../../framework/frontend/core/src/protocol/constants.js'
import { HILOS_PUBLIC_CONTACTS_LIST } from '../../../../../framework/frontend/core/src/public/publicContacts.js'
import { resolveHilosPath } from '../../../../../framework/frontend/core/src/routing/hilosAdmin.js'
import { HilosPages } from '../../../../../framework/frontend/core/src/routing/hilosPages.js'
import {
  contactsFixtures,
  type ContactsFixtureScope,
} from '../../../../../framework/frontend/scripts/contactsFixtures.mjs'

const test = base.extend<{
  contacts: ContactsFixtureScope
  cleanup: TestCleanup
}>({
  contacts: contactsFixtures,
  cleanup: cleanupFixtures,
})

// The scenarios share one live daemon and the Contacts section.
test.describe.configure({ mode: 'default' })
test.use({ colorScheme: 'light' })

const admins = registerContactsScenarios(test, expect)

test('guest delivery includes public contacts and omits drafts in the initial response and live deltas', async ({
  browser,
  contacts,
  cleanup,
  baseURL,
  ignoreHTTPSErrors,
  timezoneId,
  viewport,
}) => {
  const targetLabel = 'Visibility desk email'
  const targetDescription = 'Visibility desk description'
  const emptyDescription = 'Unpublished empty block description'
  const hiddenDescription = 'Unpublished hidden block description'
  const hiddenLabel = 'Hidden inline contact'
  const hiddenOnlyLabel = 'Hidden block contact'
  const controlBlock = await contacts.block({ title: 'Public inquiries' })
  const targetBlock = await contacts.block({
    title: 'Visibility Desk',
    description: targetDescription,
  })
  const emptyBlock = await contacts.block({
    title: 'Empty draft block',
    description: emptyDescription,
  })
  const hiddenBlock = await contacts.block({
    title: 'Hidden-only draft block',
    description: hiddenDescription,
  })
  const control = await contacts.contact({
    blockId: controlBlock.id,
    type: 'website',
    value: 'https://example.com/inquiries',
    label: 'General inquiries',
  })
  const target = await contacts.contact({
    blockId: targetBlock.id,
    type: 'email',
    value: 'visibility-desk@example.com',
    label: targetLabel,
  })
  const hidden = await contacts.contact({
    blockId: controlBlock.id,
    type: 'email',
    value: 'hidden-inline@example.com',
    label: hiddenLabel,
    visible: false,
  })
  const hiddenOnly = await contacts.contact({
    blockId: hiddenBlock.id,
    type: 'email',
    value: 'hidden-block@example.com',
    label: hiddenOnlyLabel,
    visible: false,
  })
  const drafts = [
    hidden.value,
    hiddenLabel,
    hiddenBlock.title,
    hiddenDescription,
    hiddenOnly.value,
    hiddenOnlyLabel,
    emptyBlock.title,
    emptyDescription,
  ]
  const targetHref = `mailto:${target.value}`
  const targetItem = expect.objectContaining({
    itemKey: target.id,
    slots: expect.objectContaining({
      [CONTACTS_SLOT]: expect.objectContaining({
        id: target.id,
        blockId: targetBlock.id,
        label: target.label,
        value: target.value,
        href: targetHref,
      }),
      [CONTACT_BLOCKS_SLOT]: expect.objectContaining({
        id: targetBlock.id,
        title: targetBlock.title,
        description: targetBlock.description,
      }),
    }),
  })

  const adminContext = await browser.newContext({
    colorScheme: 'light',
    storageState: admins.primary(),
  })
  cleanup.defer(() => adminContext.close())
  const admin = await adminContext.newPage()
  await gotoPage(
    expect,
    admin,
    resolveHilosPath(HilosPages.CONTACTS),
    PAGE_READY,
  )
  const visibility = admin.getByTestId(
    `contacts-admin-contact-visibility-${target.id}`,
  )
  await expect(visibility).toBeChecked()

  const guestContext = await browser.newContext({
    baseURL,
    ignoreHTTPSErrors,
    timezoneId,
    viewport,
    colorScheme: 'light',
  })
  try {
    const guest = await guestContext.newPage()
    const delivery = watchDeliveryFrames(guest)
    try {
      const publicResponsesSince = (start: number) =>
        delivery.packets.slice(start).flatMap(({ frames }) =>
          frames.flatMap(({ wire }) => {
            const envelope = deliveryObject(wire)
            const data = deliveryObject(envelope.data)
            if (
              envelope.type !== SIGNAL_TYPE_PAGE_RESPONSE ||
              data.page !== HilosPages.PUBLIC_CONTACTS
            ) {
              return []
            }
            return [data]
          }),
        )

      const publicList = (response: Record<string, unknown>) =>
        deliveryObject(deliveryObject(response.payload).lists)[
          HILOS_PUBLIC_CONTACTS_LIST
        ]

      const publicListsSince = (start: number) =>
        publicResponsesSince(start).map(publicList)

      const expectDraftsAbsent = (start: number, markers: string[]) => {
        for (const packet of delivery.packets.slice(start)) {
          for (const frame of packet.frames) {
            expect(frame.failure).toBeUndefined()
          }
          const decoded = JSON.stringify(packet.frames.map(({ wire }) => wire))
          for (const marker of markers) {
            expect(packet.raw ?? '').not.toContain(marker)
            expect(decoded).not.toContain(marker)
          }
        }
      }

      await test.step('read visible rows from the initial public answer', async () => {
        await gotoPage(
          expect,
          guest,
          resolveHilosPath(HilosPages.PUBLIC_CONTACTS),
          PAGE_READY,
        )
        await expect.poll(() => publicResponsesSince(0)[0]).toBeDefined()
        const [initialResponse] = publicResponsesSince(0)
        expect(publicList(initialResponse)).toMatchObject({
          items: [expect.objectContaining({ itemKey: control.id }), targetItem],
        })
        expectDraftsAbsent(0, drafts)
      })

      await test.step('receive only the removal when the administrator hides the contact', async () => {
        const beforeHide = delivery.packets.length
        await visibility.click()
        await expect(visibility).toBeEnabled()
        await expect(visibility).not.toBeChecked()
        await expect
          .poll(() => publicListsSince(beforeHide))
          .toContainEqual({ deleted: [target.id] })
        expectDraftsAbsent(beforeHide, [
          ...drafts,
          targetHref,
          target.value,
          targetLabel,
          targetBlock.title,
          targetDescription,
        ])
      })

      await test.step('receive the visible row again when the administrator restores it', async () => {
        const beforeShow = delivery.packets.length
        await visibility.click()
        await expect(visibility).toBeEnabled()
        await expect(visibility).toBeChecked()
        await expect
          .poll(() => publicListsSince(beforeShow))
          .toContainEqual({ items: [targetItem] })
        expectDraftsAbsent(beforeShow, drafts)
      })
    } finally {
      delivery.stop()
    }
  } finally {
    await guestContext.close()
  }
})
