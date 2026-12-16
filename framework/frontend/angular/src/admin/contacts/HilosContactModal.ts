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
  HILOS_CONTACT_ADD_COPY,
  type HilosAdminContactsState,
  type HilosContactAdd,
  type HilosContactAddDraft,
  type HilosContactEdit,
} from '@hilos/core/admin/contacts'
import { computedSignal, type RowEditNoticeKind } from '@hilos/core/base'
import {
  ConflictActions,
  HilosActionError,
  HilosEditNotice,
  HilosModal,
  LoadingButton,
  injectLookOnly,
  mirrorHilosSignal,
} from '@hilos/angular/base'

import { createContactsDialogAction } from './contactsDialogAction.js'

interface ContactFormView {
  editing: boolean
  draft: HilosContactAddDraft
  dirty: boolean
  saving: boolean
  available: boolean
  saveLabel: string
  notice: { kind: RowEditNoticeKind; text: string } | null
}

/** The shared form for adding a contact or editing a live one. */
@Component({
  selector: 'hilos-contact-modal',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    ConflictActions,
    HilosActionError,
    HilosEditNotice,
    HilosModal,
    LoadingButton,
    NgTemplateOutlet,
  ],
  template: `
    @if (view(); as form) {
      @let draft = form.draft;
      @let type = selectedType();
      @let missingBlock = blockDeleted();
      <hilos-modal
        [open]="true"
        (openChange)="$event || close()"
        [title]="form.editing ? 'Edit contact' : copy.title"
        [busy]="form.saving"
        [confirmOnClose]="form.dirty"
      >
        <div data-id="hilos-contact-modal">
          <div data-id="hilos-contact-modal-error">
            <hilos-action-error
              [action]="action()"
              [detailsTitle]="
                form.editing ? editRefusalTitle : copy.detailsTitle
              "
            />
          </div>
          <form id="hilos-contact-modal-form" (submit)="submit($event)">
            <div class="mb-3">
              <label class="form-label" for="hilos-contact-modal-type">
                {{ copy.typeLabel }}
              </label>
              <select
                #typeSelect
                id="hilos-contact-modal-type"
                class="form-select"
                data-id="hilos-contact-modal-type"
                data-autofocus
                (change)="changeType(typeSelect.value)"
              >
                @if (!type) {
                  <option [value]="draft.type" [selected]="true" disabled>
                    {{ draft.type }}
                  </option>
                }
                @for (
                  option of content()?.contactTypes ?? [];
                  track option.key
                ) {
                  <option
                    [value]="option.key"
                    [selected]="draft.type === option.key"
                  >
                    {{ option.label }}
                  </option>
                }
              </select>
            </div>

            <div class="mb-3">
              <label class="form-label" for="hilos-contact-modal-value">
                {{ copy.valueLabel }}
              </label>
              <div class="input-group">
                @if (type) {
                  <span class="input-group-text">
                    <i
                      [class]="'bi ' + type.icon"
                      aria-hidden="true"
                      data-id="hilos-contact-modal-value-icon"
                    ></i>
                  </span>
                }
                <input
                  #valueInput
                  id="hilos-contact-modal-value"
                  type="text"
                  class="form-control"
                  [value]="draft.value"
                  [attr.aria-describedby]="
                    type ? 'hilos-contact-modal-value-hint' : null
                  "
                  data-id="hilos-contact-modal-value"
                  (input)="changeValue(valueInput.value)"
                />
              </div>
              @if (type) {
                <div
                  id="hilos-contact-modal-value-hint"
                  class="form-text"
                  data-id="hilos-contact-modal-value-hint"
                >
                  {{ type.hint }}
                </div>
              }
            </div>

            <div class="mb-3">
              <label class="form-label" for="hilos-contact-modal-label">
                {{ copy.labelLabel }}
              </label>
              <input
                #labelInput
                id="hilos-contact-modal-label"
                type="text"
                class="form-control"
                [value]="draft.label"
                aria-describedby="hilos-contact-modal-label-hint"
                data-id="hilos-contact-modal-label"
                (input)="changeLabel(labelInput.value)"
              />
              <div
                id="hilos-contact-modal-label-hint"
                class="form-text"
                data-id="hilos-contact-modal-label-hint"
              >
                {{ copy.labelHint }}
              </div>
            </div>

            <div class="mb-2">
              <label class="form-label" for="hilos-contact-modal-block">
                {{ copy.blockLabel }}
              </label>
              <select
                #blockSelect
                id="hilos-contact-modal-block"
                class="form-select"
                data-id="hilos-contact-modal-block"
                (change)="changeBlock(blockSelect.value)"
              >
                @if (missingBlock) {
                  <option
                    [value]="draft.blockId"
                    [selected]="true"
                    disabled
                    data-id="hilos-contact-modal-deleted-block"
                  >
                    {{ copy.deletedBlockLabel }}
                  </option>
                }
                <!-- Keep option nodes in place when live blocks reorder. -->
                @for (block of content()?.blocks ?? []; track $index) {
                  <option
                    [value]="block.id"
                    [selected]="draft.blockId === block.id"
                  >
                    {{ block.title }}
                  </option>
                }
              </select>
            </div>
          </form>
          <hilos-edit-notice
            [kind]="notice()?.kind ?? null"
            [text]="notice()?.text ?? ''"
            dataId="hilos-contact-modal-block-notice"
          />
        </div>

        <ng-template #modalActions let-requestClose="requestClose">
          <ng-template #cancel>
            <button
              type="button"
              class="btn btn-secondary"
              [disabled]="form.saving"
              data-id="hilos-contact-modal-cancel"
              (click)="requestClose()"
            >
              {{ copy.cancelLabel }}
            </button>
          </ng-template>
          <ng-template #save let-disabled="disabled">
            <button
              hilosLoadingButton
              class="btn-primary"
              type="submit"
              form="hilos-contact-modal-form"
              [loading]="form.saving"
              [disabled]="disabled"
              data-id="hilos-contact-modal-submit"
            >
              {{ form.saveLabel }}
            </button>
          </ng-template>
          @if (form.editing) {
            <div
              hilosConflictActions
              [conflict]="form.notice?.kind === 'conflict'"
              [disableSave]="!form.available"
              [saveLabel]="form.saveLabel"
              (acceptMine)="edit().keepMine()"
              (acceptTheirs)="edit().takeTheirs()"
            >
              <ng-template #cancelButton>
                <ng-container [ngTemplateOutlet]="cancel" />
              </ng-template>
              <ng-template #saveButton let-disabled="disabled">
                <ng-container
                  [ngTemplateOutlet]="save"
                  [ngTemplateOutletContext]="{ disabled }"
                />
              </ng-template>
            </div>
          } @else {
            <ng-container [ngTemplateOutlet]="cancel" />
            <ng-container
              [ngTemplateOutlet]="save"
              [ngTemplateOutletContext]="{ disabled: !form.available }"
            />
          }
        </ng-template>
      </hilos-modal>
    }
  `,
})
export class HilosContactModal {
  readonly add = input.required<HilosContactAdd>()
  readonly edit = input.required<HilosContactEdit>()
  readonly content = input.required<HilosAdminContactsState | null>()

