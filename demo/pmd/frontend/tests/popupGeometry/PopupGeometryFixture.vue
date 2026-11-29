<script setup lang="ts">
import {
  createDateTimePickerController,
  ingest,
  Scope,
  TableViewportController,
  type HilosTableFilter,
} from '@hilos/core/base'
import {
  HilosDateTimePicker,
  HilosLanguageMenu,
  HilosThemeMenu,
  HilosViewportTable,
} from '@hilos/vue/base'
import { onScopeDispose } from 'vue'

const scope = new Scope('page', 'popup-geometry')
const record = { type: 'record', id: 'sample' }
ingest(scope, { entities: { record: { id: record.id, name: 'Sample' } } })

// The phone's filter dialog gets its height from its controls. Give the date
// range enough room below its anchor to measure inline placement there.
const otherFilters: readonly HilosTableFilter[] = [
  { kind: 'toggle', key: 'active', label: 'Active', on: true },
  { kind: 'toggle', key: 'reviewed', label: 'Reviewed', on: true },
  { kind: 'toggle', key: 'visible', label: 'Visible', on: true },
  { kind: 'toggle', key: 'featured', label: 'Featured', on: true },
  { kind: 'toggle', key: 'pinned', label: 'Pinned', on: true },
]

const rows = (['start', 'end'] as const).map((edge) => {
  const picker = createDateTimePickerController({
    kind: 'datetime',
    count: 'range',
    value: null,
    timeZone: 'Europe/Warsaw',
    today: () => '2026-10-17',
  })
  const table = new TableViewportController({
    frame: {
      title: 'Records',
      columns: [{ key: 'name', label: 'Name', source: 'record' }],
      filters: [
        {
          kind: 'date_range',
          fromKey: 'from',
          toKey: 'to',
          label: 'Dates',
        },
        ...otherFilters,
      ],
    },
    resolve: () => ({
      name: String(scope.entities.signal(record).get()?.fields.name ?? ''),
    }),
    sendViewport: () => {},
  })
  table.ingestSubscriptionWindow(
    [{ rowKey: record.id, slots: { record } }],
    1,
    true,
    null,
    null,
    10,
    undefined,
    {},
    [],
  )
  onScopeDispose(() => {
    picker.dispose()
    table.dispose()
  })

  return {
    edge,
    alignment:
      edge === 'start' ? 'justify-content-start' : 'justify-content-end',
    picker,
    table,
  }
})
</script>

<template>
  <main class="d-flex flex-column gap-3" data-id="popup-geometry-fixture">
    <div
      v-for="{ edge, alignment, picker, table } in rows"
      :key="edge"
      class="d-flex flex-wrap gap-2"
      :class="alignment"
      :data-id="`popup-geometry-${edge}`"
    >
      <div class="d-flex w-100 gap-2" :class="alignment">
        <HilosLanguageMenu />
        <HilosThemeMenu />
      </div>
      <div class="d-flex w-100" :class="alignment">
        <div class="col-auto col-md-2 col-lg-1">
          <HilosViewportTable :controller="table">
            <template #cell-name="{ row }">{{ row.name }}</template>
          </HilosViewportTable>
        </div>
      </div>
      <div class="col-12 col-md-3 col-lg-2">
        <HilosDateTimePicker
          :id="`popup-picker-${edge}`"
          :picker="picker"
          label="Period, Europe/Warsaw"
        />
      </div>
    </div>
  </main>
</template>
