import {
  ChangeDetectionStrategy,
  Component,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  HILOS_CONTACTS_BLOCK_ADD_COPY,
  type HilosContactsBlockAdd as BlockAdd,
} from '@hilos/core/admin/contacts'
import {
  HilosActionError,
  HilosModal,
  LoadingButton,
  injectLookOnly,
  mirrorHilosSignal,
} from '@hilos/angular/base'

import { createContactsDialogAction } from './contactsDialogAction.js'

/** Create a block with a required title and an optional description. */
@Component({
  selector: 'hilos-contacts-block-add',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosActionError, HilosModal, LoadingButton],
  template: `
    @if (opened()) {
      <hilos-modal
        [open]="opened()"
        (openChange)="$event || add().close()"
        [title]="copy.title"
        [busy]="saving()"
        [confirmOnClose]="dirty()"
      >
        <div data-id="contacts-admin-block-add">
          <div data-id="contacts-admin-block-add-error">
            <hilos-action-error
              [action]="action()"
              [detailsTitle]="copy.refusalTitle"
            />
          </div>
          <form id="contacts-admin-block-add-form" (submit)="submit($event)">
            <div class="mb-3">
              <label class="form-label" for="contacts-admin-block-add-title">
                {{ copy.titleLabel }}
              </label>
              <input
                #titleInput
                id="contacts-admin-block-add-title"
                type="text"
                class="form-control"
                [value]="title()"
                data-id="contacts-admin-block-add-title"
                data-autofocus
                required
                (input)="add().setTitle(titleInput.value)"
              />
            </div>
            <div>
              <label
                class="form-label"
                for="contacts-admin-block-add-description"
              >
                {{ copy.descriptionLabel }}
              </label>
              <input
                #descriptionInput
                id="contacts-admin-block-add-description"
                type="text"
                class="form-control"
                [value]="description()"
                aria-describedby="contacts-admin-block-add-description-hint"
                data-id="contacts-admin-block-add-description"
                (input)="add().setDescription(descriptionInput.value)"
              />
              <div
                id="contacts-admin-block-add-description-hint"
                class="form-text"
              >
                {{ copy.descriptionHint }}
              </div>
            </div>
          </form>
        </div>
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-secondary"
            [disabled]="saving()"
            data-id="contacts-admin-block-add-cancel"
            (click)="requestClose()"
          >
            {{ copy.cancel }}
          </button>
          <button
            hilosLoadingButton
            class="btn-primary"
            type="submit"
            form="contacts-admin-block-add-form"
            [loading]="saving()"
            [disabled]="!submitAvailable()"
            data-id="contacts-admin-block-add-submit"
          >
            {{ copy.save }}
          </button>
        </ng-template>
      </hilos-modal>
    }
  `,
})
export class HilosContactsBlockAdd {
  readonly add = input.required<BlockAdd>()

  protected readonly copy = HILOS_CONTACTS_BLOCK_ADD_COPY
  protected readonly opened = signal(false)
  protected readonly title = signal('')
  protected readonly description = signal('')
  protected readonly saving = signal(false)
  protected readonly dirty = signal(false)
  protected readonly submitAvailable = signal(false)

  private readonly lookOnly = injectLookOnly()
  private readonly attempt = createContactsDialogAction()
  protected readonly action = this.attempt.action

  constructor() {
    effect((onCleanup) => {
      const add = this.add()
      const stop = [
        mirrorHilosSignal(add.openState, this.opened),
        mirrorHilosSignal(add.title, this.title),
        mirrorHilosSignal(add.description, this.description),
        mirrorHilosSignal(add.dirty, this.dirty),
        mirrorHilosSignal(add.saving, this.saving),
        mirrorHilosSignal(add.submitAvailable, this.submitAvailable),
        this.attempt.bind(add.openState),
      ]
      onCleanup(() => stop.forEach((release) => release()))
    })
  }

  protected submit(event: Event): void {
    event.preventDefault()
    if (!this.lookOnly.locked()) void this.add().submit(this.attempt.run)
  }
}
