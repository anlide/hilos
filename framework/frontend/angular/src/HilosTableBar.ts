// HilosTableBar — the strip above a table, drawn from what the page DECLARED
// (HilosTableFrame) and never from inputs of its own: the title and subtitle, the
// search box, the declared filters and auxiliary list actions, and the one main
// action pinned right. Under the title it holds the bar's controls and the selection
// panel in one room stacked in
// one cell (.hilos-stack), sized to the taller of the two so that marking rows never
// moves the table below (Design D2). Under the title it shows EITHER those controls
// OR the selection panel, the inactive one invisible (Flow F1). It holds
// NO table logic — the controller owns the descriptor, and every control here is a
// call into it (multiframework-core.md). Internal to the Angular view layer on
// purpose: it is not exported from index.ts, because a bar has no meaning away from
// the table it sits on (mockups/components/table section 7). The Angular port of the
// Vue reference (vue/src/HilosTableBar.vue), under the same names and words.
import { NgTemplateOutlet } from '@angular/common'
import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  input,
  signal,
} from '@angular/core'
import type { WritableSignal } from '@angular/core'
import {
  HILOS_TABLE_OPENING_ORDER_KEY,
  TABLE_ORDER_COPY,
  TABLE_STALENESS_COPY,
  TABLE_VIEW_COPY,
  hilosTableOrderMenuNarrowOnly,
  subscribeSignal,
} from '@hilos/core/base'
import type {
  HilosTableFilterView,
  HilosTableOrderView,
  HilosTableSelectionTarget,
  HilosTableView,
  ReadonlySignal,
  TableViewportController,
} from '@hilos/core/base'

import { HilosDropdown } from './HilosDropdown.js'
import { HilosModal } from './HilosModal.js'
import { HilosTableFilterControl } from './HilosTableFilterControl.js'
import { HilosTableSelection } from './HilosTableSelection.js'
import type { HilosDropdownOption } from './hilosDropdownOption.js'

