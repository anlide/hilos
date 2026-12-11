import { afterEach, expect, it, vi } from 'vitest'

import { STAND_GATEWAY_URL } from './standGateway.mjs'
import {
  credentialId,
  dictateExternalModelAnswer,
  dictateExternalModelError,
  dictateExternalModerationVerdict,
  EXTERNAL_MODEL_PATHS,
  forgetExternalModelKey,
  readExternalModelRequests,
} from './standExternalModel.mjs'

afterEach(() => {
  vi.restoreAllMocks()
})

it('names the entrance of each destination', () => {
  expect(EXTERNAL_MODEL_PATHS).toEqual({
    openai: '/external-model/openai/v1/chat/completions',
    compatible: '/external-model/compatible/v1/chat/completions',
    claude: '/external-model/claude/v1/messages',
  })
})

it('dictates an answer without the fields the spec did not give', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValue(Response.json({ ok: true }))

  await dictateExternalModelAnswer('model-key', '')

  const [url, init] = fetch.mock.calls[0]
  expect(url).toBe(`${STAND_GATEWAY_URL}/external-model/test/answer`)
  expect(JSON.parse(String(init?.body))).toEqual({
    key: 'model-key',
    response: '',
  })
})

it('dictates the counts and the stop reason the answer reports', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValue(Response.json({ ok: true }))

  await dictateExternalModelAnswer('model-key', 'text', {
    inputTokens: 0,
    outputTokens: 7,
    stopReason: 'refusal',
  })
  await dictateExternalModelAnswer('model-key', 'text', { outputTokens: 7 })

  expect(
    fetch.mock.calls.map(([, init]) => JSON.parse(String(init?.body))),
  ).toEqual([
    {
      key: 'model-key',
      response: 'text',
      inputTokens: 0,
      outputTokens: 7,
      stopReason: 'refusal',
    },
    { key: 'model-key', response: 'text', outputTokens: 7 },
  ])
})

it('dictates a provider error by its status', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValue(Response.json({ ok: true }))

  await dictateExternalModelError('model-key', 429)

  const [url, init] = fetch.mock.calls[0]
  expect(url).toBe(`${STAND_GATEWAY_URL}/external-model/test/error`)
  expect(JSON.parse(String(init?.body))).toEqual({
    key: 'model-key',
    status: 429,
  })
})

it('dictates a moderation verdict as the raw {allow, reason} answer with its counts', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValue(Response.json({ ok: true }))

  await dictateExternalModerationVerdict('model-key', false, 'spam', {
    inputTokens: 12,
  })
  await dictateExternalModerationVerdict('model-key', true, 'ok')

  expect(
    fetch.mock.calls.map(([, init]) => JSON.parse(String(init?.body))),
  ).toEqual([
    {
      key: 'model-key',
      response: '{"allow":false,"reason":"spam"}',
      inputTokens: 12,
    },
    { key: 'model-key', response: '{"allow":true,"reason":"ok"}' },
  ])
  for (const [url] of fetch.mock.calls) {
    expect(url).toBe(`${STAND_GATEWAY_URL}/external-model/test/answer`)
  }
})

it('fails the dictation the gateway refuses', async () => {
  vi.spyOn(globalThis, 'fetch').mockResolvedValue(
    Response.json({ ok: false, error: 'STATUS_OUT_OF_RANGE' }, { status: 400 }),
  )

  await expect(dictateExternalModelError('model-key', 200)).rejects.toThrow(
    '400',
  )
})

it('names a credential by the first eight hex characters of its SHA-256', () => {
  expect(credentialId('abc')).toBe('ba7816bf')
})

const KEY = 'model-key & /?'
const IMAGE_HASH = 'a'.repeat(64)
const ARRIVAL = {
  ordinal: 3,
  key: KEY,
  destination: 'claude',
  protocol: 'messages',
  model: 'claude-stand',
  credential: '0123abcd',
  imageHashes: [IMAGE_HASH],
}

