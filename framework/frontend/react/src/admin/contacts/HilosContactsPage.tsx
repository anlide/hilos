// Admin /hilos/contacts page: the section view rendering the intro line, every
// contact block and contact (including empty blocks and hidden contacts) in
// `(position, id)` order under the shared section head. A viewer of the admin
// view mode sees the same page: the server already opens the intro line, every
// block and every contact to them. Styling is Bootstrap classes only, no CSS of
// its own (styling-rules.md).
import { useMemo } from 'react'
import {
  createHilosContactsAdmin,
  type HilosContactsAdminContext,
} from '@hilos/core/admin/contacts'
import { HilosPages } from '@hilos/core/base'

import { HilosAdminPage } from '../../HilosAdminPage.js'
import { HilosSkeleton } from '../../HilosSkeleton.js'
import { useSignal } from '../../useSignal.js'
import { HilosContactRow } from './HilosContactRow.js'

/** Props for {@link HilosContactsPage}. */
export interface HilosContactsPageProps {
  /** The project's current page scopes and action lifecycle. */
  context: HilosContactsAdminContext
}

/**
 * Draw the Contacts section: the intro line and every block with its contacts.
 *
 * @param props The project's page scopes and action lifecycle.
 */
export function HilosContactsPage({ context }: HilosContactsPageProps) {
  const source = useMemo(() => createHilosContactsAdmin(context), [context])
  const state = useSignal(source)

  return (
    <HilosAdminPage page={HilosPages.CONTACTS} headKind="section">
      {state.loading ? (
        <HilosSkeleton />
      ) : (
        <div data-id="contacts-admin-content">
          <section
            className="border rounded-3 p-3 mb-4"
            data-id="contacts-admin-intro"
          >
            <div className="d-flex align-items-center justify-content-between gap-2 mb-1">
              <h2 className="h6 text-uppercase text-body-secondary mb-0">
                Intro line
              </h2>
            </div>
            {state.introLine !== '' ? (
              <p
                className="mb-0 text-break"
                data-id="contacts-admin-intro-line"
              >
                {state.introLine}
              </p>
            ) : (
              <p
                className="mb-0 text-body-secondary"
                data-id="contacts-admin-intro-empty"
              >
                No intro line set.
              </p>
            )}
          </section>

          <div className="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h2 className="h6 text-uppercase text-body-secondary mb-0">
              Blocks
            </h2>
          </div>

          {state.blocks.length === 0 ? (
            <div
              className="border rounded-3 p-4 text-center text-body-secondary"
              data-id="contacts-admin-empty"
            >
              No contact blocks yet.
            </div>
          ) : (
            state.blocks.map((block) => (
              <section
                key={block.id}
                className="card mb-3"
                data-id={`contacts-admin-block-${block.id}`}
              >
                <div className="card-header d-flex flex-wrap align-items-start justify-content-between gap-2">
                  <div className="min-w-0">
                    <h3 className="h5 mb-0 text-break">{block.title}</h3>
                    {block.description ? (
                      <p className="small text-body-secondary mb-0 mt-1 text-break">
                        {block.description}
                      </p>
                    ) : null}
                  </div>
                </div>
                {block.contacts.length === 0 ? (
                  <div className="card-body">
                    <p
                      className="small text-body-secondary mb-0"
                      data-id="contacts-admin-block-empty"
                    >
                      No contacts in this block yet.
                    </p>
                  </div>
                ) : (
                  <ul className="list-group list-group-flush">
                    {block.contacts.map((contact) => (
                      <HilosContactRow key={contact.id} contact={contact} />
                    ))}
                  </ul>
                )}
              </section>
            ))
          )}
        </div>
      )}
    </HilosAdminPage>
  )
}