/** The declared strip above a table. */
@Component({
  selector: 'hilos-table-bar',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosDropdown,
    HilosModal,
    HilosTableFilterControl,
    HilosTableSelection,
    NgTemplateOutlet,
  ],
  template: `
    <div>
      <!-- The Table / Tiles choice, drawn once and placed by both variants of the
      strip below. It stands outside the controls the selection panel hides: which
      layout the rows take is a local choice that stays open whatever the window
      holds, an empty one, a marked one, or the only control the table declares. -->
      <ng-template #viewGroup>
        @if (views(); as declared) {
          <div
            class="btn-group btn-group-sm flex-shrink-0"
            [class.ms-auto]="selectionEnabled()"
            role="group"
            [attr.aria-label]="viewGroupLabel"
            data-id="hilos-table-view"
          >
            @for (choice of declared.order; track choice) {
              <button
                type="button"
                class="btn btn-outline-secondary"
                [class.active]="tableView() === choice"
                [attr.aria-pressed]="tableView() === choice"
                [attr.data-id]="'hilos-table-view-' + choice"
                (click)="controller().setView(choice)"
              >
                <i
                  [class]="
                    choice === 'table'
                      ? 'bi me-1 bi-list-ul'
                      : 'bi me-1 bi-grid-3x2-gap'
                  "
                  aria-hidden="true"
                ></i>
                {{ viewCopy[choice] }}
              </button>
            }
          </div>
        }
      </ng-template>

      <!-- No declared title, no heading: the page heading above names the table
      then, and an empty h2 would be a heading with nothing to say. -->
      @if (title(); as title) {
        <div class="mb-2">
          <h2 [id]="titleId()" class="h6 mb-0" data-id="hilos-table-title">
            {{ title }}
          </h2>
          @if (subtitle(); as subtitle) {
            <p
              class="small text-body-secondary mb-0"
              data-id="hilos-table-subtitle"
            >
              {{ subtitle }}
            </p>
          }
        </div>
      }

      @if (selectionEnabled()) {
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
          <div
            class="hilos-stack align-items-center flex-grow-1 text-break"
            data-id="hilos-table-bar-slot"
          >
            @if (
              searchBox() ||
              filters().length > 0 ||
              mainAction() ||
              auxiliaryActions().length > 0 ||
              orders().length > 0
            ) {
              <div
                class="d-flex flex-wrap align-items-center gap-2"
                [class.invisible]="selectionPanel()"
                [class.d-md-none]="controlsNarrowOnly()"
                [attr.aria-hidden]="selectionPanel() ? 'true' : null"
                data-id="hilos-table-controls"
              >
                @if (searchBox()) {
                  <div
                    class="input-group input-group-sm w-auto flex-grow-1 flex-md-grow-0"
                  >
                    <span class="input-group-text">
                      <i class="bi bi-search" aria-hidden="true"></i>
                    </span>
                    <input
                      type="search"
                      [disabled]="!controlsAvailable()"
                      class="form-control"
                      [placeholder]="searchPlaceholder()"
                      [attr.aria-label]="searchPlaceholder()"
                      [value]="search()"
                      [attr.data-autofocus]="autofocusSearch() ? '' : null"
                      data-id="hilos-table-search"
                      (input)="onSearchInput($event)"
                    />
                    @if (search() !== '') {
                      <button
                        type="button"
                        class="btn btn-outline-secondary"
                        aria-label="Clear search"
                        data-id="hilos-table-search-clear"
                        [disabled]="!controlsAvailable()"
                        (click)="controller().setSearch('')"
                      >
                        <i class="bi bi-x-lg" aria-hidden="true"></i>
                      </button>
                    }
                  </div>
                }

                <!-- Below md the controls leave the bar for the modal below, and the
              button that opens it takes their place. The search does not go with
              them: it is the main way to narrow a set, and hiding it behind a button
              would hide exactly what the table was opened for. -->
                @if (filters().length > 0) {
                  <div
                    class="d-none d-md-flex flex-wrap align-items-center gap-2"
                  >
                    @for (view of filters(); track filterKey(view)) {
                      <hilos-table-filter-control
                        [view]="view"
                        [disabled]="!controlsAvailable()"
                        [controller]="controller()"
                        placement="bar"
                      />
                    }
                  </div>
                }

                @if (activeFilterCount() > 0) {
                  <span
                    class="badge text-bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle"
                    data-id="hilos-table-filter-badge"
                  >
                    {{ filterCountLabel() }}
                    <button
                      type="button"
                      class="btn-close ms-1"
                      aria-label="Reset filters"
                      data-id="hilos-table-filter-reset"
                      [disabled]="!controlsAvailable()"
                      (click)="controller().resetFilters()"
                    ></button>
                  </span>
                }

                <!-- Outside the row that leaves the bar below md: the menu is the only
              way to change the order on a narrow screen, where the header of a column
              is out of reach, so hiding it behind the Filters button would remove
              it. Below md it carries every sortable column in both directions as
              well; above md those items hide, and a menu of nothing else hides with
              them. -->
                @if (orders().length > 0) {
                  <div
                    class="w-auto"
                    [class.d-md-none]="orderMenuNarrowOnly()"
                    data-id="hilos-table-order"
                  >
                    <hilos-dropdown
                      [options]="orderOptions()"
                      [value]="activeOrderKey()"
                      [disabled]="!controlsAvailable()"
                      [menuAriaLabel]="orderMenuLabel"
                      (valueChange)="onOrder($event)"
                    >
                      <ng-template #toggle>
                        <span class="text-truncate"
                          >{{ orderMenuLabel }}: {{ orderLabel() }}</span
                        >
                      </ng-template>
                      <ng-template
                        #option
                        let-option
                        let-selected="selected"
                        let-select="select"
                      >
                        <button
                          type="button"
                          class="dropdown-item d-flex align-items-center justify-content-between gap-2"
                          [class.active]="selected"
                          [class.d-md-none]="
                            narrowOrderKeys().has(option.value)
                          "
                          role="option"
                          [attr.aria-selected]="selected"
                          [attr.data-id]="'hilos-table-order-' + option.value"
                          (click)="select()"
                        >
                          <span class="text-truncate">{{ option.label }}</span>
                          @if (staleOrderKeys().has(option.value)) {
                            <i
                              class="bi bi-snow"
                              [attr.data-id]="
                                'hilos-table-order-stale-' + option.value
                              "
                              aria-hidden="true"
                            ></i>
                            <span class="visually-hidden">{{
                              sortWarning
                            }}</span>
                          }
                          @if (selected) {
                            <i
                              class="bi bi-check2 flex-shrink-0"
                              aria-hidden="true"
                            ></i>
                          }
                        </button>
                      </ng-template>
                    </hilos-dropdown>
                  </div>
                }

                <!-- The button says only its word: the number of filters holding a
              value is said once, on the badge above, which stays on a narrow screen
              because the reset lives nowhere else. -->
                @if (filters().length > 0) {
                  <button
                    type="button"
                    class="btn btn-sm btn-outline-secondary d-md-none"
                    data-id="hilos-table-filters-open"
                    [disabled]="!controlsAvailable()"
                    (click)="filtersOpen.set(true)"
                  >
                    Filters
                  </button>
                }

                @if (auxiliaryActions().length > 0) {
                  <div
                    class="d-flex flex-wrap gap-2 ms-auto"
                    role="group"
                    aria-label="List actions"
                    data-id="hilos-table-actions"
                  >
                    @for (action of auxiliaryActions(); track action.key) {
                      <button
                        type="button"
                        class="btn btn-sm btn-outline-secondary"
                        [attr.data-id]="'hilos-table-action-' + action.key"
                        (click)="action.press()"
                      >
                        @if (action.icon; as icon) {
                          <i [class]="'bi me-1 ' + icon" aria-hidden="true"></i>
                        }
                        {{ action.label }}
                      </button>
                    }
                  </div>
                }

                @if (mainAction(); as mainAction) {
                  <button
                    type="button"
                    class="btn btn-sm btn-primary ms-auto"
                    data-id="hilos-table-main-action"
                    (click)="mainAction.press()"
                  >
                    {{ mainAction.label }}
                  </button>
                }
              </div>
            }

            <hilos-table-selection
              [controller]="controller()"
              [shown]="selectionPanel()"
            />
          </div>
          <ng-container [ngTemplateOutlet]="viewGroup" />
        </div>
      } @else if (
        searchBox() ||
        filters().length > 0 ||
        mainAction() ||
        auxiliaryActions().length > 0 ||
        orders().length > 0 ||
        views()
      ) {
        <div
          class="d-flex flex-wrap align-items-center gap-2 mb-3"
          [class.d-md-none]="controlsNarrowOnly()"
          data-id="hilos-table-controls"
        >
          @if (searchBox()) {
            <div
              class="input-group input-group-sm w-auto flex-grow-1 flex-md-grow-0"
            >
              <span class="input-group-text">
                <i class="bi bi-search" aria-hidden="true"></i>
              </span>
              <input
                type="search"
                [disabled]="!controlsAvailable()"
                class="form-control"
                [placeholder]="searchPlaceholder()"
                [attr.aria-label]="searchPlaceholder()"
                [value]="search()"
                [attr.data-autofocus]="autofocusSearch() ? '' : null"
                data-id="hilos-table-search"
                (input)="onSearchInput($event)"
              />
              @if (search() !== '') {
                <button
                  type="button"
                  class="btn btn-outline-secondary"
                  aria-label="Clear search"
                  data-id="hilos-table-search-clear"
                  [disabled]="!controlsAvailable()"
                  (click)="controller().setSearch('')"
                >
                  <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
              }
            </div>
          }

          <!-- Below md the controls leave the bar for the modal below, and the
          button that opens it takes their place. The search does not go with
          them: it is the main way to narrow a set, and hiding it behind a button
          would hide exactly what the table was opened for. -->
          @if (filters().length > 0) {
            <div class="d-none d-md-flex flex-wrap align-items-center gap-2">
              @for (view of filters(); track filterKey(view)) {
                <hilos-table-filter-control
                  [view]="view"
                  [disabled]="!controlsAvailable()"
                  [controller]="controller()"
                  placement="bar"
                />
              }
            </div>
          }

          @if (activeFilterCount() > 0) {
            <span
              class="badge text-bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle"
              data-id="hilos-table-filter-badge"
            >
              {{ filterCountLabel() }}
              <button
                type="button"
                class="btn-close ms-1"
                aria-label="Reset filters"
                data-id="hilos-table-filter-reset"
                [disabled]="!controlsAvailable()"
                (click)="controller().resetFilters()"
              ></button>
            </span>
          }

          <!-- Outside the row that leaves the bar below md: the menu is the only
          way to change the order on a narrow screen, where the header of a column
          is out of reach, so hiding it behind the Filters button would remove
          it. Below md it carries every sortable column in both directions as
          well; above md those items hide, and a menu of nothing else hides with
          them. -->
          @if (orders().length > 0) {
            <div
              class="w-auto"
              [class.d-md-none]="orderMenuNarrowOnly()"
              data-id="hilos-table-order"
            >
              <hilos-dropdown
                [options]="orderOptions()"
                [value]="activeOrderKey()"
                [disabled]="!controlsAvailable()"
                [menuAriaLabel]="orderMenuLabel"
                (valueChange)="onOrder($event)"
              >
                <ng-template #toggle>
                  <span class="text-truncate"
                    >{{ orderMenuLabel }}: {{ orderLabel() }}</span
                  >
                </ng-template>
                <ng-template
                  #option
                  let-option
                  let-selected="selected"
                  let-select="select"
                >
                  <button
                    type="button"
                    class="dropdown-item d-flex align-items-center justify-content-between gap-2"
                    [class.active]="selected"
                    [class.d-md-none]="narrowOrderKeys().has(option.value)"
                    role="option"
                    [attr.aria-selected]="selected"
                    [attr.data-id]="'hilos-table-order-' + option.value"
                    (click)="select()"
                  >
                    <span class="text-truncate">{{ option.label }}</span>
                    @if (staleOrderKeys().has(option.value)) {
                      <i
                        class="bi bi-snow"
                        [attr.data-id]="
                          'hilos-table-order-stale-' + option.value
                        "
                        aria-hidden="true"
                      ></i>
                      <span class="visually-hidden">{{ sortWarning }}</span>
                    }
                    @if (selected) {
                      <i
                        class="bi bi-check2 flex-shrink-0"
                        aria-hidden="true"
                      ></i>
                    }
                  </button>
                </ng-template>
              </hilos-dropdown>
            </div>
          }

          <!-- The button says only its word: the number of filters holding a
          value is said once, on the badge above, which stays on a narrow screen
          because the reset lives nowhere else. -->
          @if (filters().length > 0) {
            <button
              type="button"
              class="btn btn-sm btn-outline-secondary d-md-none"
              data-id="hilos-table-filters-open"
              [disabled]="!controlsAvailable()"
              (click)="filtersOpen.set(true)"
            >
              Filters
            </button>
          }

          @if (auxiliaryActions().length > 0) {
            <div
              class="d-flex flex-wrap gap-2"
              [class]="views() ? 'mw-100 toast-body p-0' : 'ms-auto'"
              role="group"
              aria-label="List actions"
              data-id="hilos-table-actions"
            >
              @for (action of auxiliaryActions(); track action.key) {
                <button
                  type="button"
                  class="btn btn-sm btn-outline-secondary"
                  [class.mw-100]="views()"
                  [attr.data-id]="'hilos-table-action-' + action.key"
                  (click)="action.press()"
                >
                  @if (action.icon; as icon) {
                    <i [class]="'bi me-1 ' + icon" aria-hidden="true"></i>
                  }
                  {{ action.label }}
                </button>
              }
            </div>
          }

          <ng-template #mainButton>
            @if (mainAction(); as mainAction) {
              <button
                type="button"
                class="btn btn-sm btn-primary"
                [class.ms-auto]="!views()"
                [class.mw-100]="views()"
                data-id="hilos-table-main-action"
                (click)="mainAction.press()"
              >
                {{ mainAction.label }}
              </button>
            }
          </ng-template>
          @if (views()) {
            <!-- Bootstrap's toast body provides word wrapping in both directions. -->
            <div
              class="d-flex flex-wrap align-items-center justify-content-end gap-2 ms-auto mw-100 toast-body p-0"
            >
              <ng-container [ngTemplateOutlet]="viewGroup" />
              <ng-container [ngTemplateOutlet]="mainButton" />
            </div>
          } @else {
            <ng-container [ngTemplateOutlet]="mainButton" />
          }
        </div>
      }

      <!-- Under the same condition as the button that opens it: a table with no
      filters has nothing to show here, and a dialog no button can reach is markup
      for nobody. -->
      @if (filters().length > 0) {
        <hilos-modal
          [(open)]="filtersOpen"
          title="Filters"
          initialFocus="inner"
        >
          <ng-template #modalBody>
            <div class="d-flex flex-column gap-3">
              @for (view of filters(); track filterKey(view)) {
                <hilos-table-filter-control
                  [view]="view"
                  [disabled]="!controlsAvailable()"
                  [controller]="controller()"
                  placement="modal"
                />
              }
            </div>
          </ng-template>
          <ng-template #modalActions let-requestClose="requestClose">
            <button
              type="button"
              class="btn btn-primary"
              data-id="hilos-table-filters-done"
              (click)="requestClose()"
            >
              Done
            </button>
          </ng-template>
        </hilos-modal>
      }
    </div>
  `,
})
export class HilosTableBar<R> {
  /** The headless server-windowed controller the bar reads and drives. */
  readonly controller = input.required<TableViewportController<R>>()
  /**
   * The id the title carries, so the table below can name itself with
   * aria-labelledby: the accessible name of the table is the very heading a
   * sighted person reads, and the id has to be minted where both of them can see
   * it.
   */
  readonly titleId = input.required<string>()
  /** Whether the declared search field owns focus when its containing modal opens. */
  readonly autofocusSearch = input(false)
  // The declaration does not change over the life of a table, so its parts are
  // read off it rather than mirrored as signals (tableFrame.ts,
  // HilosTableFrameState); they follow only the controller input itself.
  private readonly declaration = computed(
    () => this.controller().frame.declaration,
  )
  protected readonly title = computed(() => this.declaration().title)
  protected readonly subtitle = computed(() => this.declaration().subtitle)
  protected readonly searchBox = computed(() => this.declaration().search)
  protected readonly mainAction = computed(() => this.declaration().mainAction)
  protected readonly auxiliaryActions = computed(
    () => this.declaration().auxiliaryActions ?? [],
  )
  protected readonly views = computed(() => this.declaration().views)

