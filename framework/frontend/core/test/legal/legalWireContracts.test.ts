import { describe, expect, it, vi } from 'vitest'
import { createAuthActions } from '../../src/auth/authActions.js'
import { ActionError } from '../../src/connection/actionLifecycle.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import {
  createHilosLegalAgreementsStore,
  PROFILE_LEGAL_AGREEMENT_TEXTS_SECTION,
  PROFILE_LEGAL_AGREEMENTS_SECTION,
  SIGNAL_LEGAL_AGREEMENTS_STATE,
  type HilosLegalDocumentKey,
} from '../../src/legal/legalAgreements.js'
import {
  createHilosLegalHistory,
  LEGAL_PRIVACY_HISTORY_TABLE,
  LEGAL_TERMS_HISTORY_TABLE,
} from '../../src/legal/legalHistory.js'
import {
  createHilosLegalPrivacyStore,
  LEGAL_PRIVACY_SECTION,
  PRIVACY_REVISION_TEXT_ACTION,
} from '../../src/legal/legalPrivacy.js'
import {
  createHilosLegalReconsentPreview,
  createHilosLegalReconsentStore,
  LEGAL_RECONSENT_ACTION,
} from '../../src/legal/legalReconsent.js'
import {
  createHilosLegalRevisionReader,
  hilosLegalRevisionHistory,
  PROFILE_LEGAL_REVISIONS_SECTION,
} from '../../src/legal/legalRevisions.js'
import {
  createHilosLegalTermsStore,
  LEGAL_TERMS_SECTION,
  TERMS_REVISION_TEXT_ACTION,
} from '../../src/legal/legalTerms.js'
import { pageIdentity } from '../../src/routing/hilosPageIdentity.js'
import { HilosPages } from '../../src/routing/hilosPages.js'
import { pageCopyright } from '../../src/routing/pageCopyright.js'
import { ScopeManager } from '../../src/state/ScopeManager.js'
import { bindPageScope } from '../../src/subscription/bindPageScope.js'
import { Socket } from '../status/fixtures.js'
import {
  readWireContract,
  type WireContract,
  type WireContractCase,
  type WireJsonObject,
} from '../wireContract/wireContract.js'

function openLegalWireSocket() {
  const socket = new Socket()
  const { connection, actions } = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: () => socket,
  })
  connection.connect()
  socket.emit('open')

  return { socket, connection, actions, scopes: new ScopeManager() }
}

type LegalWireSocket = ReturnType<typeof openLegalWireSocket>
type LegalActionAnswer = 'success' | 'refused'
type PendingLegalAction = {
  finished: Promise<unknown>
  expectResult: (kind: LegalActionAnswer, data: WireJsonObject) => Promise<void>
}

function proveLegalAction(
  contract: WireContract,
  start: (
    world: LegalWireSocket,
  ) => PendingLegalAction | Promise<PendingLegalAction>,
  afterSuccess?: (contractCase: WireContractCase) => Promise<void>,
) {
  async function run(
    kind: 'request' | LegalActionAnswer,
    contractCase: WireContractCase,
  ) {
    const world = openLegalWireSocket()
    const dispatch = vi.spyOn(world.actions, 'dispatch')
    let pending: PendingLegalAction | undefined
    try {
      pending = await start(world)
      // Some callers surface ActionError directly. Always observe their completion.
      void pending.finished.catch(() => undefined)
      if (kind === 'request') {
        contractCase.expectSent(String(world.socket.send.mock.lastCall?.[0]))
        return
      }

      const handle = dispatch.mock.results.at(-1)?.value
      expect(handle).toBeDefined()
      world.socket.emit('message', { data: contractCase.text })
      const settled = Promise.race([handle.done, 'the action remained pending'])
      const data = contractCase.frame.data as WireJsonObject
      if (kind === 'success') {
        await expect(settled).resolves.toStrictEqual({
          message: data.message,
          reply: data.reply,
        })
      } else {
        await expect(settled).rejects.toBeInstanceOf(ActionError)
        await expect(settled).rejects.toMatchObject({
          action: data.action,
          outcome: contractCase.frame.outcome,
          message: data.reason,
          errorType: data.errorType,
          errorDetail: data.errorDetail,
          errorCode: data.errorCode,
        })
      }
      await pending.expectResult(kind, data)
    } finally {
      world.connection.close()
      await pending?.finished.catch(() => undefined)
    }
  }

  return contract.prove({
    request: (contractCase) => run('request', contractCase),
    success: async (contractCase) => {
      await run('success', contractCase)
      await afterSuccess?.(contractCase)
    },
    refused: (contractCase) => run('refused', contractCase),
  })
}

