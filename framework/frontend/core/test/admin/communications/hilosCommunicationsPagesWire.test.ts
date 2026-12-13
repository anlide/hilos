import { expect, it } from 'vitest'

import {
  createHilosChannelFields,
  createHilosChannelFrame,
  createHilosChannelSummary,
  createHilosChannelsTable,
  createHilosDeliveriesTable,
  isDeliveryRetryable,
  type HilosCommunicationsContext,
} from '../../../src/admin/communications/index.js'
import { formatMoment } from '../../../src/format/moment.js'
import { pageIdentity } from '../../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { createSignal } from '../../../src/state/signal.js'
import { bindPageScope } from '../../../src/subscription/bindPageScope.js'
import { type HilosTableFooter } from '../../../src/table/tableFrame.js'
import {
  readWireContract,
  type WireContractCase,
} from '../../wireContract/wireContract.js'
import { openCommunicationsWireSocket } from './communicationsWireSocket.js'

const emailChannel = {
  channel: 'email',
  label: 'Email',
  enabled: false,
  configured: false,
  driver: 'smtp',
  missingFields: 8,
}

const emailSummary = {
  ...emailChannel,
  fieldCount: 8,
  secretFieldCount: 2,
  overriddenFieldCount: 0,
}

const channelLead = 'A single communication channel and its configuration.'
const channelBreadcrumb = [
  { page: HilosPages.DASHBOARD, label: 'Hilos' },
  { page: HilosPages.COMMUNICATIONS, label: 'Communications' },
  { page: HilosPages.COMMUNICATIONS_CHANNEL, label: 'Channel' },
]
const channelHead = {
  breadcrumb: channelBreadcrumb,
  children: [],
  pageHeadOwner: {
    page: HilosPages.COMMUNICATIONS_CHANNEL,
    label: 'Channel',
    lead: channelLead,
    icon: null,
  },
  pageTabs: [
    { page: HilosPages.COMMUNICATIONS_CHANNEL, label: 'Overview' },
    {
      page: HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
      label: 'Configuration',
    },
    { page: HilosPages.COMMUNICATIONS_DELIVERIES, label: 'Deliveries' },
    { page: HilosPages.COMMUNICATIONS_CHANNEL_FRAME, label: 'Letter frame' },
  ],
}

function readPage(
  wire: WireContractCase,
  page: string,
  check: (context: HilosCommunicationsContext, receive: () => void) => void,
): void {
  const { context, socket } = openCommunicationsWireSocket()
  const pages = bindPageScope(context.connection, context.scopes)
  try {
    pages.releaseOnSession()
    pages.subscribe(
      page,
      page === HilosPages.COMMUNICATIONS ? {} : { channelId: 'email' },
    )
    check(context, () => socket.emit('message', { data: wire.text }))
  } finally {
    pages.unsubscribe()
    context.connection.close()
  }
}

function firstWindowFooter(rowCount: number): HilosTableFooter {
  return {
    firstRow: 1,
    lastRow: rowCount,
    totalCount: rowCount,
    totalExact: true,
    page: 0,
    pageCount: 1,
    hasPreviousPage: false,
    hasNextPage: false,
    paginated: false,
  }
}

it('reads the Communications hub and its first channels window', async () => {
  await readWireContract('page/hilos_communications.json').prove({
    admin: (wire) => {
      readPage(wire, HilosPages.COMMUNICATIONS, (context, receive) => {
        const table = createHilosChannelsTable(context)
        table.start()
        try {
          expect(table.controller.loaded.get()).toBe(false)
          receive()
          expect(pageIdentity(context.scopes).get()).toEqual({
            label: 'Communications',
            lead: 'Email, SMS, push, and chat delivery channels.',
            breadcrumb: channelBreadcrumb.slice(0, 2),
            children: [],
            pageHeadOwner: {
              page: HilosPages.COMMUNICATIONS,
              label: 'Communications',
              lead: 'Email, SMS, push, and chat delivery channels.',
              icon: null,
            },
            pageTabs: [{ page: HilosPages.COMMUNICATIONS, label: 'Overview' }],
          })
          expect(table.controller.loaded.get()).toBe(true)
          expect(table.controller.rows.get().map(({ row }) => row)).toEqual([
            emailChannel,
          ])
          expect(table.controller.frame.footer.get()).toEqual(
            firstWindowFooter(1),
          )
        } finally {
          table.dispose()
        }
      })
    },
  })
})

it('reads the channel overview and its email summary', async () => {
  await readWireContract('page/hilos_communications_channel.json').prove({
    admin: (wire) => {
      readPage(wire, HilosPages.COMMUNICATIONS_CHANNEL, (context, receive) => {
        const summary = createHilosChannelSummary(context)
        expect(summary.get()).toBeNull()
        receive()
        expect(pageIdentity(context.scopes).get()).toEqual({
          ...channelHead,
          label: 'Channel',
          lead: channelLead,
        })
        expect(summary.get()).toEqual(emailSummary)
      })
    },
  })
})

