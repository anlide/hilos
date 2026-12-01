<!-- HilosTableBar — the strip above a table, drawn from what the page DECLARED
(HilosTableFrame) and never from props of its own: the title and subtitle, the
search box, the declared filters, and the main and list actions pinned right. Under the
title it holds the bar's controls and the selection panel in one room stacked in
one cell (.hilos-stack), sized to the taller of the two so that marking rows never
moves the table below (Design D2). Under the title it shows EITHER those controls
OR the selection panel, the inactive one invisible (Flow F1). It holds
NO table logic — the controller owns the descriptor, and every control here is a
call into it (multiframework-core.md). Internal to the Vue view layer on purpose:
it is not exported from index.ts, because a bar has no meaning away from the
table it sits on (mockups/components/table section 7). -->
<script setup lang="ts" generic="R">
import { computed, ref } from 'vue'
import {
  HILOS_TABLE_OPENING_ORDER_KEY,
  TABLE_ORDER_COPY,
  TABLE_STALENESS_COPY,
  TABLE_VIEW_COPY,
  hilosTableOrderMenuNarrowOnly,
} from '@hilos/core/base'
import type {
  HilosTableFilterView,
  TableViewportController,
} from '@hilos/core/base'

import HilosDropdown from './HilosDropdown.vue'
import HilosModal from './HilosModal.vue'
import HilosTableFilterControl from './HilosTableFilterControl.vue'
import HilosTableSelection from './HilosTableSelection.vue'
import type { HilosDropdownOption } from './hilosDropdown.js'
import { useSignal } from './useSignal.js'

const props = defineProps<{
  /** The headless server-windowed controller the bar reads and drives. */
  controller: TableViewportController<R>
  /**
   * The id the title carries, so the table below can name itself with
   * aria-labelledby: the accessible name of the table is the very heading a
   * sighted person reads, and the id has to be minted where both of them can
   * see it.
   */
  titleId: string
  /** Whether the declared search field owns focus when its containing modal opens. */
  autofocusSearch?: boolean
}>()

// The declaration does not change over the life of a table, so its parts are
// read once rather than wrapped in signals (tableFrame.ts, HilosTableFrameState).
const declaration = props.controller.frame.declaration
const title = declaration.title
const subtitle = declaration.subtitle
const searchBox = declaration.search
const mainAction = declaration.mainAction
const auxiliaryActions = declaration.auxiliaryActions ?? []
const views = declaration.views
const tableView = useSignal(props.controller.frame.view)

// The search placeholder doubles as the field's accessible name: the field
// carries no visible label, and two different strings would name it twice.
const resolvedPlaceholder = useSignal(props.controller.frame.searchPlaceholder)
const searchPlaceholder = computed(() => resolvedPlaceholder.value ?? 'Search…')

const controlsAvailable = useSignal(props.controller.windowControlsAvailable)
const search = useSignal(props.controller.search)
const filters = useSignal(props.controller.frame.filters)
const activeFilterCount = useSignal(props.controller.frame.activeFilterCount)
const orders = useSignal(props.controller.frame.orders)
const orderLabel = useSignal(props.controller.frame.orderLabel)

// The badge counts the declared filters holding a value; the search box is not
// one of them and has its own field (tableFrame.ts, activeFilterCount).
const filterCountLabel = computed(() =>
  activeFilterCount.value === 1
    ? '1 filter'
    : `${activeFilterCount.value} filters`,
)

const orderOptions = computed<HilosDropdownOption<string>[]>(() =>
  orders.value.map(({ key, label }) => ({ value: key, label })),
)

const staleOrderKeys = computed(
  () =>
    new Set(orders.value.filter((view) => view.stale).map((view) => view.key)),
)

// The items offered below md alone, where no header can be clicked; above md each
// of them hides by its own class (tableSortOrder.ts, narrowOnly).
const narrowOrderKeys = computed(
  () =>
    new Set(
      orders.value.filter((view) => view.narrowOnly).map((view) => view.key),
    ),
)

// A table with sortable columns and no composite order has its menu below md alone,
// and a bar holding nothing else hides above md with it rather than stand there as
// an empty row (Design D5).
const orderMenuNarrowOnly = computed(() =>
  hilosTableOrderMenuNarrowOnly(orders.value),
)
const controlsNarrowOnly = computed(
  () =>
    !searchBox &&
    filters.value.length === 0 &&
    !mainAction &&
    auxiliaryActions.length === 0 &&
    !views &&
    orderMenuNarrowOnly.value,
)