async function startLegalAcceptance(
  world: LegalWireSocket,
  waitingRevisions: WireContractCase,
): Promise<PendingLegalAction> {
  const onAccepted = vi.fn()
  const store = createHilosLegalReconsentStore(world, { onAccepted })
  const loaded = store.load()
  world.socket.emit('message', { data: waitingRevisions.text })
  await loaded
  const shown = store.content.get()
  if (shown === null) throw new Error('No revisions to accept')
  store.show({ kind: 'refuse' })
  const finished = store.accept()

  return {
    finished,
    async expectResult(kind, data) {
      if (kind === 'success') {
        await expect(finished).resolves.toBe(true)
        expect(onAccepted).toHaveBeenCalledOnce()
        expect(store.error.get()).toBeNull()
      } else {
        expect(world.socket.send).toHaveBeenCalledTimes(3)
        expect(
          JSON.parse(String(world.socket.send.mock.lastCall?.[0])),
        ).toStrictEqual({
          type: 'action',
          action: LEGAL_RECONSENT_ACTION,
          requestId: '3',
          data: {},
        })
        expect(store.loading.get()).toBe(true)
        expect(store.content.get()).toBeNull()
        expect(store.error.get()).toBe(data.reason)

        const refreshed = {
          ...shown,
          documents: shown.documents.map((document) =>
            document.document === 'terms'
              ? {
                  ...document,
                  current: { ...document.current, revisionId: 'terms-3' },
                }
              : document,
          ),
        }
        world.socket.emit('message', {
          data: JSON.stringify({
            type: 'action_success',
            outcome: 'success',
            requestId: '3',
            data: {
              action: LEGAL_RECONSENT_ACTION,
              requestId: '3',
              reply: refreshed,
            },
          }),
        })

        await expect(finished).resolves.toBe(false)
        expect(onAccepted).not.toHaveBeenCalled()
        expect(store.content.get()).toStrictEqual(refreshed)
        expect(store.error.get()).toBe(data.reason)
        expect(store.view.get()).toEqual({ kind: 'changes' })
      }
      expect(store.loading.get()).toBe(false)
      expect(store.busy.get()).toBe(false)
    },
  }
}

function proveRevisionRead(
  contract: WireContract,
  document: HilosLegalDocumentKey,
  kind: 'text' | 'changes',
  refusedRevision: string,
  textAction?: string,
) {
  const publishedRevision = '2020-02-01'

  async function run(
    contractCase: WireContractCase,
    revisionId: string,
    answer?: 'success' | 'refused',
  ) {
    const world = openLegalWireSocket()
    const dispatch = vi.spyOn(world.actions, 'dispatch')
    const reader = createHilosLegalRevisionReader(world, { textAction })
    const finished =
      kind === 'text'
        ? reader.open(document, revisionId)
        : reader.compare(document, revisionId)
    try {
      if (answer === undefined) {
        contractCase.expectSent(String(world.socket.send.mock.lastCall?.[0]))
        return
      }

      expect(reader.dialog.get()).toMatchObject({ busy: true, revisionId })
      const handle = dispatch.mock.results[0]?.value
      expect(handle).toBeDefined()
      world.socket.emit('message', { data: contractCase.text })
      const settled = Promise.race([handle.done, 'the read remained pending'])
      const data = contractCase.frame.data as WireJsonObject
      if (answer === 'success') {
        await expect(settled).resolves.toStrictEqual({
          message: data.message,
          reply: data.reply,
        })
      } else {
        await expect(settled).rejects.toBeInstanceOf(ActionError)
        await expect(settled).rejects.toMatchObject({
          action: data.action,
          outcome: contractCase.frame.outcome,
          message: data.reason,
          errorType: data.errorType,
          errorDetail: data.errorDetail,
          errorCode: data.errorCode,
        })
      }
      await finished
      expect(reader.dialog.get()).toStrictEqual({
        kind,
        document,
        revisionId,
        busy: false,
        ...(answer === 'success'
          ? { refusal: null, [kind]: data.reply }
          : { refusal: data.reason }),
      })
    } finally {
      world.connection.close()
      await finished
    }
  }

  return contract.prove({
    request: (contractCase) => run(contractCase, publishedRevision),
    success: (contractCase) => run(contractCase, publishedRevision, 'success'),
    'refused-request': (contractCase) => run(contractCase, refusedRevision),
    refused: (contractCase) => run(contractCase, refusedRevision, 'refused'),
  })
}