it('reads the Configuration summary and the typed channel fields', async () => {
  await readWireContract(
    'page/hilos_communications_channel_configuration.json',
  ).prove({
    'admin-channel-window': (wire) => {
      const page = HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION
      readPage(wire, page, (context, receive) => {
        const table = createHilosChannelFields(
          context,
          createSignal('email'),
          page,
        )
        table.start()
        try {
          receive()
          expect(table.controller.filter.get()).toEqual({ channel: 'email' })
          expect(pageIdentity(context.scopes).get()).toEqual({
            ...channelHead,
            label: 'Configuration',
            lead: 'The fields of one channel.',
          })
          expect(createHilosChannelSummary(context).get()).toEqual(emailSummary)
          expect(
            table.controller.rows
              .get()
              .map(({ row }) => [row?.field, row?.value, row?.defaultValue]),
          ).toEqual([
            ['from_address', '', ''],
            ['from_name', '', ''],
            ['smtp_host', '', ''],
            ['smtp_password', null, null],
            ['smtp_port', 587, 587],
            ['smtp_security', 'starttls', 'starttls'],
            ['smtp_username', null, null],
            ['timeout_ms', 10000, 10000],
          ])
          expect(table.controller.loaded.get()).toBe(true)
          expect(table.controller.frame.footer.get()).toEqual(
            firstWindowFooter(8),
          )
          expect(table.controller.rows.get()[4]?.row).toMatchObject({
            channel: 'email',
            field: 'smtp_port',
            label: 'SMTP port',
            type: 'integer',
            value: 587,
            valueSource: 'default',
            defaultValue: 587,
            defaultValueSource: 'default',
            secret: false,
            editable: true,
            resetDisabledReason:
              'This field uses its default value, so there is no admin override to reset.',
          })
          expect(table.controller.rows.get()[3]?.row).toMatchObject({
            field: 'smtp_password',
            secret: true,
            editable: false,
            value: null,
            defaultValue: null,
          })
        } finally {
          table.dispose()
        }
      })
    },
  })
})

it('reads the Deliveries summary and the failed delivery in its first window', async () => {
  await readWireContract('page/hilos_communications_deliveries.json').prove({
    'admin-channel-window': (wire) => {
      readPage(
        wire,
        HilosPages.COMMUNICATIONS_DELIVERIES,
        (context, receive) => {
          const table = createHilosDeliveriesTable(context, {
            channel: 'email',
          })
          table.start()
          try {
            receive()
            expect(table.controller.filter.get()).toEqual({ channel: 'email' })
            expect(pageIdentity(context.scopes).get()).toEqual({
              ...channelHead,
              label: 'Deliveries',
              lead: 'Delivery log for one channel.',
            })
            expect(createHilosChannelSummary(context).get()).toEqual(
              emailSummary,
            )
            expect(table.controller.loaded.get()).toBe(true)
            expect(table.controller.rows.get()).toHaveLength(1)
            const row = table.controller.rows.get()[0]?.row
            expect(row).toEqual({
              rowKey: '1',
              createdAt: formatMoment(1785232800000, { kind: 'dateTime' }),
              channel: 'email',
              status: 'failed',
              attempts: 2,
              deliveredAt: '',
              lastError: 'Mailbox unavailable',
              userId: 1910,
              userLabel: 'Sample recipient',
              notificationType: 'test.delivery',
              notificationTitle: 'Sample notification',
            })
            expect(row && isDeliveryRetryable(row)).toBe(true)
            expect(table.controller.frame.footer.get()).toEqual(
              firstWindowFooter(1),
            )
          } finally {
            table.dispose()
          }
        },
      )
    },
  })
})

it('reads the Letter frame, summary and shared channel heading', async () => {
  await readWireContract('page/hilos_communications_channel_frame.json').prove({
    'admin-project-frame': (wire) => {
      readPage(
        wire,
        HilosPages.COMMUNICATIONS_CHANNEL_FRAME,
        (context, receive) => {
          const frame = createHilosChannelFrame(context)
          expect(frame.get()).toBeUndefined()
          receive()
          expect(createHilosChannelSummary(context).get()).toEqual(emailSummary)
          expect(frame.get()).toEqual({
            channel: 'email',
            html: '<project>[[:content]]</project>',
            source: 'project',
            previewHtml:
              '<project>Use this code to reset your password: 482913<br />\n<br />\n' +
              'If you did not request a password reset, you can ignore this message.</project>',
          })
          expect(pageIdentity(context.scopes).get()).toEqual({
            ...channelHead,
            label: 'Letter frame',
            lead: 'Header, footer and styles around every letter.',
          })
        },
      )
    },
  })
})
