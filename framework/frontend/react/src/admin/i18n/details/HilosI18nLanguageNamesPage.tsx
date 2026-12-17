import { useContext, useEffect, useMemo, useState } from 'react'
import { computedSignal, HilosPages } from '@hilos/core/base'
import {
  createHilosI18nLanguageCard,
  createHilosI18nLanguageNameDeleteWindow,
  createHilosI18nLanguageNameWindow,
  createHilosI18nNamesTable,
  HILOS_I18N_LANGUAGE_NAMES,
  HILOS_I18N_LANGUAGE_NAME_COPY,
  HILOS_I18N_LANGUAGE_NAME_DELETE_COPY,
  HILOS_I18N_LANGUAGE_MARKS,
  type HilosI18nLanguageContext,
  type HilosI18nNameRow,
} from '@hilos/core/admin/i18n'
import { HilosAdminPage } from '../../../HilosAdminPage.js'
import { LoadingButton } from '../../../LoadingButton.js'
import { HilosRouterContext } from '../../../hilosRouterContext.js'
import { usePageInstanceName } from '../../../usePageInstanceName.js'
import { useSignal } from '../../../useSignal.js'
import { HilosI18nLanguageNameDelete } from './HilosI18nLanguageNameDelete.js'
import { HilosI18nLanguageNameWindow } from './HilosI18nLanguageNameWindow.js'
import { HilosI18nNamesTable } from './HilosI18nNamesTable.js'

/** The project supplies the page's existing language context. */
export interface HilosI18nLanguageNamesPageProps {
  context: HilosI18nLanguageContext
}

/** Names and corrections of the id-addressed language, over the shared core. */
export function HilosI18nLanguageNamesPage({
  context,
}: HilosI18nLanguageNamesPageProps) {
  const router = useContext(HilosRouterContext)
  if (!router)
    throw new Error(
      'HilosI18nLanguageNamesPage requires a provided Hilos router.',
    )
  const route = useSignal(router.currentRoute)
  const [binding, setBinding] = useState({ context, revision: 0 })
  if (binding.context !== context)
    setBinding({ context, revision: binding.revision + 1 })
  const languageId = (route.params.languageId as string | undefined) ?? ''
  return (
    <LanguageNames
      key={`${binding.revision}:${languageId}`}
      context={context}
    />
  )
}