function provePublicLegalSubscription(
  contractCase: WireContractCase,
  document: HilosLegalDocumentKey,
  page: string,
) {
  const world = openLegalWireSocket()
  const pages = bindPageScope(world.connection, world.scopes)
  const terms = document === 'terms'
  const history =
    page === HilosPages.PRIVACY_HISTORY || page === HilosPages.TERMS_HISTORY
  const view = history
    ? createHilosLegalHistory(world, document)
    : terms
      ? createHilosLegalTermsStore(world)
      : createHilosLegalPrivacyStore(world)
  const text =
    'document' in view
      ? view.document
      : 'terms' in view
        ? view.terms
        : view.privacy
  const reply = contractCase.frame.data as WireJsonObject
  const payload = reply.payload as WireJsonObject
  const data = payload.data as WireJsonObject
  pages.releaseOnSession()
  pages.subscribe(page)
  const stop = view.start()
  try {
    expect(text.get()).toBeUndefined()
    world.socket.emit('message', { data: contractCase.text })

    expect(world.scopes.page()?.key).toBe(page)
    expect(text.get()).toStrictEqual(
      data[terms ? LEGAL_TERMS_SECTION : LEGAL_PRIVACY_SECTION],
    )
    expect(view.agreement.get()).toBeNull()
    expect(pageIdentity(world.scopes).get()).toBeUndefined()
    expect(pageCopyright(world.scopes).get()).toStrictEqual(data.pageCopyright)
    if ('controller' in view) {
      const tableKey = terms
        ? LEGAL_TERMS_HISTORY_TABLE
        : LEGAL_PRIVACY_HISTORY_TABLE
      const window = (payload.windows as WireJsonObject)[
        tableKey
      ] as WireJsonObject
      const rows = window.rows as WireJsonObject[]
      expect(view.controller.frame.body.get()).toBe('rows')
      expect(
        view.controller.rows.get().map((entry) => entry.row?.revisionId),
      ).toStrictEqual(rows.map((row) => row.rowKey))
    }
  } finally {
    stop()
    pages.unsubscribe()
    world.connection.close()
  }
}

function proveAgreementSubscription(
  contractCase: WireContractCase,
  page:
    | typeof HilosPages.PROFILE_AGREEMENTS
    | typeof HilosPages.PROFILE_AGREEMENTS_HISTORY,
) {
  const world = openLegalWireSocket()
  const pages = bindPageScope(world.connection, world.scopes)
  const agreements = createHilosLegalAgreementsStore(world)
  const history = hilosLegalRevisionHistory(world)
  const stop = agreements.start()
  const reply = contractCase.frame.data as WireJsonObject
  const data = (reply.payload as WireJsonObject).data as WireJsonObject
  try {
    pages.releaseOnSession()
    pages.subscribe(page)
    world.socket.emit('message', { data: contractCase.text })

    expect(world.scopes.page()?.key).toBe(page)
    expect(agreements.state.get()).toStrictEqual(
      data[PROFILE_LEGAL_AGREEMENTS_SECTION],
    )
    if (page === HilosPages.PROFILE_AGREEMENTS) {
      expect(agreements.texts.get()).toStrictEqual(
        data[PROFILE_LEGAL_AGREEMENT_TEXTS_SECTION],
      )
    } else {
      const revisions = data[PROFILE_LEGAL_REVISIONS_SECTION] as WireJsonObject
      expect(history.get()).toStrictEqual(revisions.documents)
    }
    expect(pageIdentity(world.scopes).get()).toStrictEqual({
      label: data.pageLabel,
      lead: data.pageLead,
      breadcrumb: data.pageBreadcrumb,
      children: data.pageChildren,
      pageHeadOwner: {
        ...(data.pageHeadOwner as WireJsonObject),
        icon: null,
      },
      pageTabs: data.pageTabs,
    })
  } finally {
    stop()
    pages.unsubscribe()
    world.connection.close()
  }
}

describe('legal action wire contracts', () => {
  it('reads the registration consent as a guest and receives a refusal', async () => {
    await proveLegalAction(
      readWireContract('action/hilos_legal_consent.json'),
      (world) => {
        const finished = createAuthActions({
          ...world,
          channels: [],
        }).onConsentTerms()
        return {
          finished,
          async expectResult(kind, data) {
            if (kind === 'success') {
              await expect(finished).resolves.toStrictEqual(data.reply)
            } else {
              await expect(finished).rejects.toMatchObject({
                message: data.reason,
              })
            }
          },
        }
      },
    )
  })

  it('loads the waiting revisions and confirms exactly the set that was shown', async () => {
    await proveLegalAction(
      readWireContract('action/hilos_legal_reconsent.json'),
      (world) => {
        const store = createHilosLegalReconsentStore(world)
        const finished = store.load()
        return {
          finished,
          async expectResult(kind, data) {
            await finished
            expect(store.loading.get()).toBe(false)
            expect(store.content.get()).toStrictEqual(
              kind === 'success' ? data.reply : null,
            )
            expect(store.error.get()).toBe(
              kind === 'refused' ? data.reason : null,
            )
          },
        }
      },
      async (waitingRevisions) => {
        await proveLegalAction(
          readWireContract('action/hilos_legal_accept.json'),
          (world) => startLegalAcceptance(world, waitingRevisions),
        )
      },
    )
  })

  it('requests a preview and consumes its reply or refusal', async () => {
    await proveLegalAction(
      readWireContract('action/hilos_legal_reconsent_preview.json'),
      (world) => {
        const preview = createHilosLegalReconsentPreview(world)
        const finished = preview.open('terms')
        return {
          finished,
          async expectResult(kind, data) {
            await finished
            expect(preview.opened.get()).toBe(true)
            expect(preview.loading.get()).toBe(false)
            expect(preview.preview.get()).toStrictEqual(
              kind === 'success' ? data.reply : null,
            )
            expect(preview.error.get()).toBe(
              kind === 'refused' ? data.reason : null,
            )
          },
        }
      },
    )
  })
})

