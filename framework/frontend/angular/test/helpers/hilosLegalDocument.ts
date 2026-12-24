import { TestBed } from '@angular/core/testing'
import type { Type } from '@angular/core'
import {
  computedSignal,
  createSignal,
  HilosPages,
  pageIdentity,
  resolveHilosPath,
  ScopeManager,
  type HilosLegalContext,
  type HilosPageKey,
  type HilosRouter,
  type TableRow,
  type TableViewportController,
} from '@hilos/core/base'
import type { HilosLegalAdminDocument } from '@hilos/core/admin/legal'
import {
  createTableWindowServer,
  type TableWindowState,
} from '@hilos/core/testing'
import { vi } from 'vitest'
import { HILOS_ROUTER } from '../../src/hilosRouterToken.js'

export const DOCUMENT: HilosLegalAdminDocument = {
  document: 'terms',
  declared: true,
  standardSetCatalogClass: 'Hilos\\Legal\\StandardSetCatalog',
  projectCatalogClass: 'Project\\Legal\\LegalCatalog',
  covered: 8,
  window: 3,
  lapsed: 2,
  revision: {
    revisionId: 'current',
    publishedOn: '2026-09-27',
    effectiveOn: '2026-10-01',
    significance: 'substantial',
    setVersion: 1,
    deviationCount: 0,
  },
  set: {
    version: 1,
    publishedOn: '2026-09-01',
    significance: 'substantial',
    clauses: [],
  },
  newerSet: null,
  deviations: [],
}
export const DOCUMENT_TABS = [
  { page: HilosPages.LEGAL_DOCUMENT, label: 'Overview' },
  { page: HilosPages.LEGAL_DOCUMENT_SET, label: 'Standard set' },
  { page: HilosPages.LEGAL_DOCUMENT_DEVIATIONS, label: 'Deviations' },
  { page: HilosPages.LEGAL_DOCUMENT_REVISIONS, label: 'Revisions' },
]
export const CLAUSE_ROWS: TableRow[] = [
  {
    rowKey: 'retention',
    slots: {
      clause: {
        clauseKey: 'retention',
        statement: 'Retention is limited',
        position: 0,
      },
    },
  },
]
export const DEVIATION_ROWS: TableRow[] = [
  {
    rowKey: 'retention',
    slots: {
      deviation: {
        clauseKey: 'retention',
        statement: 'Messages stay',
        standardStatement: 'Retention is limited',
        text: 'The project retains its messages.\n\nDeletion follows the schedule.',
        direction: 'stricter',
        position: 0,
      },
    },
  },
]
export const REVISION_ROWS: TableRow[] = [
  {
    rowKey: 'current',
    slots: {
      revision: {
        declared: true,
        revision: DOCUMENT.revision,
        publishedOn: DOCUMENT.revision?.publishedOn ?? null,
        effectiveOn: DOCUMENT.revision?.effectiveOn ?? null,
        current: true,
        origin: null,
        heldCount: 5,
        acceptedCount: 8,
      },
    },
  },
  {
    rowKey: 'removed/revision',
    slots: {
      revision: {
        declared: false,
        revision: null,
        publishedOn: null,
        effectiveOn: null,
        current: false,
        origin: null,
        heldCount: 14,
        acceptedCount: 16,
      },
    },
  },
]
type Listener = (frame: { type?: string; data: unknown }) => void

export interface LegalDocumentBenchOptions {
  readonly initialAnswer?: boolean
  readonly tableKey?: string
  readonly rows?: TableRow[]
  readonly refused?: boolean
  readonly document?: unknown
  readonly routeDocument?: string
}

