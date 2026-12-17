import { useState } from 'react'
import {
  HILOS_I18N_LOCALE_DELETE_COPY,
  type HilosI18nLocaleDeleteTarget,
} from '@hilos/core/admin/i18n'
import { type ActionHandle, type HilosRowDelete } from '@hilos/core/base'
import { HilosActionError } from '../../../HilosActionError.js'
import { HilosEditNotice } from '../../../HilosEditNotice.js'
import { HilosModal } from '../../../HilosModal.js'
import { LoadingButton } from '../../../LoadingButton.js'
import { useLookOnly } from '../../../hilosLookOnly.js'
import { useSignal } from '../../../useSignal.js'
import { useTrackedAction } from '../../../useTrackedAction.js'

/** What the locales page hands its confirmation: the window and the locale sender. */
interface LocaleDeleteProps {
  remove: HilosRowDelete<HilosI18nLocaleDeleteTarget>
  deleteLocale: (
    languageId: number,
    countryId: number | null,
    localeId: number,
  ) => ActionHandle
}

/** The target and tracked action outlive the locale's own deletion echo in the core window. */
export function HilosI18nLocaleDelete(props: LocaleDeleteProps) {
  const target = useSignal(props.remove.target)
  const [opening, setOpening] = useState({ target, key: 0 })
  if (opening.target !== target) {
    setOpening({ target, key: opening.key + 1 })
  }
  // A replacement confirmation must not inherit an old runner or its late refusal.
  return target ? (
    <LocaleDelete key={opening.key} {...props} target={target} />
  ) : null
}

/**
 * Draw the labels frozen on open while the core window follows the locale.
 *
 * @param props The window, the sender and the snapshot.
 */
function LocaleDelete({
  remove,
  deleteLocale,
  target,
}: LocaleDeleteProps & { target: HilosI18nLocaleDeleteTarget }) {
  const copy = HILOS_I18N_LOCALE_DELETE_COPY
  const open = useSignal(remove.openState)
  const saving = useSignal(remove.saving)
  const submitAvailable = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const action = useTrackedAction()
  const { locked } = useLookOnly()
  async function confirm(): Promise<void> {
    if (locked || !remove.canSubmit.get()) return
    await remove.submit(
      (opened) =>
        deleteLocale(opened.languageId, opened.countryId, opened.localeId),
      (handle) => action.run(handle),
    )
  }
  return (
    <HilosModal
      open={open}
      title={copy.title(target.nativeName, target.countryLabel)}
      onClose={remove.close}
      busy={saving}
      initialFocus="dialog"
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="i18n-locale-delete-cancel"
            onClick={requestClose}
          >
            {copy.cancel}
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            data-id="i18n-locale-delete-confirm"
            onClick={() => void confirm()}
          >
            {copy.confirm}
          </LoadingButton>
        </>
      )}
    >
      <div data-id="i18n-locale-delete-window">
        <div data-id="i18n-locale-delete-error">
          <HilosActionError action={action} detailsTitle={copy.refusalTitle} />
        </div>
        <p>{copy.body(target.languageCode, target.countryCode)}</p>
        <div className="alert alert-warning small py-2 mb-0">{copy.note}</div>
        <HilosEditNotice
          kind={notice?.kind ?? null}
          text={notice?.text ?? ''}
          dataId="i18n-locale-delete-notice"
        />
      </div>
    </HilosModal>
  )
}