// Below md an order a header click gave is offered, and its item is the active
// one; above md that item is hidden, so the part of the menu on display carries no
// mark — lighting up the nearest item would not be the truth about how the rows
// lie (tableFrame.ts, orderLabel). Null only for an order the menu does not offer.
const activeOrderKey = computed(
  () => orders.value.find((view) => view.active)?.key ?? null,
)

function onOrder(key: string): void {
  if (key === activeOrderKey.value) {
    // The window already runs in it, and asking for it again would cost a frame
    // from the server for a pick that changes nothing.
    return
  }
  if (key === HILOS_TABLE_OPENING_ORDER_KEY) {
    props.controller.resetOrder()

    return
  }
  const offered = props.controller.orders.find((order) => order.key === key)
  if (offered) {
    props.controller.setOrder(offered.components)
  }
}

// A date range is one control over two keys, and it is listed under the lower
// one — the same word the control answers to from outside.
function filterKey(view: HilosTableFilterView): string {
  return view.filter.kind === 'date_range'
    ? view.filter.fromKey
    : view.filter.key
}

// A table has marks exactly when its page declared bulk operations, and that never
// changes over its life — so the stack slot and panel are MOUNTED on that sign.
// The panel shows itself whenever anything is marked.
const selectionEnabled = props.controller.selection.enabled

const selectionTarget = useSignal(props.controller.selection.target)

// The selection panel stands while rows are marked; the ordinary controls stand otherwise.
const selectionPanel = computed(() => selectionTarget.value !== null)

// Narrow screens put the filters in a modal rather than an offcanvas of the
// SDK's own: the SDK ships Bootstrap's CSS and not its JS, so an offcanvas would
// be a second way of showing a surface over the screen — one every other view
// layer would then have to repeat (Design D8).
const filtersOpen = ref(false)

function onSearchInput(event: Event): void {
  props.controller.setSearch((event.target as HTMLInputElement).value)
}
</script>