/** A real page scope and settings carrier, with only the transport replaced. */
export function legalDocumentBench(
  page: HilosPageKey = HilosPages.LEGAL_DOCUMENT,
  options: LegalDocumentBenchOptions = {},
) {
  const scopes = new ScopeManager()
  const scope = scopes.openPage(page)
  const listeners = new Map<string, Set<Listener>>()
  const registered = new Map<string, TableViewportController<unknown>>()
  const controllers: TableViewportController<unknown>[] = []
  const sendTableRendered = vi.fn(() => true)
  const dispatch = vi.fn()
  const pageData = (document: unknown) => ({
    pageLabel:
      DOCUMENT_TABS.find((tab) => tab.page === page)?.label ?? 'Overview',
    pageLead: '',
    pageHeadOwner: {
      page: HilosPages.LEGAL_DOCUMENT,
      label: 'Document',
      lead: '',
      icon: 'bi-file-earmark-text',
    },
    pageBreadcrumb: [
      { page: HilosPages.DASHBOARD, label: 'Hilos' },
      { page: HilosPages.LEGAL, label: 'Legal' },
      { page: HilosPages.LEGAL_DOCUMENTS, label: 'Documents' },
      { page: HilosPages.LEGAL_DOCUMENT, label: 'Document' },
    ],
    pageTabs: DOCUMENT_TABS,
    pageChildren: [],
    legalDocument: document,
    legalCatalogRefusal: null,
  })
  const writePageData = (document: unknown) => {
    for (const [key, value] of Object.entries(pageData(document)))
      scope.data.set(key, value)
  }
  const settingsWindow = (value: unknown): TableWindowState => ({
    filter: {},
    rows: [
      {
        rowKey: 'legal.refusal_after_deadline',
        slots: { setting: { value, defaultValue: value } },
      },
    ],
    limit: 25,
  })
  const windowOf = (rows: TableRow[], tableKey: string): TableWindowState => ({
    filter: tableKey === 'hilosLegalSettings' ? {} : { document: documentKey },
    rows,
    limit: 25,
    ...(tableKey === 'hilosLegalRevisions'
      ? { sort: [{ field: 'publishedOn', direction: 'desc' }] }
      : {}),
  })
  const configuredDocument = Object.hasOwn(options, 'document')
    ? options.document
    : DOCUMENT
  const documentKey =
    typeof configuredDocument === 'object' &&
    configuredDocument !== null &&
    'document' in configuredDocument
      ? configuredDocument.document
      : 'terms'
  const emit = (event: string, frame: { type?: string; data: unknown }) => {
    for (const listener of listeners.get(event) ?? []) listener(frame)
  }
  // The window server answers every window request with the rows standing then;
  // the page answer takes the table's first window from there too.
  const windows = createTableWindowServer({
    page,
    tables: options.tableKey
      ? { [options.tableKey]: windowOf(options.rows ?? [], options.tableKey) }
      : { hilosLegalSettings: settingsWindow('freeze') },
    deliver: (frame) =>
      emit(
        frame.type === 'table_window' ? 'tableWindow' : 'tableWindowRefused',
        frame,
      ),
  })
  const sendTableViewport = vi.fn(windows.connection.sendTableViewport)
  const firstTableKey = options.tableKey ?? 'hilosLegalSettings'
  const responseWindows = options.refused
    ? {}
    : { [firstTableKey]: windows.subscriptionWindow(firstTableKey) }
  const refusedWindows =
    options.tableKey && options.refused
      ? { [options.tableKey]: { errorCode: 'internal_error' } }
      : {}
  if (options.initialAnswer) writePageData(configuredDocument)
  const context = {
    scopes,
    connection: {
      on(event: string, listener: Listener) {
        const set = listeners.get(event) ?? new Set<Listener>()
        listeners.set(event, set)
        set.add(listener)
        if (event === 'projectSignal')
          listener({
            type: 'page_response',
            data: {
              page,
              payload: {
                ...(options.initialAnswer
                  ? { data: pageData(configuredDocument) }
                  : {}),
                windows: responseWindows,
                refusedWindows,
              },
            },
          })
        return () => set.delete(listener)
      },
      registerTableWindow(
        key: string,
        controller: TableViewportController<unknown>,
      ) {
        registered.set(key, controller)
        controllers.push(controller)
      },
      unregisterTableWindow(key: string) {
        registered.delete(key)
      },
      sendTableViewport,
      sendTableRendered,
    },
    actions: { dispatch },
  } as unknown as HilosLegalContext
  const route = createSignal({
    page,
    params: { documentKey: options.routeDocument ?? 'terms' },
    admin: true,
  })
  const currentPath = createSignal(
    resolveHilosPath(page, {
      documentKey: options.routeDocument ?? 'terms',
    })!,
  )
  const identity = pageIdentity(scopes)
  const router: HilosRouter = {
    currentRoute: route,
    currentPath,
    currentTitle: createSignal(''),
    pageError: createSignal(null),
    pageLoading: createSignal(false),
    pageIdentity: computedSignal(() => identity.get()),
    dashboardSections: createSignal(undefined),
    resolvePath: resolveHilosPath,
    navigate: vi.fn(),
    clearPageError() {},
    denyCurrentPage() {},
    awaitPageAnswer() {},
    onLeave: () => () => {},
    replacePath() {},
    start() {},
    stop() {},
  }
  return {
    context,
    scopes,
    scope,
    router,
    route,
    registered,
    controllers,
    sendTableViewport,
    sendTableRendered,
    dispatch,
    tableKey: options.tableKey,
    emit,
    window(tableKey: string, rows: TableRow[]) {
      windows.tables[tableKey] = windowOf(rows, tableKey)
      windows.snapshot(tableKey)
    },
    /** The table asks for its window anew, and that request is refused. */
    refuseWindow(tableKey: string) {
      const resumeAnswers = windows.hold()
      registered.get(tableKey)!.refresh()
      windows.refuse('internal_error')
      resumeAnswers()
    },
    /** The first answer carries the head and all four document links. */
    answer(document: unknown = DOCUMENT) {
      writePageData(document)
    },
    policy(value: unknown) {
      windows.tables.hilosLegalSettings = settingsWindow(value)
      windows.snapshot('hilosLegalSettings')
    },
    listenerCount: () =>
      [...listeners.values()].reduce((sum, set) => sum + set.size, 0),
  }
}