  protected readonly copy = HILOS_CONTACT_ADD_COPY
  protected readonly editRefusalTitle = "Couldn't save the contact"
  protected readonly view = signal<ContactFormView | null>(null)
  protected readonly selectedType = computed(() => {
    const key = this.view()?.draft.type
    return this.content()?.contactTypes.find((type) => type.key === key)
  })
  protected readonly blockDeleted = computed(() => {
    const blockId = this.view()?.draft.blockId
    return (
      blockId != null &&
      !this.content()?.blocks.some((block) => block.id === blockId)
    )
  })
  protected readonly notice = computed<ContactFormView['notice']>(() => {
    const form = this.view()
    if (!form) return null
    if (!this.blockDeleted() || form.notice?.kind === 'deleted') {
      return form.notice
    }
    const text = form.editing
      ? 'The selected block was deleted. Choose another block to save this contact.'
      : this.copy.deletedBlockNotice
    if (form.notice?.kind === 'conflict') {
      return { kind: 'conflict', text: text + ' ' + form.notice.text }
    }
    return { kind: 'deleted', text }
  })

  private readonly lookOnly = injectLookOnly()
  private readonly attempt = createContactsDialogAction()
  protected readonly action = this.attempt.action

  constructor() {
    effect((onCleanup) => {
      const add = this.add()
      const edit = this.edit()
      const view = computedSignal<ContactFormView | null>(() => {
        if (edit.opened.get()) {
          const state = edit.state.get()
          const saving = edit.saving.get()
          const kind = state.notice?.kind ?? null
          return {
            editing: true,
            draft: edit.form.get(),
            dirty: state.dirty,
            saving,
            available: edit.saveAvailable.get(),
            saveLabel: edit.saveLabel.get(),
            notice:
              kind === null || (kind === 'conflict' && saving)
                ? null
                : { kind, text: edit.noticeText.get() },
          }
        }
        if (!add.openState.get()) return null
        return {
          editing: false,
          draft: add.draft.get(),
          dirty: add.dirty.get(),
          saving: add.saving.get(),
          available: add.submitAvailable.get(),
          saveLabel: this.copy.submitLabel,
          notice: null,
        }
      })
      const stop = [
        mirrorHilosSignal(view, this.view),
        this.attempt.bind(add.openState),
        this.attempt.bind(edit.opened),
      ]
      onCleanup(() => stop.forEach((release) => release()))
    })
  }

  protected changeType(type: string): void {
    if (this.view()?.editing) this.edit().patchForm({ type })
    else this.add().setType(type)
  }

  protected changeValue(value: string): void {
    if (this.view()?.editing) this.edit().patchForm({ value })
    else this.add().setValue(value)
  }

  protected changeLabel(label: string): void {
    if (this.view()?.editing) this.edit().patchForm({ label })
    else this.add().setLabel(label)
  }

  protected changeBlock(value: string): void {
    if (value === '') return
    const blockId = Number(value)
    if (!Number.isInteger(blockId)) return
    if (this.view()?.editing) this.edit().patchForm({ blockId })
    else this.add().setBlockId(blockId)
  }

  protected close(): void {
    if (this.view()?.editing) this.edit().close()
    else this.add().close()
  }

  protected submit(event: Event): void {
    event.preventDefault()
    if (this.lookOnly.locked()) return
    if (this.view()?.editing) {
      void this.edit().save(this.attempt.run)
    } else {
      void this.add().submit(this.attempt.run)
    }
  }
}
