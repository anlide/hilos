import {
  HILOS_CONTACTS_BLOCK_DELETE_COPY as copy,
  type HilosContactsBlockDelete as BlockDelete,
  type HilosContactsBlockDeleteTarget,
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
 * Confirm deletion of the block and its captured contact count.
 *
 * @param props The page-owned block deletion controller.
 */
export function HilosContactsBlockDelete({ remove }: { remove: BlockDelete }) {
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
  remove: BlockDelete
  target: HilosContactsBlockDeleteTarget
}) {
  const saving = useSignal(remove.saving)
  const submitAvailable = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const { locked } = useLookOnly()
  const available = submitAvailable && !locked
  const { action, run } = useContactsAction(
    () => remove.target.get() === target,
  )
  const { cancelRef, confirmButton } = useContactsDeleteFocus(available)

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
            data-id="contacts-block-delete-cancel"
            onClick={requestClose}
          >
            {copy.cancel}
          </button>
          <LoadingButton
            ref={confirmButton}
            className="btn-danger"
            type="button"
            loading={saving}
            disabled={!submitAvailable}
            data-id="contacts-block-delete-confirm"
            onClick={() => {
              if (!locked && remove.canSubmit.get()) void remove.submit(run)
            }}
          >
            {copy.confirm}
          </LoadingButton>
        </>
      )}
    >
      <div data-id="contacts-block-delete">
        <div data-id="contacts-block-delete-error">
          <HilosActionError action={action} detailsTitle={copy.refusalTitle} />
        </div>
        <p className="mb-0 text-break" data-id="contacts-block-delete-summary">
          {copy.body(target.expectedTitle, target.expectedContactCount)}
        </p>
        <HilosEditNotice
          kind={notice?.kind ?? null}
          text={notice?.text ?? ''}
          dataId="contacts-block-delete-notice"
        />
      </div>
    </HilosModal>
  )
}
