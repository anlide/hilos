import {
  HILOS_CONTACTS_INTRO_LINE_EDIT_COPY as copy,
  type HilosContactsIntroLineEdit as IntroLineEdit,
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
 * Edit the live public intro line.
 *
 * @param props The page-owned intro line edit session.
 */
export function HilosContactsIntroLineEdit({ edit }: { edit: IntroLineEdit }) {
  const open = useSignal(edit.opened)
  return open ? <IntroLineDialog edit={edit} /> : null
}

function IntroLineDialog({ edit }: { edit: IntroLineEdit }) {
  const form = useSignal(edit.form)
  const state = useSignal(edit.state)
  const noticeText = useSignal(edit.noticeText)
  const saving = useSignal(edit.saving)
  const saveAvailable = useSignal(edit.saveAvailable)
  const saveLabel = useSignal(edit.saveLabel)
  const { locked } = useLookOnly()
  const { action, run } = useContactsAction(() => edit.opened.get())

  return (
    <HilosModal
      open
      title={copy.title}
      confirmOnClose={state.dirty}
      busy={saving}
      onClose={edit.close}
      actions={({ requestClose }) => (
        <ConflictActions
          conflict={state.conflict && !saving}
          disableSave={!saveAvailable}
          saveLabel={saveLabel}
          onAcceptMine={edit.keepMine}
          onAcceptTheirs={edit.takeTheirs}
          cancelButton={
            <button
              type="button"
              className="btn btn-secondary"
              disabled={saving}
              data-id="contacts-intro-line-edit-cancel"
              onClick={requestClose}
            >
              {copy.cancel}
            </button>
          }
          saveButton={({ disabled }) => (
            <LoadingButton
              className="btn-primary"
              type="submit"
              form="contacts-intro-line-edit-form"
              loading={saving}
              disabled={disabled}
              data-id="contacts-intro-line-edit-submit"
            >
              {saveLabel}
            </LoadingButton>
          )}
        />
      )}
    >
      <div data-id="contacts-intro-line-edit">
        <div data-id="contacts-intro-line-edit-error">
          <HilosActionError action={action} detailsTitle={copy.refusalTitle} />
        </div>
        <form
          id="contacts-intro-line-edit-form"
          onSubmit={(event) => {
            event.preventDefault()
            if (!locked && edit.canSave.get()) void edit.save(run)
          }}
        >
          <label
            className="form-label"
            htmlFor="contacts-intro-line-edit-input"
          >
            {copy.label}
          </label>
          <input
            id="contacts-intro-line-edit-input"
            type="text"
            className="form-control"
            value={form.introLine}
            readOnly={locked}
            data-id="contacts-intro-line-edit-input"
            data-autofocus=""
            onChange={(event) => {
              if (!locked)
                edit.patchForm({ introLine: event.currentTarget.value })
            }}
          />
          <HilosEditNotice
            kind={state.notice?.kind ?? null}
            text={noticeText}
            dataId="contacts-intro-line-edit-notice"
          />
        </form>
      </div>
    </HilosModal>
  )
}
