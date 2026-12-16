import { useLayoutEffect, useMemo, useRef, useState } from 'react'
import {
  dispatchHilosContactVisibility,
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
} from '@hilos/core/admin/contacts'
import {
  computedSignal,
  createSignal,
  type WritableSignal,
} from '@hilos/core/base'

import { useSignal } from '../../useSignal.js'
import { useTrackedAction, type TrackedAction } from '../../useTrackedAction.js'

/** One visibility control shared by the page owner and the current row. */
export interface ContactVisibility {
  readonly key: string
  readonly action: WritableSignal<TrackedAction | null>
  toggle?: (visible: boolean) => void
}

/**
 * Reconcile visibility owners by contact id across blocks and snapshot waits.
 *
 * @param context The project's page scopes and action lifecycle.
 * @param state The live Contacts state committed by the page.
 */
export function useContactVisibility(
  context: HilosContactsAdminContext,
  state: HilosAdminContactsState,
) {
  const scopeSignal = useMemo(
    () => computedSignal(() => context.scopes.page()),
    [context],
  )
  const scope = useSignal(scopeSignal)
  const previousScope = useRef(scope)
  const generation = useRef(0)
  const [owners, setOwners] = useState<ReadonlyMap<number, ContactVisibility>>(
    () => new Map(),
  )

  useLayoutEffect(() => {
    const replaced = scope !== previousScope.current
    if (replaced) {
      previousScope.current = scope
      generation.current++
    }
    if (state.loading && !replaced) return

    // A snapshot can clear and refill its lists before React commits it.
    const scopeGeneration = generation.current
    setOwners((previous) => {
      const current = replaced ? new Map<number, ContactVisibility>() : previous
      const next = new Map<number, ContactVisibility>()
      for (const block of state.blocks) {
        for (const { id } of block.contacts) {
          next.set(
            id,
            current.get(id) ?? {
              key: `${scopeGeneration}:${id}`,
              action: createSignal(null),
            },
          )
        }
      }
      return replaced ||
        next.size !== current.size ||
        [...next.keys()].some((id) => !current.has(id))
        ? next
        : previous
    })
  }, [scope, state])

  return owners
}

/**
 * Own an action outside the block lists, where a move cannot remount it.
 *
 * @param props The contact id, its visibility control, and the action lifecycle.
 */
export function ContactVisibilityOwner({
  id,
  owner,
  actions,
}: {
  id: number
  owner: ContactVisibility
  actions: HilosContactsAdminContext['actions']
}) {
  const { busy, loading, error, failure, run, clearError } = useTrackedAction({
    toast: false,
  })

  useLayoutEffect(() => {
    owner.action.set({ busy, loading, error, failure, run, clearError })
  }, [owner, busy, loading, error, failure, run, clearError])

  useLayoutEffect(() => {
    let pending = false
    owner.toggle = (visible) => {
      if (pending) return
      pending = true
      void run(dispatchHilosContactVisibility(actions, id, visible)).finally(
        () => {
          pending = false
        },
      )
    }
    return () => {
      owner.toggle = undefined
    }
  }, [actions, id, owner, run])

  return null
}
