import { describe, expect, it, vi } from 'vitest'
import { ActionErrorStore } from '../../src/connection/ActionErrorStore.js'
import { createHilosConnection } from '../../src/connection/createHilosConnection.js'
import {
  HilosConnection,
  type WebSocketLike,
} from '../../src/connection/HilosConnection.js'
import {
  OAUTH_AUTHORIZE_SIGNAL,
  OAUTH_RESULT_SIGNAL,
  type OAuthAuthorizeSignalData,
  type OAuthResultSignalData,
} from '../../src/auth/oauthSignals.js'
import * as base from '../../src/base/index.js'
import { type ProjectSignalSchemas } from '../../src/protocol/parseSignal.js'
import {
  readWireContract,
  type WireContractProof,
} from '../wireContract/wireContract.js'

/** Scripted WebSocket stand-in; the test drives open/message explicitly. */
class MockWebSocket implements WebSocketLike {
  static instances: MockWebSocket[] = []

  static get last(): MockWebSocket {
    const instance = MockWebSocket.instances.at(-1)
    if (instance === undefined) {
      throw new Error('No MockWebSocket has been constructed')
    }

    return instance
  }

  private readonly listeners = new Map<
    string,
    ((event: { data?: unknown }) => void)[]
  >()

  constructor(readonly url: string) {
    MockWebSocket.instances.push(this)
  }

  send(): void {}

  close(): void {}

  addEventListener(
    type: string,
    listener: (event: { data?: unknown }) => void,
  ): void {
    const list = this.listeners.get(type) ?? []
    list.push(listener)
    this.listeners.set(type, list)
  }

  emit(type: string, event: { data?: unknown } = {}): void {
    for (const listener of this.listeners.get(type) ?? []) {
      listener(event)
    }
  }
}

function openConnection(onBuildMismatch?: () => void) {
  MockWebSocket.instances.length = 0
  const bundle = createHilosConnection({
    url: 'ws://test/ws',
    webSocketFactory: (url) => new MockWebSocket(url),
    onBuildMismatch,
  })
  bundle.connection.connect()
  const socket = MockWebSocket.last
  socket.emit('open')

  return { ...bundle, socket }
}

/**
 * @param type OAuth signal supplied by the framework registry.
 * @param data Independent payload the browser must read from the sample.
 */
function oauthSignalProof(
  type: typeof OAUTH_AUTHORIZE_SIGNAL | typeof OAUTH_RESULT_SIGNAL,
  data: OAuthAuthorizeSignalData | OAuthResultSignalData,
): WireContractProof {
  return (sample) => {
    const { connection, socket } = openConnection()
    const received = vi.fn()
    const unknown = vi.fn()
    connection.on('projectSignal', received)
    connection.on('unknownSignal', unknown)
    try {
      socket.emit('message', { data: sample.text })
      expect(received).toHaveBeenCalledExactlyOnceWith(
        expect.objectContaining({ kind: 'project', type, data }),
      )
      expect(unknown).not.toHaveBeenCalled()
    } finally {
      connection.close()
    }
  }
}

it('parses the OAuth authorize signal through the framework registry', async () => {
  await readWireContract('frame/hilos_oauth_authorize.json').prove({
    'authorize-provider': oauthSignalProof(OAUTH_AUTHORIZE_SIGNAL, {
      acceptKey: 'auth-tab',
      authorizeUrl:
        'https://provider.test/authorize?client_id=fixture-client&response_type=code&state=state-1&redirect_uri=https%3A%2F%2Fonline-testing.example.test%2Fauth%2Fcallback',
      tripId: '1',
      provider: 'oauth:github',
    }),
  })
})

