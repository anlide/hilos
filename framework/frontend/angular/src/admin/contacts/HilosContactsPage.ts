// HilosContactsPage — the admin /hilos/contacts section, read side: the intro
// line, every contact block and contact (empty blocks and hidden contacts
// included) in `(position, id)` order under the shared section head. A view-mode
// viewer sees the same page. Section headings and row places match the Vue view,
// so the section's controls and dialogs join it without moving anything.
// Bootstrap classes only, no CSS of its own (styling-rules.md).
import {
  ChangeDetectionStrategy,
  Component,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  createHilosContactsAdmin,
  type HilosAdminContactsState,
  type HilosContactsAdminContext,
} from '@hilos/core/admin/contacts'
import { HilosPages } from '@hilos/core/base'
import {
  HilosAdminPage,
  HilosSkeleton,
  mirrorHilosSignal,
} from '@hilos/angular/base'

import { HilosContactRow } from './HilosContactRow.js'

/** The admin Contacts section: intro line, blocks and their contacts. */
@Component({
  selector: 'hilos-contacts-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosAdminPage, HilosSkeleton, HilosContactRow],
  template: `
    <hilos-admin-page [page]="page" headKind="section">
      @if (state().loading) {
        <hilos-skeleton />
      } @else {
        <div tabindex="-1" data-id="contacts-admin-content">
          <section
            class="border rounded-3 p-3 mb-4"
            data-id="contacts-admin-intro"
          >
            <div
              class="d-flex align-items-center justify-content-between gap-2 mb-1"
            >
              <h2 class="h6 text-uppercase text-body-secondary mb-0">
                Intro line
              </h2>
            </div>
            @if (state().introLine !== '') {
              <p class="mb-0 text-break" data-id="contacts-admin-intro-line">
                {{ state().introLine }}
              </p>
            } @else {
              <p
                class="mb-0 text-body-secondary"
                data-id="contacts-admin-intro-empty"
              >
                No intro line set.
              </p>
            }
          </section>

          <div
            class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3"
          >
            <h2 class="h6 text-uppercase text-body-secondary mb-0">Blocks</h2>
          </div>

          @if (state().blocks.length === 0) {
            <div
              class="border rounded-3 p-4 text-center text-body-secondary"
              data-id="contacts-admin-empty"
            >
              No contact blocks yet.
            </div>
          } @else {
            @for (block of state().blocks; track block.id) {
              <section
                class="card mb-3"
                [attr.data-id]="'contacts-admin-block-' + block.id"
              >
                <div
                  class="card-header d-flex flex-wrap align-items-start justify-content-between gap-2"
                >
                  <div class="min-w-0">
                    <h3 class="h5 mb-0 text-break">{{ block.title }}</h3>
                    @if (block.description) {
                      <p class="small text-body-secondary mb-0 mt-1 text-break">
                        {{ block.description }}
                      </p>
                    }
                  </div>
                </div>
                @if (block.contacts.length === 0) {
                  <div class="card-body">
                    <p
                      class="small text-body-secondary mb-0"
                      data-id="contacts-admin-block-empty"
                    >
                      No contacts in this block yet.
                    </p>
                  </div>
                } @else {
                  <ul class="list-group list-group-flush">
                    @for (contact of block.contacts; track contact.id) {
                      <li
                        hilosContactRow
                        [contact]="contact"
                        [attr.data-id]="'contacts-admin-contact-' + contact.id"
                      ></li>
                    }
                  </ul>
                }
              </section>
            }
          }
        </div>
      }
    </hilos-admin-page>
  `,
})
export class HilosContactsPage {
  /** The project's current page scopes and action lifecycle. */
  readonly context = input.required<HilosContactsAdminContext>()

  /** The admin page key the shared section head renders. */
  protected readonly page = HilosPages.CONTACTS
  /** The section state mirrored from the core selector of the current context. */
  protected readonly state = signal<HilosAdminContactsState>({
    loading: true,
    introLine: '',
    blocks: [],
    contactTypes: [],
  })

  constructor() {
    effect((onCleanup) => {
      onCleanup(
        mirrorHilosSignal(createHilosContactsAdmin(this.context()), this.state),
      )
    })
  }
}