it('reads only the encoded key and preserves the order and every field of an arrival', async () => {
  const arrivals = [
    {
      ordinal: 1,
      key: KEY,
      destination: 'openai',
      protocol: 'chat-completions',
      model: null,
      credential: null,
      imageHashes: [],
    },
    ARRIVAL,
    {
      ordinal: 8,
      key: KEY,
      destination: 'compatible',
      protocol: 'chat-completions',
      model: 'local-stand',
      credential: 'ffff0000',
      imageHashes: [IMAGE_HASH, 'b'.repeat(64)],
    },
  ]
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValue(Response.json(arrivals))

  await expect(readExternalModelRequests(KEY)).resolves.toEqual(arrivals)
  expect(fetch).toHaveBeenCalledExactlyOnceWith(
    `${STAND_GATEWAY_URL}/external-model/test/requests?key=model-key+%26+%2F%3F`,
  )
})

it('accepts an explicitly empty arrival list without polling or inventing a request', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockResolvedValue(Response.json([]))
  await expect(readExternalModelRequests(KEY)).resolves.toEqual([])
  expect(fetch).toHaveBeenCalledTimes(1)
})

it.each([
  null,
  {},
  { ok: true },
  [null],
  [{ ...ARRIVAL, ordinal: 0 }],
  [{ ...ARRIVAL, ordinal: 1.5 }],
  [{ ...ARRIVAL, ordinal: '3' }],
  [ARRIVAL, ARRIVAL],
  [ARRIVAL, { ...ARRIVAL, ordinal: 2 }],
  [{ ...ARRIVAL, key: 'another-test' }],
  [{ ...ARRIVAL, destination: 'ollama' }],
  [{ ...ARRIVAL, protocol: 'responses' }],
  [{ ...ARRIVAL, protocol: 'chat-completions' }],
  [{ ...ARRIVAL, model: 42 }],
  [{ ...ARRIVAL, credential: 'stand-secret' }],
  [{ ...ARRIVAL, credential: '0123ABCD' }],
  [{ ...ARRIVAL, imageHashes: undefined }],
  [{ ...ARRIVAL, imageHashes: [null] }],
  [{ ...ARRIVAL, imageHashes: ['not-a-hash'] }],
  [{ ...ARRIVAL, prompt: 'private provider text' }],
  [{ ordinal: 3, key: KEY, imageHashes: [IMAGE_HASH] }],
])('refuses malformed or cross-key evidence (%j)', async (arrivals) => {
  vi.spyOn(globalThis, 'fetch').mockResolvedValue(Response.json(arrivals))
  await expect(readExternalModelRequests(KEY)).rejects.toThrow(
    'Invalid external model request',
  )
})

it('forgets only its key and accepts a repeated scoped cleanup acknowledgement', async () => {
  const fetch = vi
    .spyOn(globalThis, 'fetch')
    .mockImplementation(async () => Response.json({ ok: true }))
  await forgetExternalModelKey(KEY)
  await forgetExternalModelKey(KEY)
  expect(fetch).toHaveBeenCalledTimes(2)
  for (const [url, init] of fetch.mock.calls) {
    expect(url).toBe(`${STAND_GATEWAY_URL}/external-model/test/forget`)
    expect(init).toEqual({
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ key: KEY }),
    })
  }
})

it.each([null, {}, { ok: false }, { ok: 'true' }, { ok: true, reset: true }])(
  'refuses malformed cleanup acknowledgements (%j)',
  async (reply) => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(Response.json(reply))
    await expect(forgetExternalModelKey(KEY)).rejects.toThrow(
      'Invalid external model forget acknowledgement',
    )
  },
)

for (const operation of [readExternalModelRequests, forgetExternalModelKey]) {
  it(`${operation.name} propagates HTTP, JSON and TLS failures`, async () => {
    const fetch = vi.spyOn(globalThis, 'fetch')
    fetch.mockResolvedValueOnce(new Response(null, { status: 503 }))
    await expect(operation(KEY)).rejects.toThrow('503')
    fetch.mockResolvedValueOnce(new Response('invalid json'))
    await expect(operation(KEY)).rejects.toThrow()
    const failure = new Error('TLS certificate verification failed')
    fetch.mockRejectedValueOnce(failure)
    await expect(operation(KEY)).rejects.toBe(failure)
  })

  it(`${operation.name} refuses an unscoped key before making a request`, async () => {
    const fetch = vi.spyOn(globalThis, 'fetch')
    await expect(operation('')).rejects.toThrow('nonempty test key')
    expect(fetch).not.toHaveBeenCalled()
  })
}
