import {
  bindCodeSendProgress,
  CODE_SEND_PURPOSE_STEP_UP,
  CODE_SEND_STATE_SENT,
  HILOS_STEP_UP_START_ACTION,
  SIGNAL_CODE_SEND_PROGRESS,
  type HilosConnection,
  type ProjectSignal,
} from '@hilos/core/base'
import type * as Vitest from 'vitest'

interface LifecycleProofView {
  find(id: string): HTMLElement | null
  change(update: () => void): Promise<void>
  withdrawBlock(): void
  readonly sent: readonly { action: string }[]
}

function reportSend(state: string | null): void {
  let receive!: (signal: ProjectSignal) => void
  const unbind = bindCodeSendProgress({
    on(_event: string, listener: typeof receive) {
      receive = listener
      return () => undefined
    },
  } as unknown as HilosConnection)
  try {
    const envelope = {
      type: SIGNAL_CODE_SEND_PROGRESS,
      data: {
        state,
        channel: 'email',
        purpose: CODE_SEND_PURPOSE_STEP_UP,
        ticket: 'step-up-resend',
        message: null,
      },
    }
    receive({ kind: 'project', ...envelope, envelope })
  } finally {
    unbind()
  }
}

export function registerUserLifecycleProofCases(
  { it, expect, vi }: Pick<typeof Vitest, 'it' | 'expect' | 'vi'>,
  mount: () => LifecycleProofView,
): void {
  it.each(['code', 'body', 'Cancel', 'send details'] as const)(
    'keeps focus and send details available when Block is withdrawn with focus on %s',
    async (focus) => {
      const { find, change, withdrawBlock, sent } = mount()
      const startRequests = () =>
        sent.filter(({ action }) => action === HILOS_STEP_UP_START_ACTION)
          .length
      const element = (id: string) => {
        const node = find(id)
        if (!node) throw new Error(`Missing ${id}`)
        return node
      }
      const click = (id: string) => change(() => element(id).click())
      const key = (key: string, shiftKey = false) =>
        change(() => {
          document.activeElement?.dispatchEvent(
            new KeyboardEvent('keydown', {
              key,
              shiftKey,
              bubbles: true,
              cancelable: true,
            }),
          )
        })

      await click('hilos-user-block-open')
      const dialog = element('modal')
      const code = element('step-up-code')
      const confirm = element('hilos-user-lifecycle-step-up-confirm')
      const cancel = element('hilos-user-lifecycle-cancel')
      const sendAgain = element('step-up-send-again')
      expect(code.matches(':disabled')).toBe(false)
      expect(confirm.matches(':disabled')).toBe(false)
      expect(sendAgain.matches(':disabled')).toBe(false)
      expect(startRequests()).toBe(1)
      await click('step-up-send-again')
      expect(startRequests()).toBe(2)

      const openSendDetails = async () => {
        const details = element('step-up-send-details')
        expect(details.matches(':disabled')).toBe(false)
        details.focus()
        await change(() => details.click())
      }
      try {
        await change(() => reportSend(CODE_SEND_STATE_SENT))
        if (focus === 'send details') await openSendDetails()
        const focused =
          focus === 'send details'
            ? element('step-up-send-close')
            : focus === 'Cancel'
              ? cancel
              : code
        focused.focus()
        expect(document.activeElement).toBe(focused)

        // DOM test environments may leave activeElement on a newly disabled input.
        // Exercise the browser's other outcome without a separate focusin event.
        const active =
          focus === 'body'
            ? vi
                .spyOn(document, 'activeElement', 'get')
                .mockReturnValue(document.body)
            : undefined
        try {
          await change(withdrawBlock)
        } finally {
          active?.mockRestore()
        }
        expect(find('modal')).toBe(dialog)
        expect(find('step-up-code')).toBe(code)
        expect(find('hilos-user-lifecycle-notice')?.textContent).toContain(
          'This action is no longer available.',
        )
        expect(code.matches(':disabled')).toBe(true)
        expect(confirm.matches(':disabled')).toBe(true)
        expect(cancel.matches(':disabled')).toBe(false)
        expect(sendAgain.matches(':disabled')).toBe(true)
        expect(sendAgain.hasAttribute('aria-busy')).toBe(false)
        expect(document.activeElement).toBe(focused === code ? dialog : focused)

        if (focus === 'body') {
          await key('Escape')
          expect(find('modal')).toBeNull()
          return
        }
        if (focus === 'code') {
          await key('Tab', true)
          expect(document.activeElement).toBe(cancel)
        }
        if (focus === 'send details') {
          await click('step-up-send-close')
          expect(find('step-up-send-full')).toBeNull()
        }

        await click('step-up-send-again')
        expect(startRequests()).toBe(2)
        await openSendDetails()
        expect(find('step-up-send-full')?.textContent?.trim()).toBe(
          'Sent to admin@example.test',
        )
        await click('step-up-send-close')
        expect(find('step-up-send-full')).toBeNull()
        expect(find('modal')).toBe(dialog)
        await key('Escape')
        expect(find('modal')).toBeNull()
      } finally {
        await change(() => reportSend(null))
      }
    },
  )
}
