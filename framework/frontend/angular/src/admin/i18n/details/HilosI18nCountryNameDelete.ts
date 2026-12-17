// HilosI18nCountryNameDelete — the delete confirmation of a country's name in a
// language: the base name, which takes its locale corrections with it, or one
// correction, whose locale then inherits the base again. Where the built-in
// catalog knows the country's name in that language, deleting the base brings
// the catalog's name back at once, unlocked. Its core window, which the names
// page creates, fixes the codes, the labels and the literal value it removes at
// the moment it opens — the server deletes only that value — and follows the
// live row after that: a name gone while the window stands idle is said in the
// notice row and blocks the confirm — and so does a change to what it names, as
// a conflict — until the window is opened again, and the window stays open
// until it is closed by hand. Its own deletion is different: the echo that
// takes the name away while the action is in flight says nothing, the window
// keeps its target and its action, and only `::success` closes it. An empty
// value is a saved one and is said so. The page reads whether the deletion is
// in flight off the core window, so the edit window does not take the row's
// focus from under it. A viewer of the admin view mode opens and reads the
// window, while the confirm stands disabled. Bootstrap classes only
// (styling-rules.md).
import { NgTemplateOutlet } from '@angular/common'
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  HILOS_I18N_COUNTRY_NAME_DELETE_COPY,
  createHilosI18nCountryNameDelete,
} from '@hilos/core/admin/i18n'
import type {
  HilosI18nCountryContext,
  HilosI18nCountryNameDeleteTarget,
  HilosI18nNameDeleteWindow,
  HilosI18nNameRow,
} from '@hilos/core/admin/i18n'
import { subscribeSignal, type HilosRowDeleteNotice } from '@hilos/core/base'

import {
  HilosActionError,
  HilosEditNotice,
  HilosModal,
  LoadingButton,
  createHilosTrackedAction,
  injectLookOnly,
  mirrorHilosSignal,
} from '@hilos/angular/base'

/** The delete confirmation of a base name or of one locale correction. */
@Component({
  selector: 'hilos-i18n-country-name-delete',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosActionError,
    HilosEditNotice,
    HilosModal,
    LoadingButton,
    NgTemplateOutlet,
  ],
  template: `
    <hilos-modal
      [open]="open()"
      (openChange)="$event || remove().close()"
      [title]="title()"
      [busy]="saving()"
      initialFocus="dialog"
    >
      @if (opened(); as held) {
        <div data-id="i18n-country-name-delete-window">
          <div data-id="i18n-country-name-delete-error">
            <hilos-action-error
              [action]="action()"
              [detailsTitle]="copy.refusalTitle"
            />
          </div>
          <p>
            <span
              >{{ held.countryName }} ({{ held.countryCode.toUpperCase() }}) ·
            </span>
            <span
              >{{ held.inLanguageNativeName }} ({{ held.inLanguageCode }})</span
            >
            @if (held.kind === 'override') {
              <span> · {{ held.localeCode }}</span>
            }
          </p>
          <p>{{ held.kind === 'base' ? copy.baseBody : copy.overrideBody }}</p>
          <div class="py-2 border-top border-bottom my-2 small text-break">
            <div>
              <span class="text-body-secondary me-1">{{ copy.current }}</span>
              <ng-container
                [ngTemplateOutlet]="value"
                [ngTemplateOutletContext]="{ $implicit: held.expectedName }"
              />
            </div>
            @if (held.kind === 'override') {
              <div>
                <span class="text-body-secondary me-1">{{
                  copy.inherited
                }}</span>
                @if (live()?.name === '') {
                  <ng-container
                    [ngTemplateOutlet]="value"
                    [ngTemplateOutletContext]="{ $implicit: '' }"
                  />
                } @else {
                  <span class="fw-semibold">{{
                    live()?.name ?? copy.missing
                  }}</span>
                }
              </div>
            }
          </div>
          <div
            [class]="
              'alert small py-2 mb-0 ' +
              (held.kind === 'base' ? 'alert-warning' : 'alert-secondary')
            "
          >
            @if (held.kind === 'base') {
              <p>{{ copy.cascade }}</p>
              <p class="mb-0">{{ copy.catalog }}</p>
            } @else {
              {{ copy.overrideNote }}
            }
          </div>
          <hilos-edit-notice
            [kind]="notice()?.kind ?? null"
            [text]="notice()?.text ?? ''"
            dataId="i18n-country-name-delete-notice"
          />
        </div>
      }
      <ng-template #modalActions let-requestClose="requestClose">
        <button
          type="button"
          class="btn btn-secondary"
          [disabled]="saving()"
          data-id="i18n-country-name-delete-cancel"
          (click)="requestClose()"
        >
          {{ copy.cancel }}
        </button>
        <button
          hilosLoadingButton
          class="btn-danger"
          [loading]="saving()"
          [disabled]="!submitAvailable()"
          data-id="i18n-country-name-delete-confirm"
          (click)="confirm()"
        >
          {{ opened()?.kind === 'base' ? copy.delete : copy.remove }}
        </button>
      </ng-template>
    </hilos-modal>
    <ng-template #value let-name>
      @if (name === '') {
        <span class="fw-semibold"
          >{{ copy.empty
          }}<span class="visually-hidden"
            >. {{ copy.emptyDescription }}</span
          ></span
        >
      } @else {
        <span class="fw-semibold">{{ name }}</span>
      }
    </ng-template>
  `,
})
export class HilosI18nCountryNameDelete {
  /** The window the names page creates over its table and the country card. */
  readonly remove =
    input.required<
      HilosI18nNameDeleteWindow<HilosI18nCountryNameDeleteTarget>
    >()
  /** The project context whose action lifecycle the deletion runs on. */
  readonly context = input.required<HilosI18nCountryContext>()

  protected readonly copy = HILOS_I18N_COUNTRY_NAME_DELETE_COPY
  protected readonly open = signal(false)
  protected readonly opened = signal<HilosI18nCountryNameDeleteTarget | null>(
    null,
  )
  protected readonly saving = signal(false)
  protected readonly submitAvailable = signal(false)
  protected readonly notice = signal<HilosRowDeleteNotice | null>(null)
  protected readonly action = signal(createHilosTrackedAction())
  /** The names row as it stands now: the base name a correction falls back to. */
  protected readonly live = signal<HilosI18nNameRow | undefined>(undefined)
  protected readonly title = computed(() => {
    const held = this.opened()

    return held === null ? '' : this.copy.title(held)
  })
  private readonly lookOnly = injectLookOnly()

  constructor() {
    effect((onCleanup) => {
      const window = this.remove()
      const off = [
        mirrorHilosSignal(window.openState, this.open),
        mirrorHilosSignal(window.target, this.opened),
        mirrorHilosSignal(window.saving, this.saving),
        mirrorHilosSignal(window.submitAvailable, this.submitAvailable),
        mirrorHilosSignal(window.notice, this.notice),
        mirrorHilosSignal(window.live, this.live),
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
    const action = this.action()
    const { deleteName } = createHilosI18nCountryNameDelete(this.context())
    await window.submit(deleteName, (handle) => action.run(handle))
  }
}
