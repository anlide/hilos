import { useState } from 'react'
import {
  HILOS_I18N_COUNTRY_DELETE_COPY,
  hilosI18nCountryDeleteLabel,
  type HilosI18nCountryDeleteTarget,
} from '@hilos/core/admin/i18n'
import { type ActionHandle, type HilosRowDelete } from '@hilos/core/base'
import { HilosActionError } from '../../../HilosActionError.js'
import { HilosEditNotice } from '../../../HilosEditNotice.js'
import { HilosModal } from '../../../HilosModal.js'
import { LoadingButton } from '../../../LoadingButton.js'
import { useLookOnly } from '../../../hilosLookOnly.js'
import { useSignal } from '../../../useSignal.js'
import { useTrackedAction } from '../../../useTrackedAction.js'

/** What a country row or its card hands its confirmation: the window and its page's sender. */
interface CountryDeleteProps {
  remove: HilosRowDelete<HilosI18nCountryDeleteTarget>
  deleteCountry: (countryId: number) => ActionHandle
}

/** Both entry points keep their target in the core window their opener creates. */
export function HilosI18nCountryDelete(props: CountryDeleteProps) {
  const target = useSignal(props.remove.target)
  const [opening, setOpening] = useState({ target, key: 0 })
  if (opening.target !== target) {
    setOpening({ target, key: opening.key + 1 })
  }
  // A replacement confirmation must not inherit an old runner or its late refusal.
  return target ? (
    <CountryDelete key={opening.key} {...props} target={target} />
  ) : null
}

/**
 * Draw the snapshot taken on open while the core window follows the country.
 *
 * @param props The window, its opener's sender and the snapshot.
 */
function CountryDelete({
  remove,
  deleteCountry,
  target,
}: CountryDeleteProps & { target: HilosI18nCountryDeleteTarget }) {
  const copy = HILOS_I18N_COUNTRY_DELETE_COPY
  const open = useSignal(remove.openState)
  const saving = useSignal(remove.saving)
  const submitAvailable = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const action = useTrackedAction()
  const { locked } = useLookOnly()
  async function confirm(): Promise<void> {
    if (locked || !remove.canSubmit.get()) return
    // A later dependency hint leaves this door open for the server's verdict.
    await remove.submit(
      (opened) => deleteCountry(opened.countryId),
      (handle) => action.run(handle),
    )
  }
  return (
    <HilosModal
      open={open}
      title={copy.title(hilosI18nCountryDeleteLabel(target))}
      onClose={remove.close}
      busy={saving}
      initialFocus="dialog"
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="i18n-country-delete-cancel"
            onClick={requestClose}
          >
            {copy.cancel}
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            data-id="i18n-country-delete-confirm"
            onClick={() => void confirm()}
          >
            {copy.confirm}
          </LoadingButton>
        </>
      )}
    >
      <div data-id="i18n-country-delete-window">
        <div data-id="i18n-country-delete-error">
          <HilosActionError action={action} detailsTitle={copy.refusalTitle} />
        </div>
        <p>{copy.body}</p>
        <div className="alert alert-warning small py-2 mb-0">{copy.note}</div>
        <HilosEditNotice
          kind={notice?.kind ?? null}
          text={notice?.text ?? ''}
          dataId="i18n-country-delete-notice"
        />
      </div>
    </HilosModal>
  )
}
