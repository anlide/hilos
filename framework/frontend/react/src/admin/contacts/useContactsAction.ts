import { useLayoutEffect, useRef } from 'react'
import { hilosToasts, type ActionHandle } from '@hilos/core/base'

import { useTrackedAction } from '../../useTrackedAction.js'

/**
 * Show refusals inside this dialog and toast the server's success while its
 * opening still owns the attempt.
 *
 * @param isCurrent Whether the controller still owns this opening.
 */
export function useContactsAction(isCurrent: () => boolean) {
  const action = useTrackedAction({ toast: false })
  const mounted = useRef(false)
  useLayoutEffect(() => {
    mounted.current = true
    return () => {
      mounted.current = false
    }
  }, [])

  async function run(handle: ActionHandle): Promise<boolean> {
    const success = await action.run(handle)
    if (success) {
      const { message } = await handle.done
      if (mounted.current && isCurrent() && message) {
        hilosToasts.push(message, { severity: 'success' })
      }
    }
    return success
  }

  return { action, run }
}
