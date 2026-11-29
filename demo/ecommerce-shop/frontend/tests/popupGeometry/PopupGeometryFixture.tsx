import { useEffect, useState } from 'react'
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
} from '@hilos/react/base'

// The phone's filter dialog gets its height from its controls. Give the date
// range enough room below its anchor to measure inline placement there.
const otherFilters: readonly HilosTableFilter[] = [
  { kind: 'toggle', key: 'active', label: 'Active', on: true },
  { kind: 'toggle', key: 'reviewed', label: 'Reviewed', on: true },
  { kind: 'toggle', key: 'visible', label: 'Visible', on: true },
  { kind: 'toggle', key: 'featured', label: 'Featured', on: true },
  { kind: 'toggle', key: 'pinned', label: 'Pinned', on: true },
]

function createTable() {
  const scope = new Scope('page', 'popup-geometry')
  const record = { type: 'record', id: 'sample' }
  ingest(scope, { entities: { record: { id: record.id, name: 'Sample' } } })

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
  return table
}

function FixtureRow({ edge }: { readonly edge: 'start' | 'end' }) {
  const [table] = useState(createTable)
  const [picker] = useState(() =>
    createDateTimePickerController({
      kind: 'datetime',
      count: 'range',
      value: null,
      timeZone: 'Europe/Warsaw',
      today: () => '2026-10-17',
    }),
  )
  useEffect(
    () => () => {
      picker.dispose()
      table.dispose()
    },
    [picker, table],
  )

  const alignment =
    edge === 'start' ? 'justify-content-start' : 'justify-content-end'
  return (
    <div
      className={`d-flex flex-wrap gap-2 ${alignment}`}
      data-id={`popup-geometry-${edge}`}
    >
      <div className={`d-flex w-100 gap-2 ${alignment}`}>
        <HilosLanguageMenu />
        <HilosThemeMenu />
      </div>
      <div className={`d-flex w-100 ${alignment}`}>
        <div className="col-auto col-md-2 col-lg-1">
          <HilosViewportTable
            controller={table}
            cells={{ name: (row) => row.name }}
          />
        </div>
      </div>
      <div className="col-12 col-md-3 col-lg-2">
        <HilosDateTimePicker
          id={`popup-picker-${edge}`}
          picker={picker}
          label="Period, Europe/Warsaw"
        />
      </div>
    </div>
  )
}

/** Mount the real SDK controls at both edges of the viewport. */
export function PopupGeometryFixture() {
  return (
    <main className="d-flex flex-column gap-3" data-id="popup-geometry-fixture">
      <FixtureRow edge="start" />
      <FixtureRow edge="end" />
    </main>
  )
}
