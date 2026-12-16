import {
  HILOS_CONTACTS_BLOCK_EDIT_COPY as copy,
  type HilosAdminContactBlock,
  type HilosContactsBlockEdit as BlockEdit,
} from '@hilos/core/admin/contacts'

import { ConflictActions } from '../../ConflictActions.js'
import { HilosActionError } from '../../HilosActionError.js'
import { HilosEditNotice } from '../../HilosEditNotice.js'
import { HilosModal } from '../../HilosModal.js'
import { LoadingButton } from '../../LoadingButton.js'
import { useLookOnly } from '../../hilosLookOnly.js'
import { useSignal } from '../../useSignal.js'
import { useContactsAction } from './useContactsAction.js'

/**
 * Edit the title and description of one live block.
 *
 * @param props The page-owned block edit session.
 */
export function HilosContactsBlockEdit({ edit }: { edit: BlockEdit }) {
  const open = useSignal(edit.opened)
  const target = useSignal(edit.row)
  return open && target ? (
    <EditDialog key={target.id} edit={edit} target={target} />
  ) : null
}

function EditDialog({
  edit,
  target,
}: {
  edit: BlockEdit
  target: HilosAdminContactBlock
}) {
  const form = useSignal(edit.form)
  const state = useSignal(edit.state)
  const noticeText = useSignal(edit.noticeText)
  const saving = useSignal(edit.saving)
  const saveAvailable = useSignal(edit.saveAvailable)
  const saveLabel = useSignal(edit.saveLabel)
  const { locked } = useLookOnly()
  const { action, run } = useContactsAction(
    () => edit.opened.get() && edit.row.get() === target,
  )

  return (
    <HilosModal
      open
      title={copy.title}
      confirmOnClose={state.dirty}
      busy={saving}
      onClose={edit.close}
      actions={({ requestClose }) => (
        <ConflictActions
          conflict={state.conflict}
          disableChoices={saving}
          disableSave={!saveAvailable}
          saveLabel={saveLabel}
          onAcceptMine={edit.keepMine}
          onAcceptTheirs={edit.takeTheirs}
          cancelButton={
            <button
              type="button"
              className="btn btn-secondary"
              disabled={saving}
              data-id="contacts-block-edit-cancel"
              onClick={requestClose}
            >
              {copy.cancel}
            </button>
          }
          saveButton={({ disabled }) => (
            <LoadingButton
              className="btn-primary"
              type="submit"
              form="contacts-block-edit-form"
              loading={saving}
              disabled={disabled}
              data-id="contacts-block-edit-submit"
            >
              {saveLabel}
            </LoadingButton>
          )}
        />
      )}
    >
      <div data-id="contacts-block-edit">
        <div data-id="contacts-block-edit-error">
          <HilosActionError action={action} detailsTitle={copy.refusalTitle} />
        </div>
        <form
          id="contacts-block-edit-form"
          onSubmit={(event) => {
            event.preventDefault()
            if (!locked && edit.canSave.get()) void edit.save(run)
          }}
        >
          <div className="mb-3">
            <label className="form-label" htmlFor="contacts-block-edit-title">
              {copy.titleLabel}
            </label>
            <input
              id="contacts-block-edit-title"
              type="text"
              className="form-control"
              value={form.title}
              data-id="contacts-block-edit-title"
              data-autofocus=""
              onChange={(event) =>
                edit.patchForm({ title: event.currentTarget.value })
              }
            />
          </div>
          <div>
            <label
              className="form-label"
              htmlFor="contacts-block-edit-description"
            >
              {copy.descriptionLabel}
            </label>
            <input
              id="contacts-block-edit-description"
              type="text"
              className="form-control"
              value={form.description}
              aria-describedby="contacts-block-edit-description-hint"
              data-id="contacts-block-edit-description"
              onChange={(event) =>
                edit.patchForm({ description: event.currentTarget.value })
              }
            />
            <div
              id="contacts-block-edit-description-hint"
              className="form-text"
            >
              {copy.descriptionHint}
            </div>
          </div>
          <HilosEditNotice
            kind={state.notice?.kind ?? null}
            text={noticeText}
            dataId="contacts-block-edit-notice"
          />
        </form>
      </div>
    </HilosModal>
  )
}
