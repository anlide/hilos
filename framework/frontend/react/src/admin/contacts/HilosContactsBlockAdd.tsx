import {
  HILOS_CONTACTS_BLOCK_ADD_COPY as copy,
  type HilosContactsBlockAdd as BlockAdd,
} from '@hilos/core/admin/contacts'

import { HilosActionError } from '../../HilosActionError.js'
import { HilosModal } from '../../HilosModal.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useLookOnly } from '../../hilosLookOnly.js'
import { useSignal } from '../../useSignal.js'
import { useContactsAction } from './useContactsAction.js'

/**
 * Mount a fresh runner for each block creation draft.
 *
 * @param props The page-owned block creation controller.
 */
export function HilosContactsBlockAdd({ add }: { add: BlockAdd }) {
  const open = useSignal(add.openState)
  return open ? <AddDialog add={add} /> : null
}

function AddDialog({ add }: { add: BlockAdd }) {
  const title = useSignal(add.title)
  const description = useSignal(add.description)
  const dirty = useSignal(add.dirty)
  const saving = useSignal(add.saving)
  const submitAvailable = useSignal(add.submitAvailable)
  const { locked } = useLookOnly()
  const { action, run } = useContactsAction(() => add.openState.get())

  return (
    <HilosModal
      open
      title={copy.title}
      confirmOnClose={dirty}
      busy={saving}
      onClose={add.close}
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="contacts-admin-block-add-cancel"
            onClick={requestClose}
          >
            {copy.cancel}
          </button>
          <LoadingButton
            className="btn-primary"
            type="submit"
            form="contacts-admin-block-add-form"
            loading={saving}
            disabled={!submitAvailable}
            data-id="contacts-admin-block-add-submit"
          >
            {copy.save}
          </LoadingButton>
        </>
      )}
    >
      <div data-id="contacts-admin-block-add">
        <div data-id="contacts-admin-block-add-error">
          <HilosActionError action={action} detailsTitle={copy.refusalTitle} />
        </div>
        <form
          id="contacts-admin-block-add-form"
          onSubmit={(event) => {
            event.preventDefault()
            if (!locked && add.canSubmit.get()) void add.submit(run)
          }}
        >
          <div className="mb-3">
            <label
              className="form-label"
              htmlFor="contacts-admin-block-add-title"
            >
              {copy.titleLabel}
            </label>
            <input
              id="contacts-admin-block-add-title"
              type="text"
              className="form-control"
              value={title}
              data-id="contacts-admin-block-add-title"
              data-autofocus=""
              onChange={(event) => add.setTitle(event.currentTarget.value)}
            />
          </div>
          <div>
            <label
              className="form-label"
              htmlFor="contacts-admin-block-add-description"
            >
              {copy.descriptionLabel}
            </label>
            <input
              id="contacts-admin-block-add-description"
              type="text"
              className="form-control"
              value={description}
              aria-describedby="contacts-admin-block-add-description-hint"
              data-id="contacts-admin-block-add-description"
              onChange={(event) =>
                add.setDescription(event.currentTarget.value)
              }
            />
            <div
              id="contacts-admin-block-add-description-hint"
              className="form-text"
            >
              {copy.descriptionHint}
            </div>
          </div>
        </form>
      </div>
    </HilosModal>
  )
}
