// HilosI18nCountryDelete — the one delete confirmation of a country, opened
// from a countries-table row (the row in focus) or from the main card (its page
// datum). Its core window, which the opener creates
// (createHilosI18nCountryDeleteWindow), fixes the target — the code and the
// label — at the moment it opens, and follows the live source after that: a
// country gone while the window stands idle is said in the notice row and
// blocks the confirm — and so does a change to what it names, as a conflict —
// until the window is opened again, and the window stays open until it is
// closed by hand. Its own deletion is different: the echo that takes the source
// away while the action is in flight says nothing, the window keeps its target
// and its action, and only `::success` closes it and tells the page — a card
// returns to the list from there. The dependency verdict that opened it is a
// hint; the server checks again when the action runs, and its refusal stays in
// the reserved row. A viewer of the admin view mode opens and reads the window,
// while the confirm stands disabled. Bootstrap classes only (styling-rules.md).
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  HILOS_I18N_COUNTRY_DELETE_COPY,
  hilosI18nCountryDeleteLabel,
} from '@hilos/core/admin/i18n'
import type { HilosI18nCountryDeleteTarget } from '@hilos/core/admin/i18n'
import {
  subscribeSignal,
  type ActionHandle,
  type HilosRowDelete,
  type HilosRowDeleteNotice,
} from '@hilos/core/base'

import {
  HilosActionError,
  HilosEditNotice,
  HilosModal,
  LoadingButton,
  createHilosTrackedAction,
  injectLookOnly,
  mirrorHilosSignal,
} from '@hilos/angular/base'

/** The shared delete confirmation of a country row and of its card. */
@Component({
  selector: 'hilos-i18n-country-delete',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosEditNotice, HilosModal, LoadingButton],
  template: `
    <hilos-modal
      [open]="open()"
      (openChange)="$event || remove().close()"
      [title]="copy.title(label())"
      [busy]="saving()"
      initialFocus="dialog"
    >
      <div data-id="i18n-country-delete-window">
        <div data-id="i18n-country-delete-error">
          <hilos-action-error
            [action]="action()"
            [detailsTitle]="copy.refusalTitle"
          />
        </div>
        <p>{{ copy.body }}</p>
        <div class="alert alert-warning small py-2 mb-0">{{ copy.note }}</div>
        <hilos-edit-notice
          [kind]="notice()?.kind ?? null"
          [text]="notice()?.text ?? ''"
          dataId="i18n-country-delete-notice"
        />
      </div>
      <ng-template #modalActions let-requestClose="requestClose">
        <button
          type="button"
          class="btn btn-secondary"
          [disabled]="saving()"
          data-id="i18n-country-delete-cancel"
          (click)="requestClose()"
        >
          {{ copy.cancel }}
        </button>
        <button
          hilosLoadingButton
          class="btn-danger"
          [loading]="saving()"
          [disabled]="!submitAvailable()"
          data-id="i18n-country-delete-confirm"
          (click)="confirm()"
        >
          {{ copy.confirm }}
        </button>
      </ng-template>
    </hilos-modal>
  `,
})
export class HilosI18nCountryDelete {
  /** The window its opener creates over the countries table or the card. */
  readonly remove =
    input.required<HilosRowDelete<HilosI18nCountryDeleteTarget>>()
  /** The delete action of the page that opens the window. */
  readonly deleteCountry = input.required<(countryId: number) => ActionHandle>()

  protected readonly copy = HILOS_I18N_COUNTRY_DELETE_COPY
  protected readonly open = signal(false)
  protected readonly target = signal<HilosI18nCountryDeleteTarget | null>(null)
  protected readonly saving = signal(false)
  protected readonly submitAvailable = signal(false)
  protected readonly notice = signal<HilosRowDeleteNotice | null>(null)
  protected readonly action = signal(createHilosTrackedAction())
  protected readonly label = computed(() => {
    const target = this.target()

    return target === null ? '' : hilosI18nCountryDeleteLabel(target)
  })
  private readonly lookOnly = injectLookOnly()

  constructor() {
    effect((onCleanup) => {
      const window = this.remove()
      const off = [
        mirrorHilosSignal(window.openState, this.open),
        mirrorHilosSignal(window.target, this.target),
        mirrorHilosSignal(window.saving, this.saving),
        mirrorHilosSignal(window.submitAvailable, this.submitAvailable),
        mirrorHilosSignal(window.notice, this.notice),
        // A replacement confirmation must not inherit an old runner or its
        // late refusal.
        subscribeSignal(window.target, () =>
          this.action.set(createHilosTrackedAction()),
        ),
      ]
      onCleanup(() => {
        for (const stop of off) stop()
      })
    })
  }

  protected async confirm(): Promise<void> {
    const window = this.remove()
    if (this.lookOnly.locked() || !window.canSubmit.get()) return
    // A later dependency hint leaves this door open for the server's verdict.
    const action = this.action()
    const deleteCountry = this.deleteCountry()
    await window.submit(
      (opened) => deleteCountry(opened.countryId),
      (handle) => action.run(handle),
    )
  }
}