it('parses the OAuth result variants with their reason and nullable fields', async () => {
  const failureMessage = 'OAuth login failed. Please try again.'
  function result(
    reason: string,
    patch: Partial<OAuthResultSignalData> = {},
  ): WireContractProof {
    return oauthSignalProof(OAUTH_RESULT_SIGNAL, {
      acceptKey: 'accept-live',
      provider: 'oauth:github',
      reason,
      email: null,
      linkToken: null,
      accountToken: null,
      message: null,
      ...patch,
    })
  }

  await readWireContract('frame/hilos_oauth_result.json').prove({
    'login-failed': result('oauth_login_failed', { message: failureMessage }),
    'reauth-required': result('reauth_required', {
      email: 'ada@example.test',
      linkToken: 'fixture-link-token',
    }),
    'consent-with-email': result('consent_required', {
      email: 'ada@example.test',
      accountToken: 'fixture-account-token',
    }),
    'consent-without-email': result('consent_required', {
      accountToken: 'fixture-account-token',
    }),
    linked: result('oauth_link_ok'),
    'link-duplicate': result('oauth_link_duplicate', {
      message: 'That account is already linked to another user.',
    }),
    'link-failed': result('oauth_link_failed', {
      message: 'Could not link the account. Please try again.',
    }),
    'second-factor': result('second_factor'),
    'account-blocked': result('account_blocked'),
    'account-erasing': result('account_erasing', {
      message: 'This account is being deleted.',
    }),
    'account-merging': result('account_merging', {
      message: 'This account is being merged. Please try again later.',
    }),
    'missing-trip': result('oauth_login_failed', { message: failureMessage }),
    'unavailable-sign-in-on-resume': result('oauth_login_failed', {
      acceptKey: 'accept-returning',
      message: failureMessage,
    }),
  })
})