function LanguageNames({ context }: HilosI18nLanguageNamesPageProps) {
  const router = useContext(HilosRouterContext)!
  const language = useMemo(
    () =>
      computedSignal(
        () =>
          (router.currentRoute.get().params.languageId as string | undefined) ??
          '',
      ),
    [router],
  )
  const rawCard = useMemo(() => createHilosI18nLanguageCard(context), [context])
  const liveCard = useMemo(
    () =>
      computedSignal(() => {
        const current = rawCard.get()
        return current !== null &&
          String(current.languageId) ===
            String(router.currentRoute.get().params.languageId)
          ? current
          : null
      }),
    [rawCard, router],
  )
  const name = useMemo(
    () =>
      computedSignal(() => {
        const page = context.scopes.page()?.key
        if (
          page !== HilosPages.I18N_LANGUAGE &&
          page !== HilosPages.I18N_LANGUAGE_NAMES &&
          page !== HilosPages.I18N_LANGUAGE_LOCALES
        )
          return undefined
        return liveCard.get()?.nativeName
      }),
    [context, liveCard],
  )
  usePageInstanceName(context.scopes, HilosPages.I18N_LANGUAGE, name)
  const card = useSignal(liveCard),
    loading = useSignal(router.pageLoading)
  const names = useMemo(
    () =>
      createHilosI18nNamesTable(
        context,
        HILOS_I18N_LANGUAGE_NAMES,
        computedSignal(() =>
          String(liveCard.get()?.languageId) === language.get()
            ? (liveCard.get()?.languageId ?? null)
            : null,
        ),
      ),
    [context, language, liveCard],
  )
  const nameWindow = useMemo(
    () =>
      createHilosI18nLanguageNameWindow(
        names.controller,
        liveCard,
        computedSignal((): string => {
          const held = nameWindow.target.get()
          return (
            liveCard.get()?.code ??
            (String(held?.languageId) === language.get()
              ? (held?.languageCode ?? '')
              : '')
          )
        }),
        context,
      ),
    [names, liveCard, language, context],
  )
  const remove = useMemo(
    () =>
      createHilosI18nLanguageNameDeleteWindow(
        context,
        names.controller,
        liveCard,
      ),
    [context, names, liveCard],
  )
  useEffect(() => {
    names.start()
    remove.start()
    return () => {
      remove.dispose()
      names.controller.releaseFocus()
      names.dispose()
    }
  }, [names, remove])
  const nameCopy = HILOS_I18N_LANGUAGE_NAME_COPY,
    copy = HILOS_I18N_LANGUAGE_NAME_DELETE_COPY
  function openName(
    row: HilosI18nNameRow,
    localeId: number | null = null,
  ): void {
    if (nameWindow.saving.get() || remove.saving.get()) return
    remove.close()
    nameWindow.open(row.rowKey, localeId)
  }
  function openDelete(row: HilosI18nNameRow, localeId?: number): void {
    if (remove.openState.get() || nameWindow.saving.get()) return
    nameWindow.close()
    remove.open(row.rowKey, localeId)
  }
  return (
    <HilosAdminPage
      page={HilosPages.I18N_LANGUAGE_NAMES}
      headKind="entity"
      tabsLabel="Language pages"
      headVisual={
        card ? (
          <span
            className="hilos-avatar-md rounded-3 bg-secondary-subtle text-body-emphasis d-inline-flex align-items-center justify-content-center flex-shrink-0 fw-semibold text-uppercase"
            aria-hidden="true"
            data-id="language-head-tile"
          >
            {card.code}
          </span>
        ) : undefined
      }
      headBadges={
        card ? (
          <>
            {card.summary.isDefault && (
              <span
                className={`badge ${HILOS_I18N_LANGUAGE_MARKS.default.tone}`}
                title={HILOS_I18N_LANGUAGE_MARKS.default.label}
                data-id="language-head-default"
              >
                <i
                  className={`bi ${HILOS_I18N_LANGUAGE_MARKS.default.icon}`}
                  aria-hidden="true"
                />
                <span className="visually-hidden">
                  {HILOS_I18N_LANGUAGE_MARKS.default.label}
                </span>
              </span>
            )}
            {card.summary.isOwn && (
              <span
                className={`badge ${HILOS_I18N_LANGUAGE_MARKS.own.tone}`}
                title={HILOS_I18N_LANGUAGE_MARKS.own.label}
                data-id="language-head-own"
              >
                <i
                  className={`bi ${HILOS_I18N_LANGUAGE_MARKS.own.icon}`}
                  aria-hidden="true"
                />
                <span className="visually-hidden">
                  {HILOS_I18N_LANGUAGE_MARKS.own.label}
                </span>
              </span>
            )}
          </>
        ) : undefined
      }
      headDescription={
        card ? (
          <p
            className="text-body-secondary mb-0"
            data-id="language-head-direction"
          >
            {card.rtl ? 'Right to left' : 'Left to right'}
          </p>
        ) : undefined
      }
    >
      {card ? (
        <>
          <HilosI18nNamesTable
            controller={names.controller}
            nameActions={(row) => (
              <>
                <button
                  type="button"
                  className={`btn btn-sm ${row.name === null ? 'btn-primary' : 'btn-outline-primary'}`}
                  aria-label={nameCopy.open(
                    row.name === null,
                    card.nativeName,
                    row.nativeName,
                  )}
                  data-id={`i18n-language-name-${row.name === null ? 'add' : 'edit'}-${row.code}`}
                  onClick={() => openName(row)}
                >
                  <i
                    className={`bi ${row.name === null ? 'bi-plus-lg' : 'bi-pencil'}`}
                    aria-hidden="true"
                  />
                </button>
                {row.name !== null && (
                  <LoadingButton
                    className="btn-sm btn-outline-danger"
                    aria-label={copy.baseLabel(row.nativeName)}
                    data-id={`i18n-names-delete-${row.code}`}
                    onClick={() => openDelete(row)}
                  >
                    <i className="bi bi-trash" aria-hidden="true" />
                  </LoadingButton>
                )}
              </>
            )}
            correctionActions={(row, correction) => (
              <>
                {row.name !== null && (
                  <button
                    type="button"
                    className={`btn btn-sm ${correction.name === null ? 'btn-primary' : 'btn-outline-primary'}`}
                    aria-label={nameCopy.open(
                      correction.name === null,
                      card.nativeName,
                      row.nativeName,
                      correction.localeCode,
                    )}
                    data-id={`i18n-language-name-locale-${correction.name === null ? 'add' : 'edit'}-${correction.localeCode}`}
                    onClick={() => openName(row, correction.localeId)}
                  >
                    <i
                      className={`bi ${correction.name === null ? 'bi-plus-lg' : 'bi-pencil'}`}
                      aria-hidden="true"
                    />
                  </button>
                )}
                {correction.name !== null && (
                  <LoadingButton
                    className="btn-sm btn-outline-danger"
                    aria-label={copy.overrideLabel(correction.localeCode)}
                    data-id={`i18n-names-delete-${correction.localeCode}`}
                    onClick={() => openDelete(row, correction.localeId)}
                  >
                    <i className="bi bi-trash" aria-hidden="true" />
                  </LoadingButton>
                )}
              </>
            )}
          />
        </>
      ) : loading ? (
        <div
          className="placeholder-glow"
          role="status"
          aria-label="Loading language"
        >
          <span className="placeholder col-6 d-block mb-2 rounded" />
          <span className="placeholder col-4 d-block rounded" />
        </div>
      ) : (
        <p
          className="alert alert-secondary"
          role="status"
          data-id="language-card-unavailable"
        >
          Language details are no longer available.
        </p>
      )}
      <HilosI18nLanguageNameDelete remove={remove} context={context} />
      <HilosI18nLanguageNameWindow window={nameWindow} />
    </HilosAdminPage>
  )
}
