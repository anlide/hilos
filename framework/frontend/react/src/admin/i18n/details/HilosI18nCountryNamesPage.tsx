import { useContext, useEffect, useMemo, useState } from 'react'
import { computedSignal, HilosPages } from '@hilos/core/base'
import {
  createHilosI18nCountryCard,
  createHilosI18nCountryNameDeleteWindow,
  createHilosI18nCountryNameWindow,
  createHilosI18nNamesTable,
  HILOS_I18N_COUNTRY_NAMES,
  HILOS_I18N_COUNTRY_NAME_COPY,
  HILOS_I18N_COUNTRY_NAME_DELETE_COPY,
  HILOS_I18N_COUNTRY_MARKS,
  hilosI18nCountryDisplayName,
  type HilosI18nCountryContext,
  type HilosI18nNameRow,
} from '@hilos/core/admin/i18n'
import { HilosAdminPage } from '../../../HilosAdminPage.js'
import { LoadingButton } from '../../../LoadingButton.js'
import { HilosRouterContext } from '../../../hilosRouterContext.js'
import { usePageInstanceName } from '../../../usePageInstanceName.js'
import { useSignal } from '../../../useSignal.js'
import { HilosI18nCountryNameDelete } from './HilosI18nCountryNameDelete.js'
import { HilosI18nCountryNameWindow } from './HilosI18nCountryNameWindow.js'
import { HilosI18nNamesTable } from './HilosI18nNamesTable.js'

/** The project supplies the page's existing country context. */
export interface HilosI18nCountryNamesPageProps {
  context: HilosI18nCountryContext
}

/** Names and corrections of the id-addressed country, over the shared core. */
export function HilosI18nCountryNamesPage({
  context,
}: HilosI18nCountryNamesPageProps) {
  const router = useContext(HilosRouterContext)
  if (!router)
    throw new Error(
      'HilosI18nCountryNamesPage requires a provided Hilos router.',
    )
  const route = useSignal(router.currentRoute)
  const [binding, setBinding] = useState({ context, revision: 0 })
  if (binding.context !== context)
    setBinding({ context, revision: binding.revision + 1 })
  const countryId = (route.params.countryId as string | undefined) ?? ''
  return (
    <CountryNames key={`${binding.revision}:${countryId}`} context={context} />
  )
}

