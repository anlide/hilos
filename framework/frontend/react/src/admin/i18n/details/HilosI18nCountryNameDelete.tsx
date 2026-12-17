import { useState, type ReactNode } from 'react'
import {
  HILOS_I18N_COUNTRY_NAME_DELETE_COPY,
  createHilosI18nCountryNameDelete,
  type HilosI18nCountryContext,
  type HilosI18nCountryNameDeleteTarget,
  type HilosI18nNameDeleteWindow,
} from '@hilos/core/admin/i18n'
import { HilosActionError } from '../../../HilosActionError.js'
import { HilosEditNotice } from '../../../HilosEditNotice.js'
import { HilosModal } from '../../../HilosModal.js'
import { LoadingButton } from '../../../LoadingButton.js'
import { useLookOnly } from '../../../hilosLookOnly.js'
import { useSignal } from '../../../useSignal.js'
import { useTrackedAction } from '../../../useTrackedAction.js'

/** What the names page hands its confirmation. */
interface NameDeleteProps {
  remove: HilosI18nNameDeleteWindow<HilosI18nCountryNameDeleteTarget>
  context: HilosI18nCountryContext
}

/** The frozen expected text and action survive their own deletion echo in the core window. */
export function HilosI18nCountryNameDelete(props: NameDeleteProps) {
  const target = useSignal(props.remove.target)
  const [opening, setOpening] = useState({ target, key: 0 })
  if (opening.target !== target) {
    setOpening({ target, key: opening.key + 1 })
  }
  // A replacement confirmation must not inherit an old runner or its late refusal.
  return target ? (
    <NameDelete key={opening.key} {...props} target={target} />
  ) : null
}

/**
 * Draw the name frozen on open while the core window follows the names row.
 *
 * @param props The window, the context and the snapshot.
 */
function NameDelete({
  remove,
  context,
  target,
}: NameDeleteProps & { target: HilosI18nCountryNameDeleteTarget }) {
  const copy = HILOS_I18N_COUNTRY_NAME_DELETE_COPY
  const open = useSignal(remove.openState)
  const saving = useSignal(remove.saving)
  const submitAvailable = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const live = useSignal(remove.live)
  const action = useTrackedAction()
  const { locked } = useLookOnly()
  async function confirm(): Promise<void> {
    if (locked || !remove.canSubmit.get()) return
    const { deleteName } = createHilosI18nCountryNameDelete(context)
    await remove.submit(deleteName, (handle) => action.run(handle))
  }
  function value(name: string): ReactNode {
    return name === '' ? (
      <>
        {copy.empty}
        <span className="visually-hidden">. {copy.emptyDescription}</span>
      </>
    ) : (
      name
    )
  }
  return (
    <HilosModal
      open={open}
      title={copy.title(target)}
      onClose={remove.close}
      busy={saving}
      initialFocus="dialog"
      actions={({ requestClose }) => (
        <>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving}
            data-id="i18n-country-name-delete-cancel"
            onClick={requestClose}
          >
            {copy.cancel}
          </button>
          <LoadingButton
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            data-id="i18n-country-name-delete-confirm"
            onClick={() => void confirm()}
          >
            {target.kind === 'base' ? copy.delete : copy.remove}
          </LoadingButton>
        </>
      )}
    >
      <div data-id="i18n-country-name-delete-window">
        <div data-id="i18n-country-name-delete-error">
          <HilosActionError action={action} detailsTitle={copy.refusalTitle} />
        </div>
        <p>
          {target.countryName} ({target.countryCode.toUpperCase()}) ·{' '}
          {target.inLanguageNativeName} ({target.inLanguageCode})
          {target.kind === 'override' && ` · ${target.localeCode}`}
        </p>
        <p>{target.kind === 'base' ? copy.baseBody : copy.overrideBody}</p>
        <div className="py-2 border-top border-bottom my-2 small text-break">
          <div>
            <span className="text-body-secondary me-1">{copy.current}</span>
            <span className="fw-semibold">{value(target.expectedName)}</span>
          </div>
          {target.kind === 'override' && (
            <div>
              <span className="text-body-secondary me-1">{copy.inherited}</span>
              <span className="fw-semibold">
                {value(live?.name ?? copy.missing)}
              </span>
            </div>
          )}
        </div>
        <div
          className={`alert small py-2 mb-0 ${target.kind === 'base' ? 'alert-warning' : 'alert-secondary'}`}
        >
          {target.kind === 'base' ? (
            <>
              <p>{copy.cascade}</p>
              <p className="mb-0">{copy.catalog}</p>
            </>
          ) : (
            copy.overrideNote
          )}
        </div>
        <HilosEditNotice
          kind={notice?.kind ?? null}
          text={notice?.text ?? ''}
          dataId="i18n-country-name-delete-notice"
        />
      </div>
    </HilosModal>
  )
}
