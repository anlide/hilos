// HilosContactsPage — the public /contacts page: live contact blocks and links
// read from the `hilosPublicContacts` page list and `introLine` page data. Shows
// a loading notice before the first server answer (including on SSR), the
// optional intro line above either the empty state or the ordered contact
// blocks, and drops empty blocks live when their last visible contact leaves.
// Hidden contacts never reach a guest: the server leaves them out. Bootstrap
// classes only, no CSS of its own (styling-rules.md).
import {
  ChangeDetectionStrategy,
  Component,
  effect,
  input,
  signal,
} from '@angular/core'
import {
  createHilosPublicContacts,
  type HilosPublicContactsState,
  type HilosStaticPageNavigation,
  type ScopeManager,
} from '@hilos/core/base'

import { HilosStaticPage } from '../HilosStaticPage.js'
import { mirrorHilosSignal } from '../hilosSignal.js'

/** The public /contacts page: the intro line and the visible contact blocks. */
@Component({
  selector: 'hilos-public-contacts-page',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosStaticPage],
  template: `
    <hilos-static-page
      title="Contacts"
      icon="bi-person-lines-fill"
      [navigation]="navigation()"
    >
      @if (state().loading) {
        <p class="text-body-secondary" data-id="contacts-loading">
          Loading contacts…
        </p>
      } @else {
        @if (state().introLine !== '') {
          <p class="lead mb-4" data-id="contacts-intro-line">
            {{ state().introLine }}
          </p>
        }
        @if (state().blocks.length === 0) {
          <p class="text-body-secondary mb-0" data-id="contacts-empty">
            No contacts yet.
          </p>
        } @else {
          @for (block of state().blocks; track block.id) {
            <section class="mb-4" data-id="contacts-block">
              <h2 class="h5 mb-1">{{ block.title }}</h2>
              @if (block.description !== null && block.description !== '') {
                <p class="text-body-secondary mb-2">
                  {{ block.description }}
                </p>
              }
              <ul class="list-unstyled d-flex flex-column gap-2 mb-0">
                @for (contact of block.contacts; track contact.id) {
                  <li>
                    <a
                      [href]="contact.href"
                      class="d-inline-flex align-items-center gap-2 text-break"
                      data-id="contacts-link"
                    >
                      <i
                        [class]="'bi ' + contact.icon + ' flex-shrink-0'"
                        aria-hidden="true"
                      ></i>
                      <span>{{ contact.displayText }}</span>
                    </a>
                  </li>
                }
              </ul>
            </section>
          }
        }
      }
    </hilos-static-page>
  `,
})
export class HilosContactsPage {
  /** The application's scope manager carrying the live contacts page scope. */
  readonly scopes = input.required<ScopeManager>()
  /** Optional navigation across sibling public pages. */
  readonly navigation = input<HilosStaticPageNavigation>()

  /** The page state mirrored from the core selector of the current scopes. */
  protected readonly state = signal<HilosPublicContactsState>({
    loading: true,
    introLine: '',
    blocks: [],
  })

  constructor() {
    effect((onCleanup) => {
      onCleanup(
        mirrorHilosSignal(createHilosPublicContacts(this.scopes()), this.state),
      )
    })
  }
}
