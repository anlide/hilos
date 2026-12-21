import { useCallback, useRef } from 'react'
import {
  HilosActionError,
  HilosEditNotice,
  HilosModal,
  LoadingButton,
  useLookOnly,
  useSignal,
  useTrackedAction,
} from '@hilos/react/base'

import {
  CATEGORY_PRODUCTS_REASON,
  type CategoryDelete,
} from './categoryDelete.js'

const DELETE_PRODUCTS_REASON_ID = 'admin-categories-delete-products-reason'
const DELETE_GONE_ID = 'admin-categories-delete-gone'

/**
 * Park focus before this layer's Cancel or Close becomes natively disabled.
 *
 * @param cancel The active layer's Cancel button.
 */
function parkClosingControl(cancel: HTMLButtonElement | null): void {
  if (!cancel) return
  const dialog = cancel.closest<HTMLElement>('[role="dialog"]')
  const focused = cancel.ownerDocument.activeElement
  if (
    dialog &&
    focused?.closest('[role="dialog"]') === dialog &&
    (focused === cancel || focused.matches('[data-id="modal-close"]'))
  ) {
    dialog.focus({ preventScroll: true })
  }
}

/** Reserve the products explanation's space and announce it in the active modal. */
function CategoryProductsReason({
  id,
  visible,
  announce = visible,
}: {
  id: string
  visible: boolean
  announce?: boolean
}) {
  return (
    <>
      <div className={`mt-2 mb-0${visible ? '' : ' bg-body-tertiary rounded'}`}>
        <p
          id={id}
          className={`mb-0 small text-body-secondary${visible ? '' : ' invisible'}`}
          aria-hidden={!visible}
        >
          {CATEGORY_PRODUCTS_REASON}
        </p>
      </div>
      <span className="visually-hidden" role="status" aria-live="polite">
        {announce ? CATEGORY_PRODUCTS_REASON : ''}
      </span>
    </>
  )
}

/** Props for {@link CategoryDeleteModal}. */
export interface CategoryDeleteModalProps {
  readonly remove: CategoryDelete
}

/**
 * One opening of Delete category over the focused row of the categories table.
 *
 * @param props Modal controller for the current category delete opening.
 */
export function CategoryDeleteModal({ remove }: CategoryDeleteModalProps) {
  const target = useSignal(remove.target)
  const saving = useSignal(remove.saving)
  const submitAvailable = useSignal(remove.submitAvailable)
  const notice = useSignal(remove.notice)
  const hasProducts = useSignal(remove.hasProducts)
  const { locked } = useLookOnly()
  const deletion = useTrackedAction({
    isCurrent: () => target !== null && remove.target.get() === target,
  })
  const cancelButton = useRef<HTMLButtonElement | null>(null)
  const confirmButton = useRef<HTMLButtonElement>(null)
  const confirmHadFocus = useRef(false)
  const confirmAvailable = submitAvailable && !locked

  // A live change can disable a focused confirmation. Return focus to an
  // available control in the same dialog after the new eligibility commits.
  const cancelRef = useCallback(
    (cancel: HTMLButtonElement | null) => {
      cancelButton.current = cancel
      if (!cancel) return
      if (!confirmAvailable && confirmHadFocus.current) {
        const destination = cancel.matches(':disabled')
          ? cancel.closest<HTMLElement>('[role="dialog"]')
          : cancel
        destination?.focus({ preventScroll: true })
      }
      confirmHadFocus.current = false
      return () => {
        confirmHadFocus.current =
          confirmAvailable &&
          cancel.ownerDocument.activeElement === confirmButton.current
      }
    },
    [confirmAvailable],
  )

  if (target === null) return null

  return (
    <HilosModal
      open
      title="Delete category?"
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
            data-id="admin-categories-delete-cancel"
            onClick={requestClose}
          >
            Cancel
          </button>
          <LoadingButton
            ref={confirmButton}
            className="btn-danger"
            loading={saving}
            disabled={!submitAvailable}
            aria-describedby={
              hasProducts
                ? DELETE_PRODUCTS_REASON_ID
                : notice !== null
                  ? DELETE_GONE_ID
                  : undefined
            }
            data-id="admin-categories-delete-confirm"
            onClick={() => {
              if (!locked && remove.canSubmit.get()) {
                parkClosingControl(cancelButton.current)
                void remove.submit(deletion.run)
              }
            }}
          >
            Delete category
          </LoadingButton>
        </>
      )}
    >
      <div data-id="admin-categories-delete">
        <HilosActionError
          action={deletion}
          detailsTitle="Couldn't delete the category"
        />
        <p className="mb-0">
          Permanently delete{' '}
          <strong className="text-break">{target.name}</strong>?
        </p>
        <CategoryProductsReason
          id={DELETE_PRODUCTS_REASON_ID}
          visible={hasProducts}
        />
        <div id={DELETE_GONE_ID}>
          <HilosEditNotice
            kind={notice?.kind ?? null}
            text={notice?.text ?? ''}
            dataId={DELETE_GONE_ID}
          />
        </div>
      </div>
    </HilosModal>
  )
}
