import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  computed,
  effect,
  input,
  signal,
  viewChild,
  type Signal,
} from '@angular/core'
import {
  HILOS_CHANGE_LOG_BATCH_RETURN_COPY,
  type HilosChangeLogBatchReturn,
} from '@hilos/core/admin/change-log'
import { hilosToasts, type ReadonlySignal } from '@hilos/core/base'
import {
  HilosActionError,
  HilosEditNotice,
  HilosModal,
  LoadingButton,
  createHilosTrackedAction,
  injectLookOnly,
  mirrorHilosSignal,
  type HilosTrackedAction,
} from '@hilos/angular/base'

/** Confirm the return of an archived batch. */
@Component({
  selector: 'hilos-change-log-batch-return-modal',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosEditNotice, HilosModal, LoadingButton],
  template: `
    <hilos-modal
      [open]="view.open()"
      [title]="title()"
      [busy]="view.saving()"
      initialFocus="dialog"
      (openChange)="confirmation().close()"
    >
      @if (view.target(); as target) {
        <div data-id="hilos-change-log-batch-return">
          <div data-id="hilos-change-log-batch-return-error">
            <hilos-action-error
              [action]="view.action()"
              [detailsTitle]="copy.refusalTitle"
            />
          </div>
          <p class="mb-2">{{ copy.body(target.records, target.weight) }}</p>
          <p class="alert alert-secondary small py-2 mb-2">{{ copy.alert }}</p>
          <p class="small text-body-secondary mb-0">{{ copy.note }}</p>
          <hilos-edit-notice
            [kind]="view.notice()?.kind ?? null"
            [text]="view.notice()?.text ?? ''"
            dataId="hilos-change-log-batch-return-notice"
          />
        </div>
      }
      <ng-template #modalActions let-requestClose="requestClose">
        <button
          #cancelButton
          type="button"
          class="btn btn-outline-secondary"
          [disabled]="view.saving()"
          data-id="hilos-change-log-batch-return-cancel"
          (click)="requestClose()"
        >
          {{ copy.cancel }}
        </button>
        <button
          #confirmButton
          hilosLoadingButton
          class="btn-primary"
          [loading]="view.saving()"
          [disabled]="!view.submitAvailable()"
          data-id="hilos-change-log-batch-return-confirm"
          (click)="view.submit()"
        >
          {{ copy.confirm }}
        </button>
      </ng-template>
    </hilos-modal>
  `,
})
export class HilosChangeLogBatchReturnModal {
  /** The page-owned confirmation for this batch action. */
  readonly confirmation = input.required<HilosChangeLogBatchReturn>()

  protected readonly copy = HILOS_CHANGE_LOG_BATCH_RETURN_COPY
  private readonly confirmButton = viewChild('confirmButton', {
    read: ElementRef<HTMLButtonElement>,
  })
  private readonly cancelButton = viewChild('cancelButton', {
    read: ElementRef<HTMLButtonElement>,
  })
  protected readonly view = batchConfirmationView(
    this.confirmation,
    this.confirmButton,
    this.cancelButton,
  )

  protected title(): string {
    const target = this.view.target()
    return target ? this.copy.title(target.label) : ''
  }
}

type BatchConfirmation<T> = Pick<
  HilosChangeLogBatchReturn,
  'openState' | 'saving' | 'submitAvailable' | 'canSubmit' | 'notice' | 'submit'
> & { readonly target: ReadonlySignal<T | null> }

type ButtonRef = Signal<ElementRef<HTMLButtonElement> | undefined>

/** Bind the Archive dialogs to their respective controllers and action attempts. */
export function batchConfirmationView<T>(
  confirmation: Signal<BatchConfirmation<T>>,
  confirmButton: ButtonRef,
  cancelButton: ButtonRef,
  errorMessage?: (action: HilosTrackedAction) => string | null,
) {
  const lookOnly = injectLookOnly()
  const open = signal(false)
  const target = signal<T | null>(null)
  const saving = signal(false)
  const submitAvailable = signal(false)
  const notice = signal<ReturnType<BatchConfirmation<T>['notice']['get']>>(null)
  // Refusals belong beside the confirmation; a closed opening's refusal is
  // toasted instead.
  const createAction = (): HilosTrackedAction => {
    const tracked = createHilosTrackedAction({
      toast: false,
      isCurrent: () => action() === attempt && confirmation().openState.get(),
    })
    const attempt: HilosTrackedAction =
      errorMessage === undefined
        ? tracked
        : { ...tracked, error: computed(() => errorMessage(tracked)) }
    return attempt
  }
  const action = signal(createAction())
  const confirmAvailable = computed(
    () => submitAvailable() && !lookOnly.locked(),
  )

  effect((onCleanup) => {
    const controller = confirmation()
    const stops = [
      mirrorHilosSignal(controller.target, {
        set(value) {
          target.set(value)
          action.set(createAction())
        },
      }),
      mirrorHilosSignal(controller.openState, open),
      mirrorHilosSignal(controller.saving, saving),
      mirrorHilosSignal(controller.submitAvailable, submitAvailable),
      mirrorHilosSignal(controller.notice, notice),
    ]
    onCleanup(() => {
      for (const stop of stops) stop()
    })
  })

  // Move focus before the child button applies native disabled.
  effect(() => {
    if (!open() || confirmAvailable()) return
    const confirm = confirmButton()?.nativeElement
    if (!confirm || confirm.ownerDocument.activeElement !== confirm) return

    const cancel = cancelButton()?.nativeElement
    const next =
      !saving() && cancel && !cancel.matches(':disabled')
        ? cancel
        : confirm.closest<HTMLElement>('[role="dialog"]')
    next?.focus({ preventScroll: true })
  })

  async function submit(): Promise<void> {
    const controller = confirmation()
    if (lookOnly.locked() || !controller.canSubmit.get()) return
    const attempt = action()
    await controller.submit(async (handle) => {
      const success = await attempt.run(handle)
      if (success) {
        const { message } = await handle.done
        if (message !== undefined) {
          hilosToasts.push(message, { severity: 'success' })
        }
      }
      return success
    })
  }

  return { open, target, saving, submitAvailable, notice, action, submit }
}