describe('createHilosConnection', () => {
  it('accepts the empty Status hint on a guest connection without project schemas', () => {
    const { connection, socket } = openConnection()
    const received: string[] = []
    connection.on('projectSignal', (signal) => received.push(signal.type))
    socket.emit('message', {
      data: JSON.stringify({ type: 'status_files_changed', data: {} }),
    })
    expect(received).toEqual(['status_files_changed'])
  })

  it('returns the connection and an action-error store', () => {
    const { connection, actionErrors } = openConnection()

    expect(connection).toBeInstanceOf(HilosConnection)
    expect(actionErrors).toBeInstanceOf(ActionErrorStore)
  })

  it('merges the framework session, page, and upload schemas', () => {
    const { connection, socket } = openConnection()
    const projectTypes: string[] = []
    let unknownCount = 0
    connection.on('projectSignal', (signal) => projectTypes.push(signal.type))
    connection.on('unknownSignal', () => {
      unknownCount += 1
    })

    socket.emit('message', {
      data: JSON.stringify({
        type: 'handshake_response',
        data: { entities: {}, data: { accessLossReason: null } },
      }),
    })
    socket.emit('message', {
      data: JSON.stringify({
        type: 'page_response',
        data: { page: 'main', payload: { data: {} } },
      }),
    })
    socket.emit('message', {
      data: JSON.stringify({
        type: 'hilos_upload_state',
        data: { clientUploadId: 'upload-1' },
      }),
    })

    expect(projectTypes).toEqual([
      'handshake_response',
      'page_response',
      'hilos_upload_state',
    ])
    expect(unknownCount).toBe(0)
  })

  it('merges the auth signals the framework sign-in surface waits on', () => {
    // A project that forgot one of these got a sign-in button that waits
    // forever: the frame arrived as an unknown signal and nobody listened
    // (HIL-1150, tasks — passkey, OAuth, and converge alike).
    const { connection, socket } = openConnection()
    const projectTypes: string[] = []
    let unknownCount = 0
    connection.on('projectSignal', (signal) => projectTypes.push(signal.type))
    connection.on('unknownSignal', () => {
      unknownCount += 1
    })

    const frames = [
      {
        type: 'hilos_passkey_options',
        data: {
          acceptKey: 'key-1',
          ceremony: 'login',
          publicKeyOptions: { challenge: 'abc' },
          signedChallenge: 'signed',
        },
      },
      {
        type: 'hilos_oauth_authorize',
        data: {
          acceptKey: 'key-1',
          authorizeUrl: 'https://provider.test/authorize',
          tripId: 'trip-1',
          provider: 'github',
        },
      },
      {
        type: 'hilos_oauth_result',
        data: {
          acceptKey: 'key-1',
          provider: 'github',
          reason: 'provider_error',
          message: 'OAuth login failed. Please try again.',
          email: null,
          linkToken: null,
        },
      },
      {
        type: 'hilos_auth_converge',
        data: {
          acceptKey: 'key-1',
          identifier: 'guest@example.test',
          step: 'identifier',
          intent: 'sign_in',
          code: 'reservation_expired',
          message: 'That registration expired. Ask for a new code.',
        },
      },
    ]
    for (const frame of frames) {
      socket.emit('message', { data: JSON.stringify(frame) })
    }

    expect(projectTypes).toEqual([
      'hilos_passkey_options',
      'hilos_oauth_authorize',
      'hilos_oauth_result',
      'hilos_auth_converge',
    ])
    expect(unknownCount).toBe(0)
  })

  it('registers all base schemas before a socket or an admin entry is opened', async () => {
    const factory = vi.fn((url: string) => new MockWebSocket(url))
    const { connection } = base.createHilosConnection({
      url: 'ws://test/ws',
      webSocketFactory: factory,
    })
    expect(factory).not.toHaveBeenCalled()
    connection.connect()
    const socket = MockWebSocket.last
    socket.emit('open')
    const unknown = vi.fn()
    connection.on('unknownSignal', unknown)

    const baseGroups = Object.entries(base).filter(([name]) =>
      name.endsWith('_SIGNAL_SCHEMAS'),
    ) as [string, ProjectSignalSchemas][]
    for (const [, schemas] of baseGroups) {
      for (const type of Object.keys(schemas)) {
        socket.emit('message', { data: JSON.stringify({ type, data: {} }) })
      }
    }
    expect(unknown).not.toHaveBeenCalled()
  })

  it('merges every signal schema group @hilos/core exports', async () => {
    // The guard of the class: a group the framework declares and the factory
    // does not merge is a silent hang in whichever project forgets it. A merged
    // schema answers an empty payload with projectSignal or parseFailure; only a
    // schema nobody merged answers unknownSignal.
    const { connection, socket } = openConnection()
    const core = await import('../../src/base/index.js')
    const groups = Object.entries(core).filter(([name]) =>
      name.endsWith('_SIGNAL_SCHEMAS'),
    ) as [string, ProjectSignalSchemas][]
    let current = ''
    const missing: string[] = []
    connection.on('unknownSignal', () => {
      missing.push(current)
    })

    for (const [groupName, schemas] of groups) {
      for (const type of Object.keys(schemas)) {
        current = `${groupName}:${type}`
        socket.emit('message', { data: JSON.stringify({ type, data: {} }) })
      }
    }

    expect(groups.length).toBeGreaterThan(0)
    expect(missing).toEqual([])
  })

  it('invokes the build-mismatch handler on a stale welcome', () => {
    const onBuildMismatch = vi.fn()
    const { socket } = openConnection(onBuildMismatch)

    socket.emit('message', {
      data: JSON.stringify({ type: 'handshake', data: { build: 'a' } }),
    })
    socket.emit('message', {
      data: JSON.stringify({ type: 'handshake', data: { build: 'b' } }),
    })

    expect(onBuildMismatch).toHaveBeenCalledTimes(1)
  })
})

describe('createHilosConnection with no document', () => {
  it('builds, the way the prerender build imports it', () => {
    // This very test file runs with no browser at all, which is the environment
    // the check is about: a project's connection singleton is created at module
    // scope, and the server renderer that prerenders the public pages imports
    // that module through them. A bare read of `location` there took the whole
    // build down (HIL-839).
    expect(typeof location).toBe('undefined')

    const { connection } = createHilosConnection()

    expect(connection).toBeInstanceOf(HilosConnection)
  })
})
