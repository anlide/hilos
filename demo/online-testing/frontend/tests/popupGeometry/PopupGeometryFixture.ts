import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  inject,
} from '@angular/core'
import {
  HilosDateTimePicker,
  HilosLanguageMenu,
  HilosTableCell,
  HilosThemeMenu,
  HilosViewportTable,
} from '@hilos/angular/base'
import {
  createDateTimePickerController,
  ingest,
  Scope,
  TableViewportController,
  type HilosTableFilter,
} from '@hilos/core/base'

// The phone's filter dialog gets its height from its controls. Give the date
// range enough room below its anchor to measure inline placement there.
const otherFilters: readonly HilosTableFilter[] = [
  { kind: 'toggle', key: 'active', label: 'Active', on: true },
  { kind: 'toggle', key: 'reviewed', label: 'Reviewed', on: true },
  { kind: 'toggle', key: 'visible', label: 'Visible', on: true },
  { kind: 'toggle', key: 'featured', label: 'Featured', on: true },
  { kind: 'toggle', key: 'pinned', label: 'Pinned', on: true },
]

function createTable(edge: 'start' | 'end') {
  const scope = new Scope('page', `popup-geometry-${edge}`)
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
      name: String(scope.entities.signal(record).get()?.fields['name'] ?? ''),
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

function createRow(edge: 'start' | 'end') {
  return {
    edge,
    alignment:
      edge === 'start' ? 'justify-content-start' : 'justify-content-end',
    table: createTable(edge),
    picker: createDateTimePickerController({
      kind: 'datetime',
      count: 'range',
      value: null,
      timeZone: 'Europe/Warsaw',
      today: () => '2026-10-17',
    }),
  }
}

/** Mount the real SDK controls at both edges of the viewport. */
@Component({
  selector: 'popup-geometry-fixture',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    HilosDateTimePicker,
    HilosLanguageMenu,
    HilosTableCell,
    HilosThemeMenu,
    HilosViewportTable,
  ],
  template: `
    <main class="d-flex flex-column gap-3" data-id="popup-geometry-fixture">
      @for (row of rows; track row.edge) {
        <div
          class="d-flex flex-wrap gap-2"
          [class]="row.alignment"
          [attr.data-id]="'popup-geometry-' + row.edge"
        >
          <div class="d-flex w-100 gap-2" [class]="row.alignment">
            <hilos-language-menu />
            <hilos-theme-menu />
          </div>
          <div class="d-flex w-100" [class]="row.alignment">
            <div class="col-auto col-md-2 col-lg-1">
              <hilos-viewport-table [controller]="row.table">
                <ng-template hilosTableCell="name" let-row>
                  {{ row.name }}
                </ng-template>
              </hilos-viewport-table>
            </div>
          </div>
          <div class="col-12 col-md-3 col-lg-2">
            <hilos-date-time-picker
              [id]="'popup-picker-' + row.edge"
              [picker]="row.picker"
              label="Period, Europe/Warsaw"
            />
          </div>
        </div>
      }
    </main>
  `,
})
export class PopupGeometryFixture {
  protected readonly rows = [createRow('start'), createRow('end')]

  constructor() {
    inject(DestroyRef).onDestroy(() => {
      for (const row of this.rows) {
        row.picker.dispose()
        row.table.dispose()
      }
    })
  }
}