<template>
  <div>
    <!-- No declared title, no heading: the page heading above names the table then,
    and an empty h2 would be a heading with nothing to say. -->
    <div v-if="title" class="mb-2">
      <h2 :id="titleId" class="h6 mb-0" data-id="hilos-table-title">
        {{ title }}
      </h2>
      <p
        v-if="subtitle"
        class="small text-body-secondary mb-0"
        data-id="hilos-table-subtitle"
      >
        {{ subtitle }}
      </p>
    </div>

    <div
      v-if="selectionEnabled"
      class="d-flex flex-wrap align-items-center gap-2 mb-3"
    >
      <div
        class="hilos-stack align-items-center flex-grow-1 text-break"
        data-id="hilos-table-bar-slot"
      >
        <div
          v-if="
            searchBox ||
            filters.length > 0 ||
            mainAction ||
            auxiliaryActions.length > 0 ||
            orders.length > 0
          "
          class="d-flex flex-wrap align-items-center gap-2"
          :class="{
            invisible: selectionPanel,
            'd-md-none': controlsNarrowOnly,
          }"
          :aria-hidden="selectionPanel ? 'true' : undefined"
          data-id="hilos-table-controls"
        >
          <div
            v-if="searchBox"
            class="input-group input-group-sm w-auto flex-grow-1 flex-md-grow-0"
          >
            <span class="input-group-text">
              <i class="bi bi-search" aria-hidden="true"></i>
            </span>
            <input
              type="search"
              :disabled="!controlsAvailable"
              class="form-control"
              :placeholder="searchPlaceholder"
              :aria-label="searchPlaceholder"
              :value="search"
              :data-autofocus="autofocusSearch ? '' : undefined"
              data-id="hilos-table-search"
              @input="onSearchInput"
            />
            <button
              v-if="search !== ''"
              type="button"
              class="btn btn-outline-secondary"
              aria-label="Clear search"
              data-id="hilos-table-search-clear"
              :disabled="!controlsAvailable"
              @click="controller.setSearch('')"
            >
              <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
          </div>

          <!-- Below md the controls leave the bar for the modal below, and the
        button that opens it takes their place. The search does not go with them:
        it is the main way to narrow a set, and hiding it behind a button would
        hide exactly what the table was opened for. -->
          <div
            v-if="filters.length > 0"
            class="d-none d-md-flex flex-wrap align-items-center gap-2"
          >
            <HilosTableFilterControl
              v-for="view in filters"
              :key="filterKey(view)"
              :view="view"
              :disabled="!controlsAvailable"
              :controller="controller"
              placement="bar"
            />
          </div>

          <span
            v-if="activeFilterCount > 0"
            class="badge text-bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle"
            data-id="hilos-table-filter-badge"
          >
            {{ filterCountLabel }}
            <button
              type="button"
              class="btn-close ms-1"
              aria-label="Reset filters"
              data-id="hilos-table-filter-reset"
              :disabled="!controlsAvailable"
              @click="controller.resetFilters()"
            ></button>
          </span>

          <!-- Outside the row that leaves the bar below md: the menu is the only way
        to change the order on a narrow screen, where the header of a column is out
        of reach, so hiding it behind the Filters button would remove it. Below md
        it carries every sortable column in both directions as well; above md those
        items hide, and a menu of nothing else hides with them. -->
          <div
            v-if="orders.length > 0"
            class="w-auto"
            :class="{ 'd-md-none': orderMenuNarrowOnly }"
            data-id="hilos-table-order"
          >
            <HilosDropdown
              :model-value="activeOrderKey"
              :disabled="!controlsAvailable"
              :options="orderOptions"
              :menu-aria-label="TABLE_ORDER_COPY.menu"
              @update:model-value="onOrder"
            >
              <template #toggle>
                <span class="text-truncate"
                  >{{ TABLE_ORDER_COPY.menu }}: {{ orderLabel }}</span
                >
              </template>
              <template #option="{ option, selected, select }">
                <button
                  type="button"
                  class="dropdown-item d-flex align-items-center justify-content-between gap-2"
                  :class="{
                    active: selected,
                    'd-md-none': narrowOrderKeys.has(option.value),
                  }"
                  role="option"
                  :aria-selected="selected"
                  :data-id="`hilos-table-order-${option.value}`"
                  @click="select()"
                >
                  <span class="text-truncate">{{ option.label }}</span>
                  <template v-if="staleOrderKeys.has(option.value)">
                    <i
                      class="bi bi-snow"
                      :data-id="`hilos-table-order-stale-${option.value}`"
                      aria-hidden="true"
                    ></i>
                    <span class="visually-hidden">{{
                      TABLE_STALENESS_COPY.sortWarning
                    }}</span>
                  </template>
                  <i
                    v-if="selected"
                    class="bi bi-check2 flex-shrink-0"
                    aria-hidden="true"
                  ></i>
                </button>
              </template>
            </HilosDropdown>
          </div>

          <!-- The button says only its word: the number of filters holding a value is
        said once, on the badge above, which stays on a narrow screen because the
        reset lives nowhere else. -->
          <button
            v-if="filters.length > 0"
            type="button"
            class="btn btn-sm btn-outline-secondary d-md-none"
            data-id="hilos-table-filters-open"
            :disabled="!controlsAvailable"
            @click="filtersOpen = true"
          >
            Filters
          </button>

          <div
            v-if="auxiliaryActions.length > 0"
            class="d-flex flex-wrap gap-2 ms-auto"
            role="group"
            aria-label="List actions"
            data-id="hilos-table-actions"
          >
            <button
              v-for="action in auxiliaryActions"
              :key="action.key"
              type="button"
              class="btn btn-sm btn-outline-secondary"
              :data-id="`hilos-table-action-${action.key}`"
              @click="action.press()"
            >
              <i
                v-if="action.icon"
                :class="['bi me-1', action.icon]"
                aria-hidden="true"
              ></i
              >{{ action.label }}
            </button>
          </div>

          <button
            v-if="mainAction"
            type="button"
            class="btn btn-sm btn-primary ms-auto"
            data-id="hilos-table-main-action"
            @click="mainAction.press()"
          >
            {{ mainAction.label }}
          </button>
        </div>

        <HilosTableSelection :controller="controller" :shown="selectionPanel" />
      </div>
      <div
        v-if="views"
        class="btn-group btn-group-sm ms-auto flex-shrink-0"
        role="group"
        :aria-label="TABLE_VIEW_COPY.group"
        data-id="hilos-table-view"
      >
        <button
          v-for="choice in views.order"
          :key="choice"
          type="button"
          class="btn btn-outline-secondary"
          :class="{ active: tableView === choice }"
          :aria-pressed="tableView === choice"
          :data-id="`hilos-table-view-${choice}`"
          @click="controller.setView(choice)"
        >
          <i
            :class="[
              'bi me-1',
              choice === 'table' ? 'bi-list-ul' : 'bi-grid-3x2-gap',
            ]"
            aria-hidden="true"
          ></i
          >{{ TABLE_VIEW_COPY[choice] }}
        </button>
      </div>
    </div>

    <div
      v-else-if="
        searchBox ||
        filters.length > 0 ||
        mainAction ||
        auxiliaryActions.length > 0 ||
        orders.length > 0 ||
        views
      "
      class="d-flex flex-wrap align-items-center gap-2 mb-3"
      :class="{ 'd-md-none': controlsNarrowOnly }"
      data-id="hilos-table-controls"
    >
      <div
        v-if="searchBox"
        class="input-group input-group-sm w-auto flex-grow-1 flex-md-grow-0"
      >
        <span class="input-group-text">
          <i class="bi bi-search" aria-hidden="true"></i>
        </span>
        <input
          type="search"
          :disabled="!controlsAvailable"
          class="form-control"
          :placeholder="searchPlaceholder"
          :aria-label="searchPlaceholder"
          :value="search"
          :data-autofocus="autofocusSearch ? '' : undefined"
          data-id="hilos-table-search"
          @input="onSearchInput"
        />
        <button
          v-if="search !== ''"
          type="button"
          class="btn btn-outline-secondary"
          aria-label="Clear search"
          data-id="hilos-table-search-clear"
          :disabled="!controlsAvailable"
          @click="controller.setSearch('')"
        >
          <i class="bi bi-x-lg" aria-hidden="true"></i>
        </button>
      </div>

      <!-- Below md the controls leave the bar for the modal below, and the
      button that opens it takes their place. The search does not go with them:
      it is the main way to narrow a set, and hiding it behind a button would
      hide exactly what the table was opened for. -->
      <div
        v-if="filters.length > 0"
        class="d-none d-md-flex flex-wrap align-items-center gap-2"
      >
        <HilosTableFilterControl
          v-for="view in filters"
          :key="filterKey(view)"
          :view="view"
          :disabled="!controlsAvailable"
          :controller="controller"
          placement="bar"
        />
      </div>

      <span
        v-if="activeFilterCount > 0"
        class="badge text-bg-secondary-subtle text-secondary-emphasis border border-secondary-subtle"
        data-id="hilos-table-filter-badge"
      >
        {{ filterCountLabel }}
        <button
          type="button"
          class="btn-close ms-1"
          aria-label="Reset filters"
          data-id="hilos-table-filter-reset"
          :disabled="!controlsAvailable"
          @click="controller.resetFilters()"
        ></button>
      </span>

      <!-- Outside the row that leaves the bar below md: the menu is the only way
      to change the order on a narrow screen, where the header of a column is out
      of reach, so hiding it behind the Filters button would remove it. Below md
      it carries every sortable column in both directions as well; above md those
      items hide, and a menu of nothing else hides with them. -->
      <div
        v-if="orders.length > 0"
        class="w-auto"
        :class="{ 'd-md-none': orderMenuNarrowOnly }"
        data-id="hilos-table-order"
      >
        <HilosDropdown
          :model-value="activeOrderKey"
          :disabled="!controlsAvailable"
          :options="orderOptions"
          :menu-aria-label="TABLE_ORDER_COPY.menu"
          @update:model-value="onOrder"
        >
          <template #toggle>
            <span class="text-truncate"
              >{{ TABLE_ORDER_COPY.menu }}: {{ orderLabel }}</span
            >
          </template>
          <template #option="{ option, selected, select }">
            <button
              type="button"
              class="dropdown-item d-flex align-items-center justify-content-between gap-2"
              :class="{
                active: selected,
                'd-md-none': narrowOrderKeys.has(option.value),
              }"
              role="option"
              :aria-selected="selected"
              :data-id="`hilos-table-order-${option.value}`"
              @click="select()"
            >
              <span class="text-truncate">{{ option.label }}</span>
              <template v-if="staleOrderKeys.has(option.value)">
                <i
                  class="bi bi-snow"
                  :data-id="`hilos-table-order-stale-${option.value}`"
                  aria-hidden="true"
                ></i>
                <span class="visually-hidden">{{
                  TABLE_STALENESS_COPY.sortWarning
                }}</span>
              </template>
              <i
                v-if="selected"
                class="bi bi-check2 flex-shrink-0"
                aria-hidden="true"
              ></i>
            </button>
          </template>
        </HilosDropdown>
      </div>

      <!-- The button says only its word: the number of filters holding a value is
      said once, on the badge above, which stays on a narrow screen because the
      reset lives nowhere else. -->
      <button
        v-if="filters.length > 0"
        type="button"
        class="btn btn-sm btn-outline-secondary d-md-none"
        data-id="hilos-table-filters-open"
        :disabled="!controlsAvailable"
        @click="filtersOpen = true"
      >
        Filters
      </button>

      <div
        v-if="auxiliaryActions.length > 0"
        class="d-flex flex-wrap gap-2"
        :class="views ? 'mw-100 toast-body p-0' : 'ms-auto'"
        role="group"
        aria-label="List actions"
        data-id="hilos-table-actions"
      >
        <button
          v-for="action in auxiliaryActions"
          :key="action.key"
          type="button"
          class="btn btn-sm btn-outline-secondary"
          :class="{ 'mw-100': views }"
          :data-id="`hilos-table-action-${action.key}`"
          @click="action.press()"
        >
          <i
            v-if="action.icon"
            :class="['bi me-1', action.icon]"
            aria-hidden="true"
          ></i
          >{{ action.label }}
        </button>
      </div>

      <!-- Bootstrap's toast body provides word wrapping in both directions. -->
      <div
        v-if="views"
        class="d-flex flex-wrap align-items-center justify-content-end gap-2 ms-auto mw-100 toast-body p-0"
      >
        <div
          class="btn-group btn-group-sm flex-shrink-0"
          role="group"
          :aria-label="TABLE_VIEW_COPY.group"
          data-id="hilos-table-view"
        >
          <button
            v-for="choice in views.order"
            :key="choice"
            type="button"
            class="btn btn-outline-secondary"
            :class="{ active: tableView === choice }"
            :aria-pressed="tableView === choice"
            :data-id="`hilos-table-view-${choice}`"
            @click="controller.setView(choice)"
          >
            <i
              :class="[
                'bi me-1',
                choice === 'table' ? 'bi-list-ul' : 'bi-grid-3x2-gap',
              ]"
              aria-hidden="true"
            ></i
            >{{ TABLE_VIEW_COPY[choice] }}
          </button>
        </div>
        <button
          v-if="mainAction"
          type="button"
          class="btn btn-sm btn-primary mw-100"
          data-id="hilos-table-main-action"
          @click="mainAction.press()"
        >
          {{ mainAction.label }}
        </button>
      </div>
      <button
        v-else-if="mainAction"
        type="button"
        class="btn btn-sm btn-primary ms-auto"
        data-id="hilos-table-main-action"
        @click="mainAction.press()"
      >
        {{ mainAction.label }}
      </button>
    </div>

    <!-- Under the same condition as the button that opens it: a table with no
    filters has nothing to show here, and a dialog no button can reach is markup
    for nobody. -->
    <HilosModal
      v-if="filters.length > 0"
      v-model="filtersOpen"
      title="Filters"
      initial-focus="inner"
    >
      <div class="d-flex flex-column gap-3">
        <HilosTableFilterControl
          v-for="view in filters"
          :key="filterKey(view)"
          :view="view"
          :disabled="!controlsAvailable"
          :controller="controller"
          placement="modal"
        />
      </div>
      <template #actions="{ requestClose }">
        <button
          type="button"
          class="btn btn-primary"
          data-id="hilos-table-filters-done"
          @click="requestClose()"
        >
          Done
        </button>
      </template>
    </HilosModal>
  </div>
</template>