  // The search placeholder doubles as the field's accessible name: the field
  // carries no visible label, and two different strings would name it twice.
  private readonly resolvedPlaceholder = signal<string | undefined>(undefined)
  protected readonly searchPlaceholder = computed(
    () => this.resolvedPlaceholder() ?? 'Search…',
  )

  protected readonly controlsAvailable = signal(true)
  protected readonly search = signal('')
  protected readonly filters = signal<readonly HilosTableFilterView[]>([])
  protected readonly activeFilterCount = signal(0)
  protected readonly orders = signal<readonly HilosTableOrderView[]>([])
  protected readonly orderLabel = signal('')
  // The layout the rows take now; only a table that declared `views` can leave
  // 'table', and choosing is a call into the controller alone (tableFrame.ts, view).
  protected readonly tableView = signal<HilosTableView>('table')

  // The template reads no module imports, so the words the menu and the view group
  // take from the core are handed to it as fields.
  protected readonly orderMenuLabel = TABLE_ORDER_COPY.menu
  protected readonly sortWarning = TABLE_STALENESS_COPY.sortWarning
  protected readonly viewGroupLabel = TABLE_VIEW_COPY.group
  protected readonly viewCopy = TABLE_VIEW_COPY

  // The badge counts the declared filters holding a value; the search box is not
  // one of them and has its own field (tableFrame.ts, activeFilterCount).
  protected readonly filterCountLabel = computed(() =>
    this.activeFilterCount() === 1
      ? '1 filter'
      : `${this.activeFilterCount()} filters`,
  )