describe('legal revision read wire contracts', () => {
  it('compares a profile revision and reports when it has no predecessor', async () => {
    await proveRevisionRead(
      readWireContract('action/hilos_legal_revision_changes.json'),
      'terms',
      'changes',
      '2020-01-01',
    )
  })

  it('reads profile revision text and reports an unknown revision', async () => {
    await proveRevisionRead(
      readWireContract('action/hilos_legal_revision_text.json'),
      'terms',
      'text',
      '2019-12-01',
    )
  })

  it('reads Privacy text as a guest and reports an unknown revision', async () => {
    await proveRevisionRead(
      readWireContract('action/hilos_privacy_revision_text.json'),
      'privacy',
      'text',
      '2019-12-01',
      PRIVACY_REVISION_TEXT_ACTION,
    )
  })

  it('reads Terms text as a guest and reports an unknown revision', async () => {
    await proveRevisionRead(
      readWireContract('action/hilos_terms_revision_text.json'),
      'terms',
      'text',
      '2019-12-01',
      TERMS_REVISION_TEXT_ACTION,
    )
  })
})

describe('public legal subscription wire contracts', () => {
  it('applies the guest Privacy document and copyright', async () => {
    await readWireContract('page/hilos_privacy.json').prove({
      published: (contractCase) =>
        provePublicLegalSubscription(
          contractCase,
          'privacy',
          HilosPages.PRIVACY,
        ),
    })
  })

  it('applies the guest Privacy history and copyright', async () => {
    await readWireContract('page/hilos_privacy_history.json').prove({
      published: (contractCase) =>
        provePublicLegalSubscription(
          contractCase,
          'privacy',
          HilosPages.PRIVACY_HISTORY,
        ),
    })
  })

  it('applies the guest Terms document and copyright', async () => {
    await readWireContract('page/hilos_terms.json').prove({
      published: (contractCase) =>
        provePublicLegalSubscription(contractCase, 'terms', HilosPages.TERMS),
    })
  })

  it('applies the guest Terms history and copyright', async () => {
    await readWireContract('page/hilos_terms_history.json').prove({
      published: (contractCase) =>
        provePublicLegalSubscription(
          contractCase,
          'terms',
          HilosPages.TERMS_HISTORY,
        ),
    })
  })
})

describe('legal subscription wire contracts', () => {
  it('applies Profile Agreements state, texts and page head', async () => {
    await readWireContract('page/hilos_profile_agreements.json').prove({
      held: (contractCase) =>
        proveAgreementSubscription(contractCase, HilosPages.PROFILE_AGREEMENTS),
    })
  })

  it('applies Profile Agreements History state, revisions and page head', async () => {
    await readWireContract('page/hilos_profile_agreements_history.json').prove({
      held: (contractCase) =>
        proveAgreementSubscription(
          contractCase,
          HilosPages.PROFILE_AGREEMENTS_HISTORY,
        ),
    })
  })

  it('consumes the state sent after acceptance through the registered schema', async () => {
    await readWireContract('frame/hilos_legal_agreements_state.json').prove({
      accepted: (contractCase) => {
        const world = openLegalWireSocket()
        const store = createHilosLegalAgreementsStore(world)
        const stop = store.start()
        const projectSignal = vi.fn()
        const off = world.connection.on('projectSignal', projectSignal)
        try {
          expect(store.state.get()).toBeNull()
          world.socket.emit('message', { data: contractCase.text })
          expect(projectSignal).toHaveBeenCalledExactlyOnceWith(
            expect.objectContaining({ type: SIGNAL_LEGAL_AGREEMENTS_STATE }),
          )
          expect(store.state.get()).toStrictEqual(contractCase.frame.data)
        } finally {
          off()
          stop()
          world.connection.close()
        }
      },
    })
  })
})
