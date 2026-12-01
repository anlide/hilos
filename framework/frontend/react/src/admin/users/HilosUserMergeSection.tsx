import {
  HILOS_ACCOUNT_MERGE_WINDOW_COPY,
  HILOS_USER_MERGE_COPY,
} from '@hilos/core/admin/users'

/** A steady one-line place for the current merge stage and its read action. */
export function HilosUserMergeSection({
  status,
  onView,
}: {
  /** The current merge status, or null when no operation can be read. */
  status: string | null
  /** Open the existing observation window for the current operation. */
  onView: (() => void) | null
}) {
  const rowClass = 'alert alert-secondary mb-0 d-flex align-items-center gap-2'
  const actionClass = 'btn btn-sm btn-secondary flex-shrink-0 text-nowrap'

  return (
    <div
      className={`hilos-stack mb-2${status === null ? ' bg-body-tertiary rounded' : ''}`}
      data-id="hilos-user-merge"
    >
      <div className={`${rowClass} invisible`} aria-hidden="true" inert>
        <span className="flex-grow-1 text-truncate">
          {HILOS_USER_MERGE_COPY.releasing}
        </span>
        <span className={actionClass}>
          {HILOS_ACCOUNT_MERGE_WINDOW_COPY.view}
        </span>
      </div>
      {status !== null ? (
        <div className={rowClass}>
          <span
            className="flex-grow-1 text-truncate"
            data-id="hilos-user-merge-status"
          >
            {status}
          </span>
          {onView !== null ? (
            <button
              type="button"
              className={actionClass}
              data-id="hilos-user-merge-view"
              onClick={onView}
            >
              {HILOS_ACCOUNT_MERGE_WINDOW_COPY.view}
            </button>
          ) : null}
        </div>
      ) : null}
    </div>
  )
}