  protected readonly orderOptions = computed<HilosDropdownOption<string>[]>(
    () => this.orders().map(({ key, label }) => ({ value: key, label })),
  )

  protected readonly staleOrderKeys = computed(
    () =>
      new Set(
        this.orders()
          .filter((view) => view.stale)
          .map((view) => view.key),
      ),
  )

  // The items offered below md alone, where no header can be clicked; above md each
  // of them hides by its own class (tableSortOrder.ts, narrowOnly).
  protected readonly narrowOrderKeys = computed(
    () =>
      new Set(
        this.orders()
          .filter((view) => view.narrowOnly)
          .map((view) => view.key),
      ),
  )

  // A table with sortable columns and no composite order has its menu below md
  // alone, and a bar holding nothing else hides above md with it rather than stand
  // there as an empty row (Design D5).
  protected readonly orderMenuNarrowOnly = computed(() =>
    hilosTableOrderMenuNarrowOnly(this.orders()),
  )
  protected readonly controlsNarrowOnly = computed(
    () =>
      !this.searchBox() &&
      this.filters().length === 0 &&
      !this.mainAction() &&
      this.auxiliaryActions().length === 0 &&
      !this.views() &&
      this.orderMenuNarrowOnly(),
  )

  // Below md an order a header click gave is offered, and its item is the active
  // one; above md that item is hidden, so the part of the menu on display carries
  // no mark — lighting up the nearest item would not be the truth about how the
  // rows lie (tableFrame.ts, orderLabel). Null only for an order the menu does not
  // offer.
  protected readonly activeOrderKey = computed(
    () => this.orders().find((view) => view.active)?.key ?? null,
  )

