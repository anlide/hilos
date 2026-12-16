import { useLayoutEffect, useRef, type ReactNode, type RefObject } from 'react'
import {
  HILOS_CONTACTS_MOVE_COPY,
  hilosContactsMoveFocusTarget,
  type HilosContactsMoveDirection,
} from '@hilos/core/admin/contacts'

import { HilosActionError } from '../../HilosActionError.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useSignal } from '../../useSignal.js'
import {
  restoreContactsFocus,
  type ContactOrder,
  type ContactsFocus,
} from './HilosContactsOrder.js'

interface HilosContactsOrderButtonsProps {
  kind: 'block' | 'contact'
  id: number
  name: string
  index: number
  siblingCount: number
  blockIndex?: number
  order: ContactOrder
  lastFocused: RefObject<ContactsFocus | null>
  focusRetry: number
  children(arrows: ReactNode): ReactNode
}

/**
 * Draw a row's arrows and reserve the room for its move refusal.
 *
 * @param props The row's live position, action context, and controls around its arrows.
 */
export function HilosContactsOrderButtons({
  kind,
  id,
  name,
  index,
  siblingCount,
  blockIndex,
  order,
  lastFocused,
  focusRetry,
  children,
}: HilosContactsOrderButtonsProps) {
  const action = useSignal(order.action)
  const ready = action !== null
  const up = useRef<HTMLButtonElement>(null)
  const down = useRef<HTMLButtonElement>(null)
  const isFirst = index === 0
  const isLast = index === siblingCount - 1
  const label =
    kind === 'block'
      ? HILOS_CONTACTS_MOVE_COPY.blockFor
      : HILOS_CONTACTS_MOVE_COPY.contactFor

  function rememberArrowFocus(
    direction: HilosContactsMoveDirection,
    button: HTMLButtonElement,
  ): void {
    lastFocused.current = { element: button, arrow: { order, direction } }
  }

  // A live position can move or disable the focused button. Mounting can
  // replace it after a transfer or a snapshot wait.
  useLayoutEffect(() => {
    const held = lastFocused.current
    if (!ready || held?.arrow?.order !== order) return
    const { activeElement, body } = held.element.ownerDocument
    if (activeElement !== held.element && activeElement !== body) return
    const target = hilosContactsMoveFocusTarget(
      held.arrow.direction,
      isFirst,
      isLast,
    )
    if (target === null) return
    const arrow = target === 'up' ? up.current : down.current
    if (!arrow || arrow === activeElement || arrow.matches(':disabled')) return

    restoreContactsFocus(held, arrow)
  }, [
    blockIndex,
    index,
    isFirst,
    isLast,
    lastFocused,
    order,
    ready,
    focusRetry,
  ])

  return (
    <>
      {children(
        <>
          <LoadingButton
            ref={up}
            className="btn-sm btn-outline-secondary"
            loading={action?.busy}
            disabled={isFirst || !action}
            title={label(name, 'up')}
            aria-label={label(name, 'up')}
            data-id={`contacts-admin-${kind}-move-up-${id}`}
            onFocus={(event) => rememberArrowFocus('up', event.currentTarget)}
            onClick={() => order.move?.('up')}
          >
            <i className="bi bi-arrow-up" aria-hidden="true" />
          </LoadingButton>
          <LoadingButton
            ref={down}
            className="btn-sm btn-outline-secondary"
            loading={action?.busy}
            disabled={isLast || !action}
            title={label(name, 'down')}
            aria-label={label(name, 'down')}
            data-id={`contacts-admin-${kind}-move-down-${id}`}
            onFocus={(event) => rememberArrowFocus('down', event.currentTarget)}
            onClick={() => order.move?.('down')}
          >
            <i className="bi bi-arrow-down" aria-hidden="true" />
          </LoadingButton>
        </>,
      )}
      {action && (
        <HilosActionError
          action={action}
          detailsTitle={`Couldn't move this ${kind}`}
        />
      )}
    </>
  )
}
