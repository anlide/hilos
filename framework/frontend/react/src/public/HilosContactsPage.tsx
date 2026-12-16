// HilosContactsPage — the public /contacts page: live contact blocks and links
// read from the `hilosPublicContacts` page list and `introLine` page data. Shows
// a loading notice before the first server answer (including on SSR), the
// optional intro line above either the empty state or the ordered contact
// blocks, and drops empty blocks live when their last visible contact leaves.
// Styling is Bootstrap classes only, no CSS of its own (styling-rules.md).
import { useMemo } from 'react'
import {
  createHilosPublicContacts,
  type HilosStaticPageNavigation,
  type ScopeManager,
} from '@hilos/core/base'

import { HilosStaticPage } from '../HilosStaticPage.js'
import { useSignal } from '../useSignal.js'

/** Props for {@link HilosContactsPage}. */
export interface HilosContactsPageProps {
  /** The application's scope manager carrying the live contacts page scope. */
  scopes: ScopeManager
  /** Optional navigation across sibling public pages. */
  navigation?: HilosStaticPageNavigation
}

/**
 * The /contacts page: the intro line and the visible contact blocks, live.
 *
 * @param props The scope manager and optional public-page navigation.
 */
export function HilosContactsPage({
  scopes,
  navigation,
}: HilosContactsPageProps) {
  const source = useMemo(() => createHilosPublicContacts(scopes), [scopes])
  const state = useSignal(source)

  return (
    <HilosStaticPage
      title="Contacts"
      icon="bi-person-lines-fill"
      navigation={navigation}
    >
      {state.loading ? (
        <p className="text-body-secondary" data-id="contacts-loading">
          Loading contacts…
        </p>
      ) : (
        <>
          {state.introLine !== '' && (
            <p className="lead mb-4" data-id="contacts-intro-line">
              {state.introLine}
            </p>
          )}
          {state.blocks.length === 0 ? (
            <p className="text-body-secondary mb-0" data-id="contacts-empty">
              No contacts yet.
            </p>
          ) : (
            state.blocks.map((block) => (
              <section key={block.id} className="mb-4" data-id="contacts-block">
                <h2 className="h5 mb-1">{block.title}</h2>
                {block.description !== null && block.description !== '' && (
                  <p className="text-body-secondary mb-2">
                    {block.description}
                  </p>
                )}
                <ul className="list-unstyled d-flex flex-column gap-2 mb-0">
                  {block.contacts.map((contact) => (
                    <li key={contact.id}>
                      <a
                        href={contact.href}
                        className="d-inline-flex align-items-center gap-2 text-break"
                        data-id="contacts-link"
                      >
                        <i
                          className={`bi ${contact.icon} flex-shrink-0`}
                          aria-hidden="true"
                        />
                        <span>{contact.displayText}</span>
                      </a>
                    </li>
                  ))}
                </ul>
              </section>
            ))
          )}
        </>
      )}
    </HilosStaticPage>
  )
}
