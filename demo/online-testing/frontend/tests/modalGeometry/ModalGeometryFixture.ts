import {
  ChangeDetectionStrategy,
  Component,
  linkedSignal,
  signal,
} from '@angular/core'
import { HilosLongText, HilosModal } from '@hilos/angular/base'

// The modal's own geometry stand: a test-only page with no server behind it.
// The page is taller than the window on every screen of the norm, and the modal
// shows what a process printed — a first line with nowhere to wrap, then more
// lines than any of those screens can hold. The open button sticks to the top
// of the window. The modal opens a second one over itself, and that second
// modal lives only while the first is open. A separate ancestor, shorter than
// the window and itself scrolled, opens a short dialog of its own.

/** Enough ordinary paragraphs for the page to outgrow the window on every screen. */
const PAGE_PARAGRAPHS = 60

/** How many short lines follow the unbroken one. */
const OUTPUT_STEPS = 80

/** A 400-character hex digest: one word, with no place to break it. */
const DIGEST = '0123456789abcdef'.repeat(25)

/** The process output: an unbroken first line, then more lines than fit. */
const OUTPUT = [
  `sha256:${DIGEST}`,
  ...Array.from(
    { length: OUTPUT_STEPS },
    (_, index) => `step ${String(index + 1).padStart(2, '0')}: ok`,
  ),
].join('\n')

const PARAGRAPHS = Array.from(
  { length: PAGE_PARAGRAPHS },
  (_, index) => index + 1,
)

/** Mount the real modal and long-text controls for the geometry stand. */
@Component({
  selector: 'modal-geometry-fixture',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [HilosLongText, HilosModal],
  template: `
    <main class="container py-3" data-id="modal-geometry-fixture">
      <h1 class="h4">Modal geometry fixture</h1>
      <button
        type="button"
        class="btn btn-primary position-sticky top-0"
        data-id="modal-geometry-open"
        (click)="open.set(true)"
      >
        Open modal
      </button>
      @for (n of paragraphs; track n) {
        <p>
          Paragraph {{ n }} of the page behind the dialog. It is ordinary text
          that wraps between words, and there is enough of it for the page to
          stand taller than the window.
        </p>
      }
      <hilos-modal
        [(open)]="open"
        title="Why the run failed"
        initialFocus="dialog"
        [copyText]="output"
      >
        <p class="mb-0" data-id="modal-geometry-body-start">Start of output</p>
        <hilos-long-text
          kind="output"
          [text]="output"
          [dataId]="'modal-geometry-output'"
        />
        <p class="mb-0" data-id="modal-geometry-body-end">End of output</p>
        <ng-template #modalActions let-requestClose="requestClose">
          <button
            type="button"
            class="btn btn-outline-secondary"
            data-id="modal-geometry-nested-open"
            (click)="nestedOpen.set(true)"
          >
            Details
          </button>
          <button
            type="button"
            class="btn btn-secondary"
            data-id="modal-geometry-close"
            (click)="requestClose()"
          >
            Close
          </button>
        </ng-template>
      </hilos-modal>
      @if (open()) {
        <hilos-modal
          [(open)]="nestedOpen"
          title="Nested details"
          initialFocus="dialog"
        >
          <hilos-long-text
            kind="output"
            [text]="output"
            [dataId]="'modal-geometry-nested-output'"
          />
          <ng-template #modalActions let-requestClose="requestClose">
            <button
              type="button"
              class="btn btn-secondary"
              data-id="modal-geometry-nested-close"
              (click)="requestClose()"
            >
              Close
            </button>
          </ng-template>
        </hilos-modal>
      }
    </main>
    <div class="vh-100">
      <div
        class="position-relative overflow-auto h-50 w-75"
        data-id="modal-geometry-ancestor"
      >
        <button
          type="button"
          class="btn btn-primary position-sticky top-0"
          data-id="modal-geometry-ancestor-open"
          (click)="ancestorOpen.set(true)"
        >
          Open short dialog
        </button>
        @for (n of paragraphs; track n) {
          <p>
            Paragraph {{ n }} of the page behind the dialog. It is ordinary text
            that wraps between words, and there is enough of it for the page to
            stand taller than the window.
          </p>
        }
        <hilos-modal
          [(open)]="ancestorOpen"
          title="Short notice"
          initialFocus="dialog"
        >
          <p class="mb-0" data-id="modal-geometry-ancestor-body">
            A short dialog inside a scrolled box.
          </p>
          <ng-template #modalActions let-requestClose="requestClose">
            <button
              type="button"
              class="btn btn-secondary"
              data-id="modal-geometry-ancestor-close"
              (click)="requestClose()"
            >
              Close
            </button>
          </ng-template>
        </hilos-modal>
      </div>
    </div>
  `,
})
export class ModalGeometryFixture {
  protected readonly open = signal(false)

  /** Closes with the parent: any change of `open` returns it to closed. */
  protected readonly nestedOpen = linkedSignal({
    source: this.open,
    computation: () => false,
  })

  protected readonly ancestorOpen = signal(false)
  protected readonly output = OUTPUT
  protected readonly paragraphs = PARAGRAPHS
}