/** Mount a real document page or a caller of the internal shell. */
export function legalDocumentHarness<T>(
  component: Type<T>,
  page: HilosPageKey = HilosPages.LEGAL_DOCUMENT,
  inputs: Record<string, unknown> = {},
  options: LegalDocumentBenchOptions = {},
) {
  const bench = legalDocumentBench(page, options)
  TestBed.configureTestingModule({
    providers: [{ provide: HILOS_ROUTER, useValue: bench.router }],
  })
  const fixture = TestBed.createComponent(component)
  fixture.componentRef.setInput('context', bench.context)
  for (const [key, value] of Object.entries(inputs))
    fixture.componentRef.setInput(key, value)
  fixture.detectChanges()
  return {
    ...bench,
    fixture,
    root: fixture.nativeElement as HTMLElement,
    answer(document: unknown = DOCUMENT) {
      bench.answer(document)
      fixture.detectChanges()
    },
    data(key: string, value: unknown) {
      bench.scope.data.set(key, value)
      fixture.detectChanges()
    },
    policy(value: unknown) {
      bench.policy(value)
      fixture.detectChanges()
    },
    window(rows: TableRow[]) {
      if (options.tableKey === undefined)
        throw new Error('This harness has no document table key.')
      bench.window(options.tableKey, rows)
      fixture.detectChanges()
    },
    refuseWindow() {
      if (options.tableKey === undefined)
        throw new Error('This harness has no document table key.')
      bench.refuseWindow(options.tableKey)
      fixture.detectChanges()
    },
  }
}

/** The meaningful text of an element, with template whitespace normalized. */
export function text(root: ParentNode, selector: string): string | undefined {
  return root.querySelector(selector)?.textContent?.replace(/\s+/g, ' ').trim()
}
