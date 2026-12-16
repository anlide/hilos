import { useCallback, useRef } from 'react'

/**
 * Return focus to the dialog when a live change disables its confirmation.
 *
 * @param available Whether the confirmation can currently be used.
 */
export function useContactsDeleteFocus(available: boolean) {
  const confirmButton = useRef<HTMLButtonElement>(null)
  const confirmHadFocus = useRef(false)

  // A live change can disable a focused confirmation. Return to an available
  // control in the same dialog after the new eligibility has committed.
  const cancelRef = useCallback(
    (cancel: HTMLButtonElement | null) => {
      if (!cancel) return
      if (!available && confirmHadFocus.current) {
        const destination = cancel.matches(':disabled')
          ? cancel.closest<HTMLElement>('[role="dialog"]')
          : cancel
        destination?.focus({ preventScroll: true })
      }
      confirmHadFocus.current = false
      return () => {
        confirmHadFocus.current =
          available &&
          cancel.ownerDocument.activeElement === confirmButton.current
      }
    },
    [available],
  )

  return { cancelRef, confirmButton }
}
