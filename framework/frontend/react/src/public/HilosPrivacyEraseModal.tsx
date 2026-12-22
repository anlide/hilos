// HilosPrivacyEraseModal — the confirmation the erase on /privacy asks for: one
// question, two answers, no fields, the dangerous answer in red, the shape the
// component mockup draws for a destructive confirmation.
//
// Its body is the LIST of what goes, one line per registry entry, taken from each
// entry's own label — that is what makes the click worth asking for: the person
// agrees to a list rather than to an adjective, and the list is right by
// construction because it IS the registry. Under it the three sentences of the
// boundary: this device only, irreversible, and the account untouched.
//
// Not exported from the package. It is this page's own confirmation and has no
// second caller. Bootstrap classes only (styling-rules.md).
import {
  HILOS_BROWSER_ERASE_COPY,
  type HilosBrowserEraseTarget,
} from '@hilos/core/base'

import { HilosActionError } from '../HilosActionError.js'
import { HilosModal } from '../HilosModal.js'
import { LoadingButton } from '../LoadingButton.js'
import type { TrackedAction } from '../useTrackedAction.js'

/** Props for {@link HilosPrivacyEraseModal}. */
export interface HilosPrivacyEraseModalProps {
  /** The browser values named by the opening's snapshot. */
  target: HilosBrowserEraseTarget
  /** The erase is in flight: the answers are held and the dialog cannot be dismissed. */
  busy: boolean
  /** The tracked action that reports this opening's refusal. */
  action: TrackedAction
  /** Called when the dialog is dismissed. */
  onClose: () => void
  /** Called when the dangerous answer is taken. */
  onConfirm: () => void
}

/**
 * The destructive confirmation of the erase block.
 *
 * @param props The opening's snapshot, tracked action, in-flight state, and
 *   the two answers.
 */
export function HilosPrivacyEraseModal({
  target,
  busy,
  action,
  onClose,
  onConfirm,
}: HilosPrivacyEraseModalProps) {
  return (
    <HilosModal
      open
      title="Erase everything this browser keeps?"
      busy={busy}
      initialFocus="dialog"
      onClose={onClose}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={busy}
            data-id="privacy-erase-cancel"
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            className="btn-danger"
            loading={busy}
            data-id="privacy-erase-confirm"
            onClick={onConfirm}
          >
            Erase and sign out
          </LoadingButton>
        </>
      )}
    >
      <div data-id="privacy-erase-error">
        <HilosActionError
          action={action}
          detailsTitle={HILOS_BROWSER_ERASE_COPY.refusalTitle}
        />
      </div>
      <p className="mb-2">This will remove from this browser:</p>
      <ul className="mb-3 ps-3" data-id="privacy-erase-list">
        {target.labels.map((label) => (
          <li key={label} className="small">
            {label}
          </li>
        ))}
      </ul>
      <p className="mb-2 small text-body-secondary">
        Only this device is affected, and only this browser on it.
      </p>
      <p className="mb-2 small text-body-secondary">
        It cannot be undone: nothing here is kept anywhere to put back.
      </p>
      <p className="mb-0 small text-body-secondary">
        Your account and everything in it are untouched — this is not account
        deletion.
      </p>
    </HilosModal>
  )
}