function CountryNames({ context }: HilosI18nCountryNamesPageProps) {
  const router = useContext(HilosRouterContext)!
  const country = useMemo(
    () =>
      computedSignal(
        () =>
          (router.currentRoute.get().params.countryId as string | undefined) ??
          '',
      ),
    [router],
  )
  const rawCard = useMemo(() => createHilosI18nCountryCard(context), [context])
  const liveCard = useMemo(
    () =>
      computedSignal(() => {
        const current = rawCard.get()
        return current !== null &&
          String(current.countryId) ===
            String(router.currentRoute.get().params.countryId)
          ? current
          : null
      }),
    [rawCard, router],
  )
  // The shell is drawn here, under the hook's own re-render, so the head shows
  // the bound name in its first paint. The name belongs to the country.
  const name = useMemo(
    () =>
      computedSignal(() => {
        const page = context.scopes.page()?.key
        if (
          page !== HilosPages.I18N_COUNTRY &&
          page !== HilosPages.I18N_COUNTRY_NAMES
        )
          return undefined
        const current = liveCard.get()
        return current === null
          ? undefined
          : hilosI18nCountryDisplayName(current)
      }),
    [context, liveCard],
  )
  usePageInstanceName(context.scopes, HilosPages.I18N_COUNTRY, name)
  const card = useSignal(liveCard),
    loading = useSignal(router.pageLoading)
  const names = useMemo(
    () =>
      createHilosI18nNamesTable(
        context,
        HILOS_I18N_COUNTRY_NAMES,
        computedSignal(() =>
          String(liveCard.get()?.countryId) === country.get()
            ? (liveCard.get()?.countryId ?? null)
            : null,
        ),
      ),
    [context, country, liveCard],
  )
  const nameWindow = useMemo(
    () =>
      createHilosI18nCountryNameWindow(
        names.controller,
        liveCard,
        computedSignal((): string => {
          const held = nameWindow.target.get()
          return (
            liveCard.get()?.code ??
            (String(held?.countryId) === country.get()
              ? (held?.countryCode ?? '')
              : '')
          )
        }),
        context,
      ),
    [names, liveCard, country, context],
  )
  const remove = useMemo(
    () =>
      createHilosI18nCountryNameDeleteWindow(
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
  const nameCopy = HILOS_I18N_COUNTRY_NAME_COPY,
    copy = HILOS_I18N_COUNTRY_NAME_DELETE_COPY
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
      page={HilosPages.I18N_COUNTRY_NAMES}
      headKind="entity"
      tabsLabel="Country pages"
      preserveModalDraftsOnDelete
      modals={<HilosI18nCountryNameWindow window={nameWindow} />}
      headVisual={
        card ? (
          <span
            className="hilos-avatar-md rounded-3 bg-secondary-subtle text-body-emphasis d-inline-flex align-items-center justify-content-center flex-shrink-0 fw-semibold text-uppercase"
            aria-hidden="true"
            data-id="country-head-tile"
          >
            {card.code}
          </span>
        ) : undefined
      }
      headMeta={
        card ? (
          <span
            className="font-monospace small text-body-secondary text-uppercase"
            data-id="country-head-code"
          >
            {card.code}
          </span>
        ) : undefined
      }
      headBadges={
        card?.summary.isOwn ? (
          <span
            className={`badge ${HILOS_I18N_COUNTRY_MARKS.own.tone}`}
            title="This country is absent from the catalog and source."
            data-id="country-head-own"
          >
            <i
              className={`bi ${HILOS_I18N_COUNTRY_MARKS.own.icon}`}
              aria-hidden="true"
            />
            <span className="visually-hidden">
              {HILOS_I18N_COUNTRY_MARKS.own.label}. This country is absent from
              the catalog and source.
            </span>
          </span>
        ) : undefined
      }
      headDescription={
        card ? (
          <p
            className="text-body-secondary mb-0"
            data-id="country-head-description"
          >
            Currency {card.currencySymbol} {card.currencyCode} · Default locale{' '}
            {card.summary.defaultLocaleCode ?? 'not chosen'}
          </p>
        ) : undefined
      }
    >
      {card ? (
        <>
          <section className="mb-4" data-id="country-names">
            <HilosI18nNamesTable
              controller={names.controller}
              nameActions={(row) => (
                <>
                  <button
                    type="button"
                    className={`btn btn-sm ${row.name === null ? 'btn-primary' : 'btn-outline-primary'}`}
                    aria-label={nameCopy.open(
                      row.name === null,
                      card.summary.name ?? card.code.toUpperCase(),
                      row.nativeName,
                    )}
                    data-id={`i18n-country-name-${row.name === null ? 'add' : 'edit'}-${row.code}`}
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
                        card.summary.name ?? card.code.toUpperCase(),
                        row.nativeName,
                        correction.localeCode,
                      )}
                      data-id={`i18n-country-name-locale-${correction.name === null ? 'add' : 'edit'}-${correction.localeCode}`}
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
          </section>
        </>
      ) : loading ? (
        <div
          className="placeholder-glow"
          role="status"
          aria-label="Loading country"
        >
          <span className="placeholder col-6 d-block mb-2 rounded" />
          <span className="placeholder col-4 d-block rounded" />
        </div>
      ) : (
        <p
          className="alert alert-secondary"
          role="status"
          data-id="country-names-unavailable"
        >
          Country details are no longer available.
        </p>
      )}
      <HilosI18nCountryNameDelete remove={remove} context={context} />
    </HilosAdminPage>
  )
}