  // Narrow screens put the filters in a modal rather than an offcanvas of the
  // SDK's own: the SDK ships Bootstrap's CSS and not its JS, so an offcanvas would
  // be a second way of showing a surface over the screen — one every other view
  // layer would then have to repeat.
  protected readonly filtersOpen = signal(false)

  // A table has marks exactly when its page declared bulk operations, and that never
  // changes over its life — so the panel is MOUNTED on that sign and only shows itself
  // on the three below. What it carries is a dialog, and a dialog owns the page's
  // scroll lock; one that came and went with what the server sends would pass that
  // lock around on nobody's behalf. The filters dialog below is gated the same way and
  // for the same reason.
  protected readonly selectionEnabled = computed(
    () => this.controller().selection.enabled,
  )

  private readonly selectionTarget = signal<HilosTableSelectionTarget | null>(
    null,
  )

  // What stands in the strip: the selection panel while something is marked,
  // and the ordinary controls otherwise. Worked out once and read by both, so the
  // two can never stand at the same time (Flow F4).
  protected readonly selectionPanel = computed(
    () => this.selectionTarget() !== null,
  )

  constructor() {
    // The controller arrives via input (not at construction) and carries core
    // signals, so mirror them into the Angular signals above once it is bound;
    // the cleanup drops the subscriptions if the controller is replaced.
    effect((onCleanup) => {
      const controller = this.controller()
      const bind = <T>(
        source: ReadonlySignal<T>,
        target: WritableSignal<T>,
      ): (() => void) => {
        target.set(source.get())

        return subscribeSignal(source, (value) => target.set(value))
      }
      const subscriptions = [
        bind(controller.windowControlsAvailable, this.controlsAvailable),
        bind(controller.search, this.search),
        bind(controller.frame.filters, this.filters),
        bind(controller.frame.activeFilterCount, this.activeFilterCount),
        bind(controller.frame.orders, this.orders),
        bind(controller.frame.orderLabel, this.orderLabel),
        bind(controller.frame.view, this.tableView),
        bind(controller.frame.searchPlaceholder, this.resolvedPlaceholder),
        bind(controller.selection.target, this.selectionTarget),
      ]
      onCleanup(() => {
        for (const unsubscribe of subscriptions) {
          unsubscribe()
        }
      })
    })
  }

  // A date range is one control over two keys, and it is listed under the lower
  // one — the same word the control answers to from outside.
  protected filterKey(view: HilosTableFilterView): string {
    return view.filter.kind === 'date_range'
      ? view.filter.fromKey
      : view.filter.key
  }

  // The primitive's model is nullable, but a pick always carries a key: null only
  // ever flows in, as the value of a window no item stands for.
  protected onOrder(key: string | null): void {
    if (key === null || key === this.activeOrderKey()) {
      // The window already runs in it, and asking for it again would cost a frame
      // from the server for a pick that changes nothing.
      return
    }
    const controller = this.controller()
    if (key === HILOS_TABLE_OPENING_ORDER_KEY) {
      controller.resetOrder()

      return
    }
    const offered = controller.orders.find((order) => order.key === key)
    if (offered) {
      controller.setOrder(offered.components)
    }
  }

  protected onSearchInput(event: Event): void {
    this.controller().setSearch((event.target as HTMLInputElement).value)
  }
}
