import { useLayoutEffect, useRef, useState } from 'react'
import {
  dispatchHilosContactsMove,
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
  type HilosContactsMoveDirection,
} from '@hilos/core/admin/contacts'
import { createSignal, type WritableSignal } from '@hilos/core/base'

import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'

/** The page-owned move controls shared with the current row. */
export interface ContactOrder {
  readonly action: WritableSignal<TrackedAction | null>
  move?: (direction: HilosContactsMoveDirection) => void
}

/** The last focused control in Contacts, with its move owner when it is an arrow. */
export interface ContactsFocus {
  readonly element: HTMLElement
  readonly arrow?: {
    order: ContactOrder
    direction: HilosContactsMoveDirection
  }
  pointer?: {
    readonly id: number
    deferred: boolean
  }
}

/**
 * Defer focus return while an outside pointer gesture is in progress.
 *
 * @param held The current focus owner.
 * @param target The available target found in the committed DOM.
 * @param options Options for focusing the target.
 */
export function restoreContactsFocus(
  held: ContactsFocus,
  target: HTMLElement,
  options?: FocusOptions,
): void {
  if (held.pointer) {
    held.pointer.deferred = true
    return
  }
  target.focus(options)
}

interface OrderRow {
  readonly kind: 'block' | 'contact'
  readonly id: number
  readonly order: ContactOrder
}

interface OrderSnapshot {
  readonly generation: number
  readonly blocks: HilosAdminContactsState['blocks'] | null
  readonly rows: ReadonlyMap<string, OrderRow>
}

/**
 * Keep each row's action owner through a transfer or a snapshot wait.
 *
 * @param state The live Contacts state.
 * @param generation The page's current scope generation.
 */
export function useContactsOrder(
  state: HilosAdminContactsState,
  generation: number,
) {
  const blocks = state.loading ? null : state.blocks
  const [snapshot, setSnapshot] = useState<OrderSnapshot>(() => ({
    generation,
    blocks: null,
    rows: new Map(),
  }))

  if (snapshot.generation !== generation || snapshot.blocks !== blocks) {
    const previous =
      snapshot.generation === generation ? snapshot.rows : undefined
    if (blocks === null && previous) {
      setSnapshot({ generation, blocks, rows: previous })
      return previous
    }

    const rows = new Map<string, OrderRow>()
    const addRow = (kind: OrderRow['kind'], id: number) => {
      const key = `${kind}:${id}`
      const order = previous?.get(key)?.order ?? {
        action: createSignal<TrackedAction | null>(null),
      }
      rows.set(key, { kind, id, order })
    }
    for (const block of blocks ?? []) {
      addRow('block', block.id)
      for (const contact of block.contacts) addRow('contact', contact.id)
    }
    setSnapshot({ generation, blocks, rows })
    return rows
  }

  return snapshot.rows
}

/**
 * Own one move attempt outside the lists that render its controls.
 *
 * @param props The row's identity, its action owner, and the action context.
 */
export function ContactsOrderOwner({
  row: { kind, id, order },
  context,
}: {
  row: OrderRow
  context: HilosContactsAdminContext
}) {
  const { busy, loading, error, failure, run, clearError } = useTrackedAction({
    toast: false,
  })
  // The tracked runner takes a dispatched handle. Guard before dispatch, even
  // when two presses arrive before React publishes the runner's busy state.
  const pending = useRef(false)

  useLayoutEffect(() => {
    order.action.set({
      busy,
      loading,
      error,
      failure,
      run,
      clearError,
    })
  }, [order, busy, loading, error, failure, run, clearError])

  useLayoutEffect(() => {
    order.move = (direction) => {
      if (pending.current) return
      pending.current = true
      void dispatchHilosContactsMove(context, kind, id, direction, run).finally(
        () => {
          pending.current = false
        },
      )
    }
    return () => {
      order.move = undefined
    }
  }, [context, id, kind, order, run])

  return null
}
