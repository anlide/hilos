import { useState } from 'react'
import {
  HILOS_I18N_LANGUAGE_DELETE_ACTION,
  HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION,
  HILOS_I18N_LANGUAGE_DELETE_COPY,
  createHilosI18nLanguageDelete,
  type HilosI18nLanguageContext,
  type HilosI18nLanguageDeleteTarget,
} from '@hilos/core/admin/i18n'
import { type HilosRowDelete } from '@hilos/core/base'
import { HilosActionError } from '../../../HilosActionError.js'
import { HilosEditNotice } from '../../../HilosEditNotice.js'
import { HilosModal } from '../../../HilosModal.js'
import { LoadingButton } from '../../../LoadingButton.js'
import { useLookOnly } from '../../../hilosLookOnly.js'
import { useSignal } from '../../../useSignal.js'
import { useTrackedAction } from '../../../useTrackedAction.js'

/** What a language row or its card hands its confirmation. */
interface LanguageDeleteProps {
  remove: HilosRowDelete<HilosI18nLanguageDeleteTarget>
  context: HilosI18nLanguageContext
  actionName:
    | typeof HILOS_I18N_LANGUAGE_DELETE_ACTION
    | typeof HILOS_I18N_LANGUAGE_ROW_DELETE_ACTION
}

/** The common confirmation for a language row and its card, over the core window its opener creates. */
export function HilosI18nLanguageDelete(props: LanguageDeleteProps) {
  const target = useSignal(props.remove.target)
  const [opening, setOpening] = useState({ target, key: 0 })
  if (opening.target !== target) {
    setOpening({ target, key: opening.key + 1 })
  }
  // A replacement confirmation must not inherit an old runner or its late refusal.
  return target ? (
    <LanguageDelete key={opening.key} {...props} target={target} />
  ) : null
}

/**
 * Draw the snapshot taken on open while the core window follows the language.
 *
 * @param props The window, its opener's action and the snapshot.
 */
function LanguageDelete({
  remove,
  context,
  actionName,
  target,
}: LanguageDeleteProps & { target: HilosI18nLanguageDeleteTarget }) {
  const copy = HILOS_I18N_LANGUAGE_DELETE_COPY
  const open = useSignal(remove.openState)
  const saving = useSignal(remove.saving)
  const submitAvailable = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const action = useTrackedAction()
  const { locked } = useLookOnly()
  async function confirm(): Promise<void> {
    if (locked || !remove.canSubmit.get()) return
    // A dependency appearing after opening is judged by the server's live write door.
    const { deleteLanguage } = createHilosI18nLanguageDelete(
      context,
      actionName,
    )
    await remove.submit(
      (opened) => deleteLanguage(opened.languageId),
      (handle) => action.run(handle),
    )
  }
  return (
    <HilosModal
      open={open}
      title={copy.title(target.nativeName)}
      onClose={remove.close}
      busy={saving}
      initialFocus="dialog"
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="i18n-language-delete-cancel"
            onClick={requestClose}
          >
            {copy.cancel}
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            data-id="i18n-language-delete-confirm"
            onClick={() => void confirm()}
          >
            {copy.confirm}
          </LoadingButton>
        </>
      )}
    >
      <div data-id="i18n-language-delete-window">
        <div data-id="i18n-language-delete-error">
          <HilosActionError action={action} detailsTitle={copy.refusalTitle} />
        </div>
        <p>{copy.body}</p>
        <div className="alert alert-secondary small py-2 mb-0">{copy.note}</div>
        <HilosEditNotice
          kind={notice?.kind ?? null}
          text={notice?.text ?? ''}
          dataId="i18n-language-delete-notice"
        />
      </div>
    </HilosModal>
  )
}
