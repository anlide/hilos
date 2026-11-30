// The modal's own geometry stand: a test-only page with no server behind it.
// The page is taller than the window on every screen of the norm, and the modal
// shows what a process printed — a first line with nowhere to wrap, then more
// lines than any of those screens can hold — so the spec can ask whether the
// dialog keeps its head and foot on screen, scrolls its body, and never scrolls
// sideways. The open button sticks to the top of the window, so the page can be
// scrolled before the modal opens; the modal opens a second one over itself, so
// the spec can ask what a wheel or a finger moves while one or two layers are
// open. The second modal lives only while the first is open.
import { useState } from 'react'
import { HilosLongText, HilosModal } from '@hilos/react/base'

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

/** A tall page and two dialogs of process output, with no product bootstrap. */
export function ModalGeometryFixture() {
  const [open, setOpen] = useState(false)
  const [nestedOpen, setNestedOpen] = useState(false)

  function closeDialog(): void {
    setOpen(false)
    setNestedOpen(false)
  }

  return (
    <main className="container py-3" data-id="modal-geometry-fixture">
      <h1 className="h4">Modal geometry fixture</h1>
      <button
        type="button"
        className="btn btn-primary position-sticky top-0"
        data-id="modal-geometry-open"
        onClick={() => setOpen(true)}
      >
        Open modal
      </button>
      {Array.from({ length: PAGE_PARAGRAPHS }, (_, index) => {
        const n = index + 1
        return (
          <p key={n}>
            Paragraph {n} of the page behind the dialog. It is ordinary text
            that wraps between words, and there is enough of it for the page to
            stand taller than the window.
          </p>
        )
      })}
      <HilosModal
        open={open}
        title="Why the run failed"
        initialFocus="dialog"
        copyText={OUTPUT}
        onClose={closeDialog}
        actions={({ requestClose }) => (
          <>
            <button
              type="button"
              className="btn btn-outline-secondary"
              data-id="modal-geometry-nested-open"
              onClick={() => setNestedOpen(true)}
            >
              Details
            </button>
            <button
              type="button"
              className="btn btn-secondary"
              data-id="modal-geometry-close"
              onClick={requestClose}
            >
              Close
            </button>
          </>
        )}
      >
        <p className="mb-0" data-id="modal-geometry-body-start">
          Start of output
        </p>
        <HilosLongText
          kind="output"
          text={OUTPUT}
          dataId="modal-geometry-output"
        />
        <p className="mb-0" data-id="modal-geometry-body-end">
          End of output
        </p>
      </HilosModal>
      {open ? (
        <HilosModal
          open={nestedOpen}
          title="Nested details"
          initialFocus="dialog"
          onClose={() => setNestedOpen(false)}
          actions={({ requestClose }) => (
            <button
              type="button"
              className="btn btn-secondary"
              data-id="modal-geometry-nested-close"
              onClick={requestClose}
            >
              Close
            </button>
          )}
        >
          <HilosLongText
            kind="output"
            text={OUTPUT}
            dataId="modal-geometry-nested-output"
          />
        </HilosModal>
      ) : null}
    </main>
  )
}
