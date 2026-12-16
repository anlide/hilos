import {
  HILOS_CONTACT_DELETE_COPY as copy,
  type HilosContactDelete as ContactDelete,
  type HilosContactDeleteTarget,
} from '@hilos/core/admin/contacts'

import { HilosActionError } from '../../HilosActionError.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosModal } from '../../HilosModal.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useLookOnly } from '../../hilosLookOnly.js'
import { useSignal } from '../../useSignal.js'
import { useContactsAction } from './useContactsAction.js'
import { useContactsDeleteFocus } from './useContactsDeleteFocus.js'

/**
 * Confirm deletion of the contact the administrator selected.
 *
 * @param props The page-owned contact deletion controller.
 */
export function HilosContactDelete({ remove }: { remove: ContactDelete }) {
  const open = useSignal(remove.openState)
  const target = useSignal(remove.target)
  return open && target ? (
    <DeleteDialog key={target.id} remove={remove} target={target} />
  ) : null
}

function DeleteDialog({
  remove,
  target,
}: {
  remove: ContactDelete
  target: HilosContactDeleteTarget
}) {
  const saving = useSignal(remove.saving)
  const available = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const { locked } = useLookOnly()
  const { action, run } = useContactsAction(
    () => remove.target.get() === target,
  )
  const { cancelRef, confirmButton } = useContactsDeleteFocus(
    available && !locked,
  )

  return (
    <HilosModal
      open
      title={copy.title}
      busy={saving}
      initialFocus="dialog"
      onClose={remove.close}
      actions={({ requestClose }) => (
        <>
          <button
            ref={cancelRef}
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="hilos-contacts-contact-delete-cancel"
            onClick={requestClose}
          >
            {copy.cancel}
          </button>
          <LoadingButton
            ref={confirmButton}
            className="btn-danger"
            type="button"
            loading={saving}
            disabled={!available}
            data-id="hilos-contacts-contact-delete-confirm"
            onClick={() => {
              if (!locked && remove.canSubmit.get()) void remove.submit(run)
            }}
          >
            {copy.confirm}
          </LoadingButton>
        </>
      )}
    >
      <div data-id="hilos-contacts-contact-delete">
        <div data-id="hilos-contacts-contact-delete-error">
          <HilosActionError action={action} detailsTitle={copy.refusalTitle} />
        </div>
        <p className="mb-2">{copy.body(target.blockTitle)}</p>
        <p
          className="mb-1 fw-medium text-break"
          data-id="hilos-contacts-contact-delete-label"
        >
          {target.displayText}
        </p>
        {target.label ? (
          <p
            className="mb-0 small text-body-secondary text-break"
            data-id="hilos-contacts-contact-delete-value"
          >
            {target.value} · {target.typeLabel}
          </p>
        ) : (
          <p
            className="mb-0 small text-body-secondary"
            data-id="hilos-contacts-contact-delete-type"
          >
            {target.typeLabel}
          </p>
        )}
        <HilosEditNotice
          kind={notice?.kind ?? null}
          text={notice?.text ?? ''}
          dataId="hilos-contacts-contact-delete-notice"
        />
      </div>
    </HilosModal>
  )
}
