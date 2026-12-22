import { describe, expect, it } from 'vitest'
import {
  LETTER_FRAME_FIELD,
  createHilosChannelFieldReset,
  createHilosChannelFrameReset,
  type HilosChannelFieldRow,
  type HilosLetterFrame,
} from '../../../src/admin/communications/index.js'
import { HilosPages } from '../../../src/routing/hilosPages.js'
import { createSignal } from '../../../src/state/signal.js'
import {
  confirmationHarness,
  describeResetWindow,
  focusTable,
} from '../resetWindowHarness.js'

const field: HilosChannelFieldRow = {
  key: 'email.smtp_port',
  channel: 'email',
  field: 'smtp_port',
  label: 'Port',
  type: 'integer',
  value: 25,
  valueSource: 'settings',
  defaultValue: 587,
  defaultValueSource: 'default',
  secret: false,
  editable: true,
  resetDisabledReason: null,
}

const frame: HilosLetterFrame = {
  channel: 'email',
  html: '<main>[[:content]]</main>',
  source: 'settings',
  previewHtml: '<main>Preview</main>',
}

describeResetWindow('channel field reset', {
  page: HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
  key: field.key,
  initial: field,
  edited: { ...field, value: 465 },
  fallback: { ...field, value: 587, valueSource: 'default' },
  copy: 'Already reset elsewhere.',
  args: [field.channel, field.field],
  create: (context, live) =>
    createHilosChannelFieldReset(
      context,
      focusTable(live),
      { sendChannelReset: context.send },
      createSignal(field.channel),
    ),
})

describeResetWindow('email letter-frame reset', {
  page: HilosPages.COMMUNICATIONS_CHANNEL_FRAME,
  initial: frame,
  edited: {
    ...frame,
    html: '<article>[[:content]]</article>',
    previewHtml: '<article>Preview</article>',
  },
  fallback: {
    ...frame,
    html: '<body>[[:content]]</body>',
    previewHtml: '<body>Preview</body>',
    source: 'project',
  },
  copy: 'Already reset elsewhere.',
  args: [frame.channel, LETTER_FRAME_FIELD],
  create: (context, live) =>
    createHilosChannelFrameReset(context, live, {
      sendChannelReset: context.send,
    }),
})

describe('channel field identity', () => {
  function setup() {
    const context = confirmationHarness(
      HilosPages.COMMUNICATIONS_CHANNEL_CONFIGURATION,
    )
    const channel = createSignal(field.channel)
    const live = createSignal<HilosChannelFieldRow | undefined>(field)
    const reset = createHilosChannelFieldReset(
      context,
      focusTable(live),
      { sendChannelReset: context.send },
      channel,
    )
    reset.start()

    return { live, channel, reset }
  }

  it('marks a row under the same key with a different channel as gone', () => {
    const { live, reset } = setup()
    expect(reset.open(field.key)).toBe(true)
    live.set({ ...field, channel: 'sms' })
    expect(reset.notice.get()).toEqual({
      kind: 'deleted',
      text: 'Already reset elsewhere.',
    })
    expect(reset.canSubmit.get()).toBe(false)
  })

  it('closes on a channel change within the same page scope', () => {
    const { channel, reset } = setup()
    expect(reset.open(field.key)).toBe(true)
    channel.set('sms')
    expect(reset.openState.get()).toBe(false)
    expect(reset.shown.get()).toBeNull()
  })
})
